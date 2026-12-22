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
<?php
// 2026.12.18: which search this page is. The index search (panel/logsearch.php) is the Request log's default; this day view is what the page
// falls back to when the index cannot be used, and what an operator opens on purpose ("Day view"). One compact line in the page header
// says which and why (not a full alert box: the rows stay where the Metis layout puts them).
$lxv = isset($lx) && is_array($lx) ? $lx : null;
$lx_line = '';
if ($lxv !== null) {
	if ($lxv['mode'] === 'index') {
		$lx_all = gp_logs_qs(array_diff_key($f, array('date' => 1)));
		$lx_line = '<p class="gp-lx-mode small mb-0" data-logs="lx-mode" data-lx-mode="day" role="status"><i class="bi bi-info-circle" aria-hidden="true"></i> '
			. gp_e(gp_t('lx_day_note')) . ' <a class="gp-link" href="' . gp_e($lx_all) . '" data-logs="lx-all">' . gp_e(gp_t('lx_day_back')) . '</a></p>';
	} else {
		$lx_why = in_array($lxv['why'], array('off', 'no_driver', 'old_sqlite', 'missing', 'building', 'broken'), true) ? $lxv['why'] : 'missing';
		$lx_msg = $lx_why === 'old_sqlite' ? sprintf(gp_t('lx_fb_old_sqlite'), GP_LX_MIN_SQLITE, (string)$lxv['sqlite']) : gp_t('lx_fb_' . $lx_why);
		$lx_line = '<p class="gp-lx-mode small mb-0" data-logs="lx-mode" data-lx-mode="fallback" data-lx-why="' . gp_e($lx_why) . '" role="status"><i class="bi bi-info-circle" aria-hidden="true"></i> '
			. gp_e($lx_msg) . ' <a class="gp-link" href="index.php?r=jobs#jobs-logindex">' . gp_e(gp_t('lx_fb_where')) . '</a></p>';
	}
}
?>
<?= gp_page_header(gp_t('logs_title'), array('sub' => gp_t('logs_sub'), 'meta_html' => '<span class="gp-latin">' . $logs_meta . '</span>',
	'after_html' => $lx_line . (!empty($meta['gz']) ? '<p class="gp-note alert alert-secondary" data-logs="gz" role="status">' . gp_e(gp_t('logs_gz_note')) . '</p>' : ''))) ?>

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
<?php elseif (!empty($meta['unread_newer'])): ?>
<div class="gp-note gp-note-strong alert alert-warning" data-logs="cut" role="status"><?= gp_e(sprintf(gp_t('logs_gz_cut'), $meta['read_to'] > 0 ? date('H:i', (int)$meta['read_to']) : '—')) ?></div>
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

<?php // The rows (panel/views/logs_rows.php: one markup for this day view and the index search), in the Metis table card with the Older /
// Newer links in its header and footer. ?>
<?= gp_lxs_rows_html($rows, array('mode' => 'day', 'wrap' => true, 'start' => 0, 'f' => $f,
	'back' => gp_logs_qs($f, array('n' => (int)$size, 'x' => !empty($hide) ? '1' : '0', 'pos' => (int)($meta['pos'] ?? 0), 'dir' => ($meta['dir'] ?? '') === 'fwd' ? 'fwd' : 'back')), 'card' => array('head' => $nav_html('top'), 'foot' => $nav_html('bottom')))) ?>
<?php endif; ?>
