<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Traffic (2026.12.22): every request, past and live, in one list; the groups of requests that look alike; one request beside the list.
// It replaces the Request log's two views (the index search and the day view) and its row page; their routes, query parameters and data
// hooks (data-logs, data-lx) are unchanged.
//
// Three modes, set by the route (panel/index.php):
//   search  $m (gp_lxs_page), $lx, $dates: the index answers, newest first, 100 rows a page;
//   day     $filter, $rows, $meta, $dates, $size, $hide, $jump, $jump_on, $pipeline, $lx: one log file (the fallback, "Day view", Live);
//   one     $one, $row, $day, $ix, $raw, $list_url, $lx: one request on a page of its own (the link of a row, without JavaScript).
//   groups  $groups (gp_groups), $lx.
//
// Everything a row carries was written by the client being judged: every value goes through gp_e().
$tr_mode = !empty($one) ? 'one' : (is_array($groups ?? null) ? 'groups' : (isset($m) ? 'search' : 'day'));

if ($tr_mode === 'one'):
	$list = ($list_url ?? '') !== '' ? $list_url : (!empty($ix) ? gp_logs_qs(array()) : gp_logs_qs(array('date' => (string)$day))); ?>
<h1 class="sr-only"><?= gp_e(gp_t('logs_row_title')) ?></h1>
<?php if ((string)($day ?? '') !== ''): ?><p class="g-mut"><bdi class="g-ltr">guard-<?= gp_e($day) ?>.jsonl</bdi></p><?php endif; ?>
<div class="g-dw g-dw-page" data-logs="detail-page">
<?php if ($row === null): ?>
	<div class="g-emp"><?= gp_icon('inbox') ?><p role="alert" data-logs="detail-missing"><?= gp_e(gp_t(!empty($ix) && !empty($raw) ? 'lx_raw_missing' : 'logs_detail_missing')) ?></p>
		<p><a class="g-lnk" href="<?= gp_e($list) ?>"><?= gp_e(gp_t('tr_title')) ?></a></p></div>
<?php else:
	$f = !empty($ix) ? array() : array('date' => (string)$day);
	$list_url = $list;
	require __DIR__ . '/traffic_drawer.php';
endif; ?>
</div>
<?php return; endif;

$f = $tr_mode === 'search' ? $m['filter'] : (is_array($filter ?? null) ? $filter : array());
$groups = $groups ?? null;
$view_is = $tr_mode === 'groups' ? 'groups' : 'requests';
$live = $tr_mode === 'day' && !empty($live);
$lxv = isset($lx) && is_array($lx) ? $lx : null;
$f_noact = array_diff_key($f, array('act' => 1));

$actsel = '';
if (isset($f['act']) && empty($f['act']['not'])) {
	$have = (array)$f['act']['v'];
	sort($have);
	foreach (array('in', 'checked', 'stopped') as $k) { $want = explode(',', gp_result_acts($k)); sort($want); if ($have === $want) { $actsel = $k; } }
}
$q_extra = $tr_mode === 'search' ? $m['q'] : array();
if ($tr_mode === 'day') { $q_extra = array('n' => (int)$size, 'x' => !empty($hide) ? '1' : '0') + ($live ? array('live' => '1') : array()); }
$seg_url = function ($key) use ($f_noact, $q_extra) {
	return gp_logs_qs($f_noact, $q_extra + ($key === '' ? array() : array('act' => gp_result_acts($key))));
};
?>
<?php
$tr_head = function () use ($view_is) { ?>
	<h1><?= gp_e(gp_t('tr_title')) ?></h1>
	<div class="g-seg" role="group" aria-label="<?= gp_e(gp_t('tr_view')) ?>">
		<a href="index.php?r=logs"<?= $view_is === 'requests' ? ' aria-current="page"' : '' ?>><?= gp_e(gp_t('tr_requests')) ?></a>
		<a href="index.php?r=logs&amp;view=groups"<?= $view_is === 'groups' ? ' aria-current="page"' : '' ?>><?= gp_e(gp_t('tr_groups')) ?></a>
	</div>
<?php }; ?>

<?php if ($tr_mode === 'groups'): ?>
<section class="g-card" data-tr="groups" aria-label="<?= gp_e(gp_t('tr_groups')) ?>">
	<div class="g-tools"><?php $tr_head(); ?></div>
	<p class="g-status"><?= gp_e(gp_t('grp_sub')) ?></p>
	<div class="g-notes"><?php $seen = $groups['seen']; require __DIR__ . '/pages_note.php'; ?></div>
	<?php if ($groups['list'] === null): ?>
	<div class="g-emp"><?= gp_icon('inbox') ?><p><?= gp_e(gp_t('grp_noindex')) ?></p><p><a class="g-lnk" href="index.php?r=jobs#jobs-logindex"><?= gp_e(gp_t('lx_fb_where')) ?></a></p></div>
	<?php elseif (!$groups['list']): ?>
	<div class="g-emp"><?= gp_icon('inbox') ?><p><?= gp_e(gp_t('grp_none')) ?></p></div>
	<?php else: ?>
	<?php $glist = $groups['list']; require __DIR__ . '/traffic_groups.php'; ?>
	<?php endif; ?>
</section>
<?php return; endif;

