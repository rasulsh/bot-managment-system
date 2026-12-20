<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Log explorer: the replacement for grep and jq.
//
// Everything rendered below - user agents, paths, query strings, referers -
// was written by the clients this system is fighting. Every single value goes
// through gp_e(). There is no field here that is "safe".
$f = is_array($filter) ? $filter : array();
$f_filtered = (bool)array_diff_key($f, array('date' => 1));
?>

<?php
$dash = '—';
// Links that keep the filter, the page size and the exclusions toggle ($lq), and the page now on screen ($here): Export CSV and Share
// link reproduce exactly this page (2026.11.49). A page opened by a jump keeps its time; any other page keeps its byte position, so
// rows written after it was opened do not change what the export or the shared link shows.
$lq = function (array $extra) use ($f, $size, $hide) { return gp_e(gp_logs_qs($f, array_merge(array('n' => (int)$size, 'x' => !empty($hide) ? '1' : '0'), $extra))); };
$here = !empty($jump_on) ? array('t' => (string)$jump) : array('pos' => (int)($meta['pos'] ?? 0), 'dir' => (($meta['dir'] ?? '') === 'fwd') ? 'fwd' : 'back');
?>

<?php ob_start(); ?>
		<bdi class="gp-mono"><?= gp_e($meta['file']) ?></bdi>
		<span class="gp-sep">·</span>
		<span><?= gp_e(gp_t('logs_scanned')) ?>: <?= gp_e(gp_latin((int)$meta['scanned_lines'])) ?></span>
		<span class="gp-sep">·</span>
		<span><?= gp_e(gp_t('logs_shown')) ?>: <?= gp_e(gp_latin(count($rows))) ?></span>
		<?php if ($rows && !empty($meta['to'])): ?>
		<span class="gp-sep">·</span>
		<span data-logs="range"><?= gp_e(sprintf(gp_t('logs_range'), gp_num((int)$meta['from']), gp_num((int)$meta['to']), gp_num($f_filtered ? $meta['filtered_total'] : $meta['total']))) ?></span>
		<?php endif; ?>
		<span class="gp-sep">·</span> <?= gp_docs_link('14-REASON-CODES.md', '', 'logs_reason_docs') ?>
<?php $logs_meta = ob_get_clean(); ?>
<?= gp_page_header(gp_t('logs_title'), array('sub' => gp_t('logs_sub'), 'meta_html' => '<span class="gp-latin">' . $logs_meta . '</span>',
	'after_html' => !empty($meta['gz']) ? '<p class="gp-note alert alert-secondary" data-logs="gz" role="status">' . gp_e(gp_t('logs_gz_note')) . '</p>' : '')) ?>

<?php
// The filter bar (Round 8 P3): quick fields (time range, Action, Path, IP address, User-Agent, Query parameter), the rest under
// "More filters" (a drawer on a phone), a chip for every key read from the URL, Apply / Clear, and the page's own Export CSV and
// Share link, which keep reproducing exactly this page. Every filter is a pair: an operator (is / is not, contains / does not
// contain) and a value. Choice fields take several values separated by commas (OR inside the field); fields are AND-ed. The
// operator travels as <key>_op=not.
$day_iso = substr((string)($f['date'] ?? ''), 0, 4) . '-' . substr((string)($f['date'] ?? ''), 4, 2) . '-' . substr((string)($f['date'] ?? ''), 6, 2);
ob_start(); ?>
		<?php $gp_fid = gp_fid(); ?><div class="gp-field" data-fbar-key="date">
			<span class="gp-label form-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_date')) ?></label><?= gp_tip('flt_date') ?></span>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr form-control" type="date" name="date" value="<?= gp_e($day_iso) ?>"<?= $dates ? ' min="' . gp_e(substr($dates[count($dates) - 1], 0, 4) . '-' . substr($dates[count($dates) - 1], 4, 2) . '-' . substr($dates[count($dates) - 1], 6, 2)) . '" max="' . gp_e(substr($dates[0], 0, 4) . '-' . substr($dates[0], 4, 2) . '-' . substr($dates[0], 6, 2)) . '"' : '' ?> data-logs="day">
		</div>
		<?php $gp_fid = gp_fid(); ?><div class="gp-field" data-fbar-key="t">
			<span class="gp-label form-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_jump')) ?></label><?= gp_tip('logs_jump') ?></span>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr form-control" type="time" name="t" step="60" value="<?= gp_e((string)($jump ?? '')) ?>" placeholder="14:30" data-logs="jump">
		</div>
		<?php foreach (gp_log_filter_quick() as $k) { echo gp_log_filter_field_html($k, $f, 'flt'); } ?>
		<?= gp_qfilter_fields_html($f, 'flt', 'qp') ?>