// ---------------------------------------------------------------------------------------------------------------- the list
$dates = $dates ?? array();
$day_link = $tr_mode === 'search' ? gp_logs_qs($f, array('view' => 'day', 'date' => $m['to_ms'] > 0 ? date('Ymd', intdiv((int)$m['to_ms'], 1000)) : ($dates ? (string)$dates[0] : date('Ymd')))) : '';
if ($tr_mode === 'search') {
	$first_page = $m['before'] === '';
	$chips = gp_lxs_chips($m);
	$export_url = gp_logs_qs($f, $m['q'] + ($first_page ? array() : array('before' => $m['before'])) + array('export' => 'csv'));
	$share_url = $m['url'];
	$list_back = gp_lxs_here($m);
} else {
	$here = !empty($jump_on) ? array('t' => (string)$jump) : array('pos' => (int)($meta['pos'] ?? 0), 'dir' => (($meta['dir'] ?? '') === 'fwd') ? 'fwd' : 'back');
	if ($live) { $here = array(); }
	$lq = function (array $extra) use ($f, $size, $hide) { return gp_logs_qs($f, array_merge(array('n' => (int)$size, 'x' => !empty($hide) ? '1' : '0'), $extra)); };
	$chips = gp_log_filter_chips($f, 'logs', array(), ($dates && (string)($f['date'] ?? '') !== (string)$dates[0]) ? array('date' => array(gp_t('logs_date'), '=')) : array());
	$export_url = $lq($here + array('export' => 'csv'));
	$share_url = $lq($here + ($live ? array('live' => '1') : array()));
	$list_back = gp_logs_qs($f, array('n' => (int)$size, 'x' => !empty($hide) ? '1' : '0') + ($live ? array('live' => '1') : array('pos' => (int)($meta['pos'] ?? 0), 'dir' => ($meta['dir'] ?? '') === 'fwd' ? 'fwd' : 'back')));
}
// The Live button: on goes to today's newest page with the same filters; off back to the search with them.
$live_url = $live ? gp_logs_qs(array_diff_key($f, array('date' => 1)))
	: gp_logs_qs(array_diff_key($f, array('date' => 1)), array('live' => '1'));
$live_src = $live ? $lq(array('live' => '1', 'frag' => 'list')) : '';
$find_value = is_string($_GET['find'] ?? null) ? substr($_GET['find'], 0, 200) : '';
$n_filters = count($chips);
?>
<section class="g-card g-list" data-tr="list"<?= $live ? ' data-live="1" data-live-src="' . gp_e($live_src) . '"' : '' ?>>
	<div class="g-tools">
		<?php $tr_head(); ?>
		<div class="g-seg" role="group" aria-label="<?= gp_e(gp_t('tr_result')) ?>" data-tr="result">
			<?php foreach (array('' => 'tr_all', 'in' => 'res_in', 'checked' => 'res_checked', 'stopped' => 'res_stopped') as $k => $lbl): ?>
			<a href="<?= gp_e($seg_url($k)) ?>"<?= $actsel === $k && ($k !== '' || !isset($f['act'])) ? ' aria-current="true"' : '' ?>><?= gp_e(gp_t($lbl)) ?></a>
			<?php endforeach; ?>
		</div>
		<form class="g-find" method="get" action="index.php" role="search">
			<input type="hidden" name="r" value="logs"><?= gp_icon('search') ?>
			<input class="g-inp" type="search" name="find" value="<?= gp_e($find_value) ?>" maxlength="200" placeholder="<?= gp_e(gp_t('tr_find_long')) ?>" data-short="<?= gp_e(gp_t('tr_find_short')) ?>" aria-label="<?= gp_e(gp_t('tr_find_ph')) ?>" autocomplete="off">
		</form>
		<div class="g-tools-end">
			<a class="g-btn g-live" href="<?= gp_e($live_url) ?>" role="button" aria-pressed="<?= $live ? 'true' : 'false' ?>" data-tr="live"><i aria-hidden="true"></i><?= gp_e(gp_t('tr_live')) ?></a>
			<button class="g-btn" type="button" data-tr="filters-open" aria-controls="tr-filters" aria-expanded="false" hidden><?= gp_icon('sliders-horizontal') ?><span class="g-btn-t"><?= gp_e(gp_t('tr_filters')) ?></span><?php if ($n_filters): ?> <span class="g-bd g-blu" data-fbar="n"><?= gp_e(gp_num($n_filters)) ?></span><?php endif; ?></button>
			<a class="g-btn" href="<?= gp_e($export_url) ?>" data-logs="export" title="<?= gp_e(gp_t($tr_mode === 'search' ? 'lx_export_hint' : 'logs_export_hint')) ?>"><?= gp_icon('download') ?><span class="g-btn-t"><?= gp_e(gp_t('tr_export')) ?></span></a>
		</div>
	</div>

	<details class="g-filters" id="tr-filters" data-tr="filters">
		<summary><?= gp_icon('sliders-horizontal') ?><?= gp_e(gp_t('tr_filters')) ?><?php if ($n_filters): ?> <span class="g-bd g-blu"><?= gp_e(gp_num($n_filters)) ?></span><?php endif; ?></summary>
		<form method="get" action="index.php" id="fbar-logs" autocomplete="off">
			<input type="hidden" name="r" value="logs">
			<input type="hidden" name="x" value="<?= ($tr_mode === 'search' ? $m['hide'] : !empty($hide)) ? '1' : '0' ?>">
			<?php if ($live): ?><input type="hidden" name="live" value="1"><?php endif; ?>
			<div class="g-fields">
			<?php if ($tr_mode === 'search'):
				$dmin = $dates ? gp_lxs_iso((string)$dates[count($dates) - 1]) . 'T00:00' : '';
				$dt_val = function ($t, $end) { return $t === '' ? '' : (strlen($t) === 10 ? $t . ($end ? 'T23:59' : 'T00:00') : $t); };
				foreach (array('from' => array('lx_from', false), 'to' => array('lx_to', true)) as $rk => $rd): $gp_fid = gp_fid(); ?>
				<div class="gp-field" data-fbar-key="<?= gp_e($rk) ?>">
					<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t($rd[0])) ?></label><?= gp_tip($rd[0]) ?></span>
					<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="datetime-local" name="<?= gp_e($rk) ?>" value="<?= gp_e($dt_val($m[$rk], $rd[1])) ?>"<?= $dmin !== '' ? ' min="' . gp_e($dmin) . '"' : '' ?> max="<?= gp_e(date('Y-m-d') . 'T23:59') ?>" data-lx="<?= gp_e($rk) ?>">
				</div>
				<?php endforeach;
			else:
				$day_iso = gp_lxs_iso((string)($f['date'] ?? ''));
				$gp_fid = gp_fid(); ?>
				<div class="gp-field" data-fbar-key="date">
					<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_date')) ?></label><?= gp_tip('flt_date') ?></span>
					<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="date" name="date" value="<?= gp_e($day_iso) ?>"<?= $dates ? ' min="' . gp_e(gp_lxs_iso((string)$dates[count($dates) - 1])) . '" max="' . gp_e(gp_lxs_iso((string)$dates[0])) . '"' : '' ?> data-logs="day">
				</div>
				<?php $gp_fid = gp_fid(); ?>
				<div class="gp-field" data-fbar-key="t">
					<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_jump')) ?></label><?= gp_tip('logs_jump') ?></span>
					<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="time" name="t" step="60" value="<?= gp_e((string)($jump ?? '')) ?>" data-logs="jump">
				</div>
			<?php endif; ?>
			<?php foreach (gp_log_filter_quick() as $k) { echo gp_log_filter_field_html($k, $f, 'flt'); } ?>
			<?= gp_qfilter_fields_html($f, 'flt', 'qp') ?>
			<?php foreach (array_values(array_diff(array_keys(gp_log_filter_fields()), gp_log_filter_quick())) as $k) {
				echo gp_log_filter_field_html($k, $f, 'flt');
				if ($k === 'method') { echo gp_qfilter_fields_html($f, 'flt', 'qs'); }
			} ?>
			<?= gp_log_range_fields_html($f, 'flt') ?>
			<?php if ($tr_mode === 'day'): ?>
				<label class="gp-field" data-fbar-key="n"><span class="gp-label"><?= gp_e(gp_t('logs_page_size')) ?></span>
					<select class="gp-input gp-ltr" name="n" data-logs="size"><?php foreach (gp_logp_sizes() as $psz): ?><option value="<?= (int)$psz ?>"<?= (int)$size === $psz ? ' selected' : '' ?>><?= (int)$psz ?></option><?php endforeach; ?></select></label>
			<?php endif; ?>
			</div>
			<div class="g-factions">
				<button type="submit" class="g-btn g-p" data-fbar-apply><?= gp_e(gp_t('flt_apply')) ?></button>
				<a class="g-btn" href="index.php?r=logs" data-fbar-clear><?= gp_e(gp_t('flt_clear')) ?></a>
				<span class="g-factions-end">
					<a class="g-lnk" href="<?= gp_e($share_url) ?>" data-logs="share" data-copy-link><?= gp_e(gp_t('logs_share')) ?></a>
					<?php if ($tr_mode === 'search'): ?><a class="g-lnk" href="<?= gp_e($day_link) ?>" data-logs="lx-day" title="<?= gp_e(gp_t('lx_day_hint')) ?>"><?= gp_e(gp_t('lx_day_view')) ?></a><?php endif; ?>
					<?php if (gp_acl_allows($role ?? '', 'live', 'GET')): ?><a class="g-lnk" href="index.php?r=live" data-nav="live"><?= gp_e(gp_t('tr_live_stats')) ?></a><?php endif; ?>
					<?php if (gp_acl_allows($role ?? '', 'identity', 'GET')): ?><a class="g-lnk" href="index.php?r=identity" data-nav="identity"><?= gp_e(gp_t('id_title')) ?></a><?php endif; ?>
					<?php if (gp_monitor_ctx()['select'] && !($tr_mode === 'search' ? $m['hide'] : !empty($hide))): ?>
					<a class="g-lnk" data-tr="x-hide" href="<?= gp_e($tr_mode === 'search' ? gp_logs_qs($m['filter'], array_merge($m['q'], array('x' => '1'))) : $lq(array('x' => '1'))) ?>"><?= gp_e(gp_t('tr_x_hide')) ?></a>
					<?php endif; ?>
					<?= gp_docs_link('14-REASON-CODES.md', '', 'logs_reason_docs') ?>
				</span>
			</div>
		</form>
		<?= gp_sf_panel_html($user ?? '', $role ?? '', 'logs', $tr_mode === 'search' ? http_build_query(gp_filter_qs($f) + $m['q'])
			: http_build_query(gp_filter_qs($f) + (!empty($jump_on) ? array('t' => (string)$jump) : array()) + array('n' => (int)$size))) ?>
	</details>

	<div class="g-chips" data-tr="chips"><?= gp_filter_chips_html($chips, 'index.php?r=logs') ?></div>

	<div class="g-notes">
	<?php $skip_ips = gp_log_skip_ips(); if ($skip_ips): ?>
		<p class="g-note" data-logs="skip-ips"><?= gp_e(sprintf(gp_t('logs_skip_ips'), gp_num(count($skip_ips)))) ?> <a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a></p>
	<?php endif;
	if ($tr_mode === 'search'):
		$lag = $lx['lag'];
		if ($lag !== null && $lag > GP_LX_LAG_WARN): ?>
		<p class="g-note g-warn" data-lx="lag" role="status"><?= gp_e(sprintf(gp_t('lx_lag'), gp_lxs_ago($lag))) ?> <a href="index.php?r=jobs#jobs-logindex"><?= gp_e(gp_t('lx_fb_where')) ?></a></p>
		<?php endif;
		$cov = $m['coverage'];
		if ($cov !== null): $bf = $cov['backfill']; ?>
		<p class="g-note" data-lx="coverage" role="status"><?= gp_e(sprintf(gp_t('lx_cov'), gp_lxs_iso($cov['scope']), gp_lxs_iso($cov['oldest']))) ?>
			<?php if (is_array($bf) && ($bf['state'] ?? '') === 'running'): ?><?= gp_e(sprintf(gp_t('lx_cov_running'), gp_num((int)($bf['days_done'] ?? 0)), gp_num((int)($bf['days_total'] ?? 0)))) ?><?php endif; ?>
			<a href="index.php?r=jobs#jobs-logindex"><?= gp_e(gp_t('lx_cov_build')) ?></a> <a href="<?= gp_e($day_link) ?>" data-logs="lx-day"><?= gp_e(gp_t('lx_day_view')) ?></a></p>
		<?php endif; ?>
		<span data-logs="lx-mode" data-lx-mode="index" hidden><?= gp_e(gp_t('lx_mode_index')) ?></span>
		<?php if (!$first_page): ?><p class="g-note" data-lx="older" role="status"><?= gp_e(gp_t('lx_page_older')) ?> <a href="<?= gp_e($m['url']) ?>" data-lx="newest"><?= gp_e(gp_t('lx_newest')) ?></a></p><?php endif; ?>
		<div class="g-note g-bad" data-lx="error" role="alert" hidden><span data-lx="error-text"></span> <button type="button" class="g-btn g-s" data-lx="retry"><?= gp_e(gp_t('lx_retry')) ?></button></div>
	<?php else:
		if ($lxv !== null && !$live):
			if ($lxv['mode'] === 'index'): ?>
		<p class="g-note" data-logs="lx-mode" data-lx-mode="day" role="status"><?= gp_e(gp_t('lx_day_note')) ?> <a href="<?= gp_e(gp_logs_qs(array_diff_key($f, array('date' => 1)))) ?>" data-logs="lx-all"><?= gp_e(gp_t('lx_day_back')) ?></a></p>
			<?php else:
				$lx_why = in_array($lxv['why'], array('off', 'no_driver', 'old_sqlite', 'missing', 'building', 'broken'), true) ? $lxv['why'] : 'missing'; ?>
		<p class="g-note g-warn" data-logs="lx-mode" data-lx-mode="fallback" data-lx-why="<?= gp_e($lx_why) ?>" role="status"><?= gp_e($lx_why === 'old_sqlite' ? sprintf(gp_t('lx_fb_old_sqlite'), GP_LX_MIN_SQLITE, (string)$lxv['sqlite']) : gp_t('lx_fb_' . $lx_why)) ?> <a href="index.php?r=jobs#jobs-logindex"><?= gp_e(gp_t('lx_fb_where')) ?></a></p>
			<?php endif;
		endif;
		if (!empty($meta['gz'])): ?><p class="g-note" data-logs="gz" role="status"><?= gp_e(gp_t('logs_gz_note')) ?></p><?php endif;
		$mctx_v = gp_monitor_ctx();
		if ($mctx_v['select']): ?>
		<p class="g-note<?= empty($hide) ? ' g-x-off' : '' ?>" data-logs="hidden-chip" role="status">
			<?php if (!empty($hide)): ?>
				<?= gp_e(sprintf(gp_t('mon_hidden_logs'), gp_num((int)$meta['hidden']))) ?> <a href="<?= gp_e($lq(array('x' => '0'))) ?>" data-logs="show-hidden"><?= gp_e(gp_t('mon_show')) ?></a>
				<?php if (!empty($meta['hidden_by'])): ?><span class="g-mut">(<?= gp_e(implode(', ', array_map(function ($k, $n) { return gp_t('mon_cat_' . $k) . ' ' . gp_num($n); }, array_keys($meta['hidden_by']), $meta['hidden_by']))) ?>)</span><?php endif; ?>
			<?php else: ?>
				<?= gp_e(gp_t('mon_shown_logs')) ?> <a href="<?= gp_e($lq(array('x' => '1'))) ?>" data-logs="hide-hidden"><?= gp_e(gp_t('mon_hide')) ?></a>
			<?php endif; ?>
			<a href="index.php?r=settings#set-monitor" ><?= gp_e(gp_t('mon_settings')) ?></a></p>
		<?php endif;
		if (!empty($meta['budget_stop'])):
			$bs_back = ($meta['dir'] ?? 'back') !== 'fwd';
			$bs_pos = $bs_back ? $meta['older_pos'] : $meta['newer_pos'];
			$bs_t = function ($ts) { return $ts > 0 ? date('H:i', (int)$ts) : '—'; }; ?>
		<p class="g-note g-warn" data-logs="budget" role="status"><?= gp_e(sprintf(gp_t($bs_back ? 'logs_searched_back' : 'logs_searched_fwd'), $bs_t($meta['ts_from']), $bs_t($meta['ts_to']), gp_num((int)$meta['decisions']), gp_num(max((int)$meta['total'], (int)$meta['decisions'])))) ?>
			<?php if ($bs_pos !== null): ?><a data-logs="continue" href="<?= gp_e($lq(array('pos' => (int)$bs_pos, 'dir' => $bs_back ? 'back' : 'fwd'))) ?>"><?= gp_e(gp_t($bs_back ? 'logs_continue_older' : 'logs_continue_newer')) ?></a><?php endif; ?></p>
		<?php elseif (!empty($meta['unread_newer'])): ?>
		<p class="g-note g-warn" data-logs="cut" role="status"><?= gp_e(sprintf(gp_t('logs_gz_cut'), $meta['read_to'] > 0 ? date('H:i', (int)$meta['read_to']) : '—')) ?></p>
		<?php elseif (!empty($meta['capped'])): ?>
		<p class="g-note g-warn"><?= gp_e(gp_t('logs_capped')) ?></p>
		<?php endif;
	endif; ?>
	</div>