<?php
$quick_h = ob_get_clean();
$more_keys = array_values(array_diff(array_keys(gp_log_filter_fields()), gp_log_filter_quick()));
$more_h = '';
$more_n = 0;
foreach ($more_keys as $k) { $more_h .= gp_log_filter_field_html($k, $f, 'flt'); if ($k === 'method') { $more_h .= gp_qfilter_fields_html($f, 'flt', 'qs'); } if (isset($f[$k])) { $more_n++; } }
if (isset($f['qs'])) { $more_n++; }
foreach (array('esc_min', 'esc_max', 'sc_min', 'sc_max') as $k) { if (isset($f[$k])) { $more_n++; } }
$more_h .= gp_log_range_fields_html($f, 'flt');
ob_start(); ?>
		<label class="gp-field" data-fbar-key="n">
			<span class="gp-label form-label"><?= gp_e(gp_t('logs_page_size')) ?></span>
			<select class="gp-input gp-ltr form-select" name="n" data-logs="size">
				<?php foreach (gp_logp_sizes() as $psz): ?><option value="<?= (int)$psz ?>"<?= (int)$size === $psz ? ' selected' : '' ?>><?= (int)$psz ?></option><?php endforeach; ?>
			</select>
		</label>
<?php
$more_h .= ob_get_clean();
// The day is a key of the URL too (FL-3): an older day than the newest gets a chip, which takes the page back to the newest day.
$chips = gp_log_filter_chips($f, 'logs', array(), ($dates && (string)($f['date'] ?? '') !== (string)$dates[0]) ? array('date' => array(gp_t('logs_date'), '=')) : array());
ob_start(); ?>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="<?= $lq(array_merge($here, array('export' => 'csv'))) ?>" data-logs="export"
			title="<?= gp_e(gp_t('logs_export_hint')) ?>">
			<?= gp_e(gp_t('logs_export')) ?></a>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="<?= $lq($here) ?>" data-logs="share" data-copy-link><?= gp_e(gp_t('logs_share')) ?></a>
<?php
$tools_h = ob_get_clean();
echo gp_fbar_html(array('route' => 'logs', 'id' => 'fbar-logs', 'hidden' => array('x' => !empty($hide) ? '1' : '0'), 'quick' => $quick_h, 'more' => $more_h,
	'more_open' => $more_n > 0, 'more_n' => $more_n, 'chips' => $chips, 'n' => count($chips), 'clear' => 'index.php?r=logs', 'tools' => $tools_h));
echo gp_sf_panel_html($user ?? '', $role ?? '', 'logs', http_build_query(gp_filter_qs($f) + (!empty($jump_on) ? array('t' => (string)$jump) : array()) + array('n' => (int)$size)));
?>