<?php if ($tr_mode === 'search'):
	$res = $m['res'];
	$shown_h = implode('<span data-lx="shown">' . gp_e(gp_num(count($res['rows']))) . '</span>', array_map('gp_e', explode('%s', gp_t('lx_shown'), 2)));
	$fresh_h = gp_lxs_fresh_html($lx); ?>
	<div class="g-status" data-lx="bar" role="status" aria-live="polite" aria-atomic="true">
		<span data-lx="busy" hidden><span class="g-spin" aria-hidden="true"></span><?= gp_e(gp_t('lx_searching')) ?></span>
		<span data-lx="summary"><span data-lx="range"<?= $m['from'] === '' && $m['to'] === '' ? ' class="g-if-room"' : '' ?> data-all="<?= gp_e(gp_t('lx_range_all')) ?>"><?= gp_e(gp_lxs_range_text($m)) ?></span><span<?= $m['from'] === '' && $m['to'] === '' ? ' class="g-if-room"' : '' ?> data-tr="range-dot"> · </span><?= $shown_h ?><span data-lx="total-wrap"<?= $res['total'] === null ? ' hidden' : '' ?>> · <span data-lx="total"><?= gp_lxs_total_html($res) ?></span></span><span class="g-if-room"> · <span data-lx="took"><?= gp_lxs_took_html($res) ?></span></span></span>
		<span data-lx="fresh-wrap"<?= $fresh_h === '' ? ' hidden' : '' ?>><span class="g-dot"> · </span><span data-lx="fresh"><?= $fresh_h ?></span><span class="g-if-room"> · <?= gp_e(gp_t('lx_fresh_next')) ?></span><?= gp_tip('lx_fresh') ?></span>
		<div class="g-status-end" data-lx="hidden"><?= gp_lxs_hidden_html($m) ?></div>
	</div>
	<div data-lx="results" aria-label="<?= gp_e(gp_t('lx_results')) ?>" aria-busy="false" data-shown="<?= (int)count($res['rows']) ?>" data-l-error="<?= gp_e(gp_t('lx_error')) ?>" data-l-fallback="<?= gp_e(gp_t('lx_err_index')) ?>">
		<div data-lx="list"><?= gp_lxs_list_html($m) ?></div>
	</div>
	<div class="g-card-foot"><div data-lx="partial"><?= gp_lxs_partial_html($m) ?></div><div data-lx="more-wrap"><?= gp_lxs_more_html($m) ?></div></div>