<?php
// Position links: byte offsets (pos / dir) in the URL, so a page can be shared and reloaded. Newer / Older continue exactly where this page's
// scan stopped; First / Last of the day jump to its ends.
$nav_html = function ($where) use ($lq, $meta, $rows) {
	ob_start(); ?>
	<nav class="gp-logs-nav" aria-label="<?= gp_e(gp_t($where === 'top' ? 'logs_pager_top' : 'logs_pager_bottom')) ?>" data-logs="nav-<?= gp_e($where) ?>"><ul class="pagination pagination-sm mb-0">
		<li class="page-item"><a class="page-link" data-logs="first" href="<?= $lq(array('first' => 1)) ?>"><i class="bi bi-chevron-double-left me-1" aria-hidden="true"></i><?= gp_e(gp_t('logs_first')) ?></a></li>
		<?php if ($meta['older_pos'] !== null): ?><li class="page-item"><a class="page-link" data-logs="older" rel="next" href="<?= $lq(array('pos' => (int)$meta['older_pos'], 'dir' => 'back')) ?>"><i class="bi bi-chevron-left me-1" aria-hidden="true"></i><?= gp_e(gp_t('logs_older')) ?></a></li>
		<?php else: ?><li class="page-item disabled"><span class="page-link gp-btn-off" aria-disabled="true"><i class="bi bi-chevron-left me-1" aria-hidden="true"></i><?= gp_e(gp_t('logs_older')) ?></span></li><?php endif; ?>
		<?php if ($meta['newer_pos'] !== null): ?><li class="page-item"><a class="page-link" data-logs="newer" rel="prev" href="<?= $lq(array('pos' => (int)$meta['newer_pos'], 'dir' => 'fwd')) ?>"><?= gp_e(gp_t('logs_newer')) ?><i class="bi bi-chevron-right ms-1" aria-hidden="true"></i></a></li>
		<?php else: ?><li class="page-item disabled"><span class="page-link gp-btn-off" aria-disabled="true"><?= gp_e(gp_t('logs_newer')) ?><i class="bi bi-chevron-right ms-1" aria-hidden="true"></i></span></li><?php endif; ?>
		<li class="page-item"><a class="page-link" data-logs="last" href="<?= $lq(array()) ?>"><?= gp_e(gp_t('logs_last')) ?><i class="bi bi-chevron-double-right ms-1" aria-hidden="true"></i></a></li>
	</ul></nav>
	<?php return ob_get_clean();
};
$mctx_v = gp_monitor_ctx();
$any_sel = (bool)$mctx_v['select'];
$skip_ips = gp_log_skip_ips();
$skip_hits = isset($f['ip']) ? gp_log_skip_hits($f['ip'], $skip_ips) : array();
?>
<?php if ($skip_ips): ?>
<p class="gp-note alert alert-secondary" data-logs="skip-ips"><?= gp_e(sprintf(gp_t('logs_skip_ips'), gp_num(count($skip_ips)))) ?> (<a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a>)</p>
<?php endif; ?>
<?php if ($any_sel): ?>
<p class="gp-note alert alert-secondary" data-logs="hidden-chip" role="status">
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
<?php if (!$rows): ?><?= $nav_html('top') ?><?php endif; ?>
<?php if (!empty($meta['budget_stop'])):
	// A filtered scan stopped by its time budget: how far it got, and a link that resumes exactly there (the Older / Newer offset).
	$bs_back = ($meta['dir'] ?? 'back') !== 'fwd';
	$bs_pos = $bs_back ? $meta['older_pos'] : $meta['newer_pos'];
	$bs_t = function ($ts) { return $ts > 0 ? date('H:i', (int)$ts) : '—'; }; ?>
<div class="gp-note gp-note-strong alert alert-warning" data-logs="budget" role="status"><span class="gp-latin"><?= gp_e(sprintf(gp_t($bs_back ? 'logs_searched_back' : 'logs_searched_fwd'),
	$bs_t($meta['ts_from']), $bs_t($meta['ts_to']), gp_num((int)$meta['decisions']), gp_num(max((int)$meta['total'], (int)$meta['decisions'])))) ?></span>
	<?php if ($bs_pos !== null): ?><a class="gp-link" data-logs="continue" href="<?= $lq(array('pos' => (int)$bs_pos, 'dir' => $bs_back ? 'back' : 'fwd')) ?>"><?= gp_e(gp_t($bs_back ? 'logs_continue_older' : 'logs_continue_newer')) ?></a><?php endif; ?></div>
<?php elseif (!empty($meta['capped'])): ?>
<div class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('logs_capped')) ?></div>
<?php endif; ?>

<?php if (!$rows && $skip_hits): ?>
<div class="gp-card card card-body" data-logs="skip-hit"><p class="gp-note gp-note-strong alert alert-warning" role="status"><?= gp_e(sprintf(gp_t('logs_skip_hit'), implode(', ', $skip_hits))) ?> <a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a></p></div>
<?php elseif (!$rows): ?>
<div class="gp-card card card-body"><p class="gp-help"><?= gp_e(gp_t('no_results')) ?></p>
	<?php if (!empty($pipeline) && is_array($pipeline) && $pipeline['verdict'] !== 'ok'): ?>
	<p class="gp-help"><span class="gp-badge gp-badge-bad badge"><?= gp_e(gp_t('pipe_' . $pipeline['verdict'])) ?></span></p>
	<?php endif; ?></div>
<?php else: ?>