<?php else: ?>
	<?php if ($live): ?><p class="sr-only" data-tr="live-note" role="status"><?= gp_e(gp_t('tr_live_note')) ?></p><?php else: ?>
	<div class="g-status g-status-day">
		<bdi class="g-ltr"><?= gp_e($meta['file']) ?></bdi> ·
		<span><?= gp_e(gp_t('logs_scanned')) ?>: <?= gp_e(gp_latin((int)$meta['scanned_lines'])) ?></span> ·
		<span><?= gp_e(gp_t('logs_shown')) ?>: <?= gp_e(gp_latin(count($rows))) ?></span>
		<?php if ($rows && !empty($meta['to'])): $filtered = (bool)array_diff_key($f, array('date' => 1)); ?>
		· <span data-logs="range"><?= gp_e(sprintf(gp_t('logs_range'), gp_num((int)$meta['from']), gp_num((int)$meta['to']), gp_num($filtered ? $meta['filtered_total'] : $meta['total']))) ?></span>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<?php if (!$rows):
		$skip_hits = isset($f['ip']) ? gp_log_skip_hits($f['ip'], $skip_ips) : array(); ?>
	<div data-tr="list-body">
		<?php if ($skip_hits): ?>
		<div class="g-emp" data-logs="skip-hit"><p class="g-note g-warn" role="status"><?= gp_e(sprintf(gp_t('logs_skip_hit'), implode(', ', $skip_hits))) ?> <a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a></p></div>
		<?php else: ?>
		<div class="g-emp" role="status"><?= gp_icon('inbox') ?><p><?= gp_e(gp_t('no_results')) ?></p>
			<?php if (!empty($pipeline) && is_array($pipeline) && $pipeline['verdict'] !== 'ok'): ?><p><span class="g-bd g-bad"><?= gp_e(gp_t('pipe_' . $pipeline['verdict'])) ?></span></p><?php endif; ?></div>
		<?php endif; ?>
	</div>
	<?php else: ?>
	<div data-tr="list-body"><?= gp_lxs_rows_html($rows, array('mode' => 'day', 'wrap' => true, 'f' => $f, 'back' => $list_back)) ?></div>
	<?php endif; ?>
	<?php if (!$live): ?>
	<nav class="g-card-foot g-pager" aria-label="<?= gp_e(gp_t('logs_pager_bottom')) ?>" data-logs="nav-bottom">
		<a class="g-btn g-s" data-logs="first" href="<?= gp_e($lq(array('first' => 1))) ?>"><?= gp_e(gp_t('logs_first')) ?></a>
		<?php if ($meta['older_pos'] !== null): ?><a class="g-btn g-s" data-logs="older" rel="next" href="<?= gp_e($lq(array('pos' => (int)$meta['older_pos'], 'dir' => 'back'))) ?>"><?= gp_icon('chevron-left') ?><?= gp_e(gp_t('logs_older')) ?></a>
		<?php else: ?><span class="g-btn g-s g-off" aria-disabled="true"><?= gp_icon('chevron-left') ?><?= gp_e(gp_t('logs_older')) ?></span><?php endif; ?>
		<?php if ($meta['newer_pos'] !== null): ?><a class="g-btn g-s" data-logs="newer" rel="prev" href="<?= gp_e($lq(array('pos' => (int)$meta['newer_pos'], 'dir' => 'fwd'))) ?>"><?= gp_e(gp_t('logs_newer')) ?><?= gp_icon('chevron-right') ?></a>
		<?php else: ?><span class="g-btn g-s g-off" aria-disabled="true"><?= gp_e(gp_t('logs_newer')) ?><?= gp_icon('chevron-right') ?></span><?php endif; ?>
		<a class="g-btn g-s" data-logs="last" href="<?= gp_e($lq(array())) ?>"><?= gp_e(gp_t('logs_last')) ?></a>
	</nav>
	<?php endif; ?>