<?php
// TB-4 / TB-5 / PF-2 (2026.11.54): the rows are a table for assistive technology (role=table, a visible header row, cells), each row has ONE
// Details control, and the Details panel is fetched when it is opened (D5): Look up a visitor and Quick block moved into it. The link
// works without JavaScript (the panel on a page of its own); the script turns it into a button that loads the panel in place.
$detail_q = function ($row) use ($f) {
	return gp_logs_qs(array('date' => (string)($f['date'] ?? '')), array('row' => (int)($row['_s'] ?? 0), 'rid' => (string)($row['rid'] ?? '')));
};
?>
<section class="card gp-log-card" aria-label="<?= gp_e(gp_t('logs_title')) ?>">
<div class="card-header gp-log-card-head"><?= $nav_html('top') ?></div>
<div class="card-body p-0">
<span id="gp-logs-l10n" hidden data-loading="<?= gp_e(gp_t('logs_detail_loading')) ?>" data-error="<?= gp_e(gp_t('logs_detail_error')) ?>"></span>
<div class="gp-log-list gp-latin" role="table" aria-label="<?= gp_e(gp_t('logs_title')) ?>" aria-rowcount="<?= count($rows) + 1 ?>" data-logs="table">
	<div class="gp-log-line gp-log-head" role="row" aria-rowindex="1">
		<span role="columnheader"><?= gp_th_time('logs_time') ?></span>
		<span role="columnheader"><?= gp_e(gp_t('logs_act')) ?></span>
		<span role="columnheader"><?= gp_e(gp_t('logs_request')) ?></span>
		<span role="columnheader"><?= gp_e(gp_t('logs_rq')) ?></span>
		<span role="columnheader"><?= gp_e(gp_t('logs_ip')) ?></span>
		<span role="columnheader" class="gp-num"><?= gp_e(gp_t('logs_score')) ?></span>
		<span role="columnheader" class="gp-num">HTTP</span>
		<span role="columnheader"><span class="sr-only"><?= gp_e(gp_t('logs_detail')) ?></span></span>
	</div>
	<?php foreach ($rows as $i => $row):
		$act = (string)($row['act'] ?? '');
		$badge = 'gp-badge-off';
		if ($act === 'allow' || $act === 'allow_bot' || $act === 'allow_preview' || $act === 'allow_override') { $badge = 'gp-badge-on'; }
		elseif ($act === '403' || $act === 'nonce_bad' || $act === 'nonce_replay' || $act === 'pow_bad') { $badge = 'gp-badge-bad'; }
		elseif ($act === '429' || $act === 'challenge' || $act === 'mint_limited') { $badge = 'gp-badge-warn'; }
		$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null;
		$detail_id = 'gp-d-' . (int)$i;
		$ts = (int)($row['ts'] ?? 0);
		$sc = (int)($row['sc'] ?? 0);
		$esc = (int)($row['esc'] ?? 0);
		$score_cls = $esc >= 60 ? 'gp-badge-bad' : ($esc >= 30 ? 'gp-badge-warn' : 'gp-badge-off');
		$reasons = array_values(array_filter((array)($row['rs'] ?? array()), 'is_string'));
		$can_detail = isset($row['_s'], $row['rid']) && is_scalar($row['rid']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$row['rid']);
	?>
	<div class="gp-log" role="rowgroup">
		<div class="gp-log-line" role="row" aria-rowindex="<?= (int)$i + 2 ?>">
			<span class="gp-log-cell" role="cell"><time class="gp-log-time gp-ltr" datetime="<?= gp_e(gmdate('c', $ts)) ?>"
				title="<?= gp_e(date('Y-m-d H:i:s', $ts)) ?>"><?= gp_e(date('H:i:s', $ts)) ?></time></span>
			<div class="gp-log-acts" role="cell">
				<span class="gp-badge <?= $badge ?> gp-ltr badge" title="<?= gp_e(gp_field_name('act')) ?>"><?= gp_e(gp_field_value('act', $act)) ?> <code class="gp-reason-code"><?= gp_e($act) ?></code></span>
				<?php if ((int)($row['sh'] ?? 0) === 1): ?>
					<span class="gp-badge gp-badge-info badge"><?= gp_e(gp_t('logs_shadow')) ?></span>
				<?php endif; ?>
				<?php if ((int)($row['hold'] ?? 0) === 1): ?>
					<span class="gp-badge gp-badge-info badge"><?= gp_e(gp_t('logs_holdout')) ?></span>
				<?php endif; ?>
				<?php if ((string)($row['ovr'] ?? '') !== ''): ?>
					<span class="gp-badge gp-badge-warn gp-ltr badge" title="<?= gp_e(gp_field_name('ovr')) ?>"><?= gp_e(gp_field_value('ovr', $row['ovr'])) ?> <code class="gp-reason-code"><?= gp_e($row['ovr']) ?></code></span>
				<?php endif; ?>
			</div>
			<div class="gp-log-req gp-ltr" role="cell">
				<span class="gp-log-method"><?= gp_e($row['m'] ?? '') ?></span>
				<?php $p_raw = (string)($row['p'] ?? ''); $p_show = gp_url_show($p_raw); ?>
				<span class="gp-log-path"<?= $p_show !== $p_raw ? ' title="' . gp_e($p_raw) . '"' : '' ?>><?= gp_e($p_show) ?></span>
			</div>
			<div class="gp-log-rq gp-ltr" role="cell"><span class="gp-log-lbl" aria-hidden="true"><?= gp_e(gp_t('logs_rq')) ?></span> <?= gp_route_query_html((string)($row['p'] ?? ''), (string)($row['q'] ?? '')) ?></div>
			<div class="gp-log-ip gp-ltr" role="cell"><span class="gp-log-lbl" aria-hidden="true"><?= gp_e(gp_t('logs_ip')) ?></span> <?= gp_e($row['ip'] ?? '') ?>
				<?php if ((string)($row['cc'] ?? '') !== ''): ?><span class="gp-badge gp-badge-off badge" data-cc><?= gp_flag_html((string)$row['cc']) ?></span><?php endif; ?></div>
			<div class="gp-log-score gp-ltr" role="cell"
				title="<?= gp_e(gp_t('logs_sc')) ?> / <?= gp_e(gp_t('logs_esc')) ?>">
				<span class="gp-log-lbl" aria-hidden="true"><?= gp_e(gp_t('logs_score')) ?></span>
				<?php if ($sc !== $esc): ?><span class="gp-log-base"><?= gp_e(gp_latin($sc)) ?> →</span><?php endif; ?>
				<span class="gp-badge <?= $score_cls ?> badge"><?= gp_e(gp_latin($esc)) ?></span>
			</div>
			<div class="gp-log-status gp-ltr" role="cell">
				<span class="gp-log-lbl" aria-hidden="true">HTTP</span>
				<?php if ($out !== null && isset($out['st'])): ?>
					<span class="gp-badge <?= gp_log_status_badge($out['st']) ?> badge"><?= gp_e(gp_latin((int)$out['st'])) ?></span>
				<?php else: ?><span class="gp-log-none"><?= $dash ?></span><?php endif; ?>
			</div>
			<div class="gp-log-actions" role="cell">
				<?php if ($can_detail): ?>
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= gp_e($detail_q($row)) ?>" data-log-detail="<?= gp_e($detail_id) ?>"
					data-src="<?= gp_e($detail_q($row) . '&frag=1') ?>"><?= gp_e(gp_t('logs_detail')) ?><span class="sr-only"> <?= gp_e(date('H:i:s', $ts) . ' ' . (string)($row['m'] ?? '') . ' ' . gp_cut(gp_url_show((string)($row['p'] ?? '')), 60)) ?></span></a>
				<?php endif; ?>
			</div>
		</div>
		<?php if ($reasons): ?>
		<div class="gp-log-sub" role="row"><div class="gp-log-reasons gp-ltr" role="cell" aria-colspan="8">
			<?php foreach ($reasons as $reason): ?>
				<?= gp_reason_badge($reason) ?>
			<?php endforeach; ?>
		</div></div>
		<?php endif; ?>
		<?php if ($can_detail): ?>
		<div class="gp-log-sub" role="row"><div role="cell" aria-colspan="8">
			<div class="gp-log-detail" id="<?= gp_e($detail_id) ?>" role="region" aria-label="<?= gp_e(gp_t('logs_detail')) ?>" hidden data-logs="detail"></div>
		</div></div>
		<?php endif; ?>
	</div>
	<?php endforeach; ?>
</div>
</div>
<div class="card-footer gp-log-card-foot"><?= $nav_html('bottom') ?></div>
</section>
<?php endif; ?>