<?php endif; ?>
</section>

<div class="g-scrim" data-tr="scrim" hidden></div>
<aside class="g-dw" id="g-dw" role="dialog" aria-modal="true" aria-labelledby="g-dw-title" data-logs="detail" data-l-loading="<?= gp_e(gp_t('logs_detail_loading')) ?>" data-l-error="<?= gp_e(gp_t('logs_detail_error')) ?>" hidden></aside>

<script>
// Traffic: the request panel beside the list, the filters button, Live, and (on the index) Apply / Load more without a page load.
// Without this script a row is a link to the request's own page, the filters are a plain GET form and Load more is a link.
(function () {
	var list = document.querySelector('[data-tr="list"]'), dw = document.getElementById('g-dw'), scrim = document.querySelector('[data-tr="scrim"]');
	var find = document.querySelector('.g-find input[data-short]');
	if (find && window.matchMedia('(max-width: 700px)').matches) { find.setAttribute('placeholder', find.getAttribute('data-short')); }
	if (!list || !dw || !scrim || !window.fetch) { return; }
	var opener = null, current = '', seen = {};
	var say = function (k) { dw.innerHTML = ''; var p = document.createElement('p'); p.className = 'g-emp'; p.setAttribute('role', k === 'error' ? 'alert' : 'status'); p.textContent = dw.getAttribute('data-l-' + k); dw.appendChild(p); };
	var get = function (src) {
		return fetch(src, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } }).then(function (r) {
			return r.text().then(function (t) { return { ok: !r.redirected && (r.ok || r.status === 404), t: t }; });
		});
	};
	var mark = function (key) {
		list.querySelectorAll('.g-sel').forEach(function (e) { e.classList.remove('g-sel'); });
		if (key) { list.querySelectorAll('[data-key="' + key + '"]').forEach(function (e) { e.classList.add('g-sel'); }); }
	};
	var show_panel = function (html) {
		dw.innerHTML = html;                     // rendered and escaped by the server, like the page
		if (window.gpTips) { window.gpTips(dw); }
		var x = dw.querySelector('[data-close]'); if (x) { x.focus(); }
	};
	// One request is fetched once; opening it again shows what was read (an action is a form post, which loads the page anew).
	var load = function (src) {
		current = src;
		if (seen[src]) { show_panel(seen[src]); return; }
		say('loading');
		get(src).then(function (r) {
			if (r.ok) { seen[src] = r.t; }
			if (current !== src) { return; }
			if (!r.ok) { say('error'); return; }
			show_panel(r.t);
		}).catch(function () { if (current === src) { say('error'); } });
	};
	var open = function (el) {
		var src = el.getAttribute('data-src'); if (!src) { return; }
		opener = el;
		mark(el.getAttribute('data-key'));
		dw.hidden = false; scrim.hidden = false; scrim.classList.add('show');
		document.documentElement.classList.add('g-dw-open');
		load(src);
	};
	var close = function () {
		current = '';
		dw.hidden = true; scrim.hidden = true; scrim.classList.remove('show');
		document.documentElement.classList.remove('g-dw-open');
		mark('');
		if (opener && opener.isConnected) { var a = opener.matches('a') ? opener : opener.querySelector('[data-open]'); if (a) { a.focus(); } }
		opener = null;
	};
	list.addEventListener('click', function (e) {
		if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || !e.target.closest) { return; }
		var hit = e.target.closest('[data-open], tr[data-row]');
		if (!hit || (e.target.closest('a, button, input, select, label, summary') && !e.target.closest('[data-open]'))) { return; }
		if (window.getSelection && String(window.getSelection())) { return; }
		var el = hit.closest('tr[data-row], a[data-src]');
		if (!el) { return; }
		e.preventDefault();
		open(el);
	});
	scrim.addEventListener('click', close);
	document.addEventListener('keydown', function (e) {
		if (dw.hidden) { return; }
		if (e.key === 'Escape') { e.preventDefault(); close(); return; }
		if (e.key === 'Tab') {
			var f = Array.prototype.filter.call(dw.querySelectorAll('a[href], button, input, select, summary, textarea'), function (x) { return x.offsetParent !== null; });
			if (!f.length) { return; }
			var first = f[0], last = f[f.length - 1];
			if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
			else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
		}
	});
	dw.addEventListener('click', function (e) {
		if (!e.target.closest) { return; }
		if (e.target.closest('[data-close]')) { e.preventDefault(); close(); return; }
		var raw = e.target.closest('a[data-lx-raw]');
		if (raw) { e.preventDefault(); load(raw.getAttribute('data-lx-raw')); }
	});

	// The filters: a button in the toolbar opens the panel; without this script the panel is a <details> of its own.
	var fbtn = list.querySelector('[data-tr="filters-open"]'), filters = document.getElementById('tr-filters');
	if (fbtn && filters) {
		fbtn.hidden = false;
		list.classList.add('g-js-filters');
		fbtn.addEventListener('click', function () { filters.open = !filters.open; fbtn.setAttribute('aria-expanded', filters.open ? 'true' : 'false'); });
		filters.addEventListener('toggle', function () { fbtn.setAttribute('aria-expanded', filters.open ? 'true' : 'false'); });
		// Esc inside the open panel closes it and gives the focus back to the button (an open pick list closes itself first).
		filters.addEventListener('keydown', function (e) {
			if (e.key !== 'Escape' || e.defaultPrevented || !filters.open) { return; }
			e.preventDefault(); filters.open = false; fbtn.focus();
		});
	}

	// Live: the newest page of today, read again every few seconds. It waits while the tab is hidden, a request panel is open or text is
	// selected, and stops with a note when the session ended.
	if (list.getAttribute('data-live') === '1') {
		var busy = false, opened = Date.now();
		window.setInterval(function () {
			var body = list.querySelector('[data-tr="list-body"]');
			if (body && body.querySelector('.g-msgrow') && Date.now() - opened < 30000) { return; }      // an action's message stays readable
			if (busy || !body || document.hidden || !dw.hidden || (window.getSelection && String(window.getSelection())) || body.matches(':hover')) { return; }
			busy = true;
			get(list.getAttribute('data-live-src')).then(function (r) { busy = false; if (r.ok && !dw.hidden) { return; } if (r.ok) { body.innerHTML = r.t; } }).catch(function () { busy = false; });
		}, 5000);
	}

	// The index search without a page load (2026.12.18): Apply and Load more fetch ?api=search (JSON); the rows come rendered and escaped by
	// the server. A new search aborts the one still running.
	var form = document.getElementById('fbar-logs'), box = list.querySelector('[data-lx="results"]');
	if (!form || !box || !window.URLSearchParams || !window.AbortController) { return; }
	var q = function (k) { return list.querySelector('[data-lx="' + k + '"]'); };
	var apply = form.querySelector('[data-fbar-apply]'), rows = q('list'), part = q('partial'), more = q('more-wrap'), busyEl = q('busy');
	var err = q('error'), errText = q('error-text'), retry = q('retry');
	var ctl = null, last = null, shown = parseInt(box.getAttribute('data-shown') || '0', 10) || 0;
	var fmt = function (n) { try { return Number(n).toLocaleString('en-US'); } catch (e) { return String(n); } };
	var valOf = function (x) { return x && typeof x.value === 'string' ? x.value : ''; };
	// The form's query as the clean-URL script sends it: empty fields left out, an operator only with a value and when it is not the default.
	var params = function () {
		var p = new URLSearchParams();
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.disabled || /^(submit|button|reset|file)$/.test(el.type || '')) { return; }
			if (/^(checkbox|radio)$/.test(el.type || '')) { if (el.checked) { p.append(el.name, el.value); } return; }
			if (/_op$/.test(el.name)) {
				var field = form.elements[el.name.slice(0, -3)];
				if (valOf(field).trim() === '' || (el.options && el.options.length > 0 && el.options[0].value === el.value)) { return; }
			} else if (String(el.value).trim() === '') { return; }
			p.append(el.name, el.value);
		});
		return p;
	};
	var setBusy = function (on) {
		box.setAttribute('aria-busy', on ? 'true' : 'false');
		box.classList.toggle('g-running', on);
		busyEl.hidden = !on;
		if (apply) { apply.disabled = on; }
	};
	var fail = function (msg) { errText.textContent = msg || box.getAttribute('data-l-error'); err.hidden = false; };
	var show = function (j, append) {
		if (!append) {
			rows.innerHTML = j.list_html || '';
			shown = j.shown || 0;
			q('total').innerHTML = j.total_html || '';
			var rg = q('range'), all = (j.range || '') === rg.getAttribute('data-all');
		rg.textContent = j.range || '';
		rg.classList.toggle('g-if-room', all);
		var dot = list.querySelector('[data-tr="range-dot"]'); if (dot) { dot.classList.toggle('g-if-room', all); }
			q('total-wrap').hidden = !j.total_html;
			var hid = q('hidden'); if (hid) { hid.innerHTML = j.hidden_html || ''; }
			var older = q('older'); if (older) { older.remove(); }
			var chips = list.querySelector('[data-tr="chips"]'); if (chips) { chips.innerHTML = j.chips_html || ''; }
			var share = list.querySelector('[data-logs="share"]'), exp = list.querySelector('[data-logs="export"]');
			if (share && j.url) { share.setAttribute('href', j.url); }
			var xl = list.querySelector('[data-tr="x-hide"]');
			if (xl && j.url) { var xu = new URL(j.url, window.location.href); xu.searchParams.set('x', '1'); xl.setAttribute('href', 'index.php' + xu.search); }
			if (exp && j.export_url) { exp.setAttribute('href', j.export_url); }
			if (j.url && window.history && history.replaceState) { history.replaceState(null, '', j.url); }
		} else {
			var tbl = rows.querySelector('[data-logs="table"]'), cards = rows.querySelector('[data-logs="cards"]');
			if (tbl && j.rows_html) { tbl.insertAdjacentHTML('beforeend', j.rows_html); }
			if (cards && j.cards_html) { cards.insertAdjacentHTML('beforeend', j.cards_html); }
			shown += j.shown || 0;
		}
		q('shown').textContent = fmt(shown);
		q('took').innerHTML = j.took_html || '';
		q('fresh').innerHTML = j.fresh_html || '';
		q('fresh-wrap').hidden = !j.fresh_html;
		part.innerHTML = j.partial_html || '';
		more.innerHTML = j.more_html || '';
		if (window.gpTips) { window.gpTips(rows); }
	};
	var run = function (p, append) {
		if (ctl) { ctl.abort(); }
		var c = ctl = new AbortController();
		last = { p: p, append: append };
		err.hidden = true;
		setBusy(true);
		var u = new URLSearchParams(p);
		u.set('r', 'logs');
		u.set('api', 'search');
		if (append) { u.set('k', String(shown)); } else { u.delete('before'); }
		fetch('index.php?' + u.toString(), { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: c.signal }).then(function (r) {
			return r.json().then(function (j) { return { status: r.status, j: j }; }, function () { return { status: r.status, j: null }; });
		}).then(function (a) {
			if (c !== ctl) { return; }
			ctl = null;
			setBusy(false);
			var j = a.j;
			if (j && j.ok) { show(j, append); return; }
			if (j && j.error === 'index') {
				// The index went away (turned off, being rebuilt): the page itself falls back to the day view.
				fail(box.getAttribute('data-l-fallback'));
				var back = new URLSearchParams(p); back.delete('api'); back.delete('k'); back.delete('before');
				window.setTimeout(function () { window.location.href = 'index.php?' + back.toString(); }, 1500);
				return;
			}
			fail(j && j.message ? j.message : '');
		}).catch(function () {
			if (c !== ctl) { return; }                     // a newer search aborted this one: it shows its own result
			ctl = null;
			setBusy(false);
			fail('');
		});
	};
	form.addEventListener('submit', function (e) {
		if (e.defaultPrevented) { return; }
		e.preventDefault();                               // the clean-URL script of the layout leaves a prevented submit alone
		run(params(), false);
	});
	more.addEventListener('click', function (e) {
		var a = e.target.closest ? e.target.closest('[data-lx="more"]') : null;
		if (!a) { return; }
		e.preventDefault();
		if (ctl) { return; }                              // a search is running: its own Load more comes with it
		run(new URLSearchParams(new URL(a.getAttribute('href'), window.location.href).search), true);
	});
	retry.addEventListener('click', function () { if (last) { run(last.p, last.append); } });
})();
</script>
