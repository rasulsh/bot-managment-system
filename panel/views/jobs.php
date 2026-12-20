<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Background jobs: health of every cron job (from the status the cron wrapper records on each run),
// the crontab check, the panel's job queue and the jobs started from the panel. The panel only ever writes a
// typed JSON envelope onto a Redis list; the Python worker calls the matching function in-process. Nothing
// here builds or runs a command line. Error text comes from log files that were redacted when written and is
// shown escaped.
$health = isset($health) && is_array($health) ? $health : array();
$detail = isset($detail) ? (string)$detail : '';
$cron = isset($cron) && is_array($cron) ? $cron : array('mode' => 'none', 'report' => null, 'age' => null);
$queue = isset($queue) && is_array($queue) ? $queue : array('length' => 0, 'oldest_age' => null, 'stuck' => false, 'redis' => false);
$cron_lines = isset($cron_lines) && is_array($cron_lines) ? $cron_lines : array();
?>
<?php if ($detail !== '' && isset($health[$detail])): ?>
<?= gp_page_header(gp_job_name($detail), array('crumbs' => array(array(gp_t('job_title'), 'index.php?r=jobs'), array(gp_job_name($detail), '')),
	'sub' => gp_t('job_detail_sub'), 'meta_html' => '<span class="gp-tech">' . gp_e($detail) . '</span>',
	'actions_html' => gp_button(gp_t('job_back'), 'secondary', array('href' => 'index.php?r=jobs', 'size' => 'sm')))) ?>
<?php else: ?>
<?= gp_page_header(gp_t('job_title'), array('sub' => gp_t('job_sub'), 'meta_html' => gp_e(gp_t('job_needs_worker')))) ?>
<?php endif; ?>

<?php if (!$redis_up): ?>
<div class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('job_needs_redis')) ?></div>
<?php endif; ?>
<?php if (!empty($queue['stuck'])): ?>
<div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('al_queue_stuck')) ?>: <?= gp_e((string)(int)floor($queue['oldest_age'] / 60)) ?> min</div>
<?php endif; ?>

<?php /* ---------------------------------------------------- detail of one job */ ?>
<?php if ($detail !== '' && isset($health[$detail])): $h = $health[$detail]; ?>
<section class="gp-card card" id="job-detail" aria-labelledby="job-detail-h">
	<div class="card-header"><h2 class="gp-card-title card-title" id="job-detail-h"><span><?= gp_job_name_html($detail) ?></span>
		<?php $jst = gp_dash_job_state($detail, $h, $cron); ?><span class="gp-badge <?= gp_job_badge($jst) ?> badge"><?= gp_e(gp_t('job_s_' . $jst)) ?></span></h2></div>
	<div class="card-body">
	<dl class="gp-props">
		<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('job_c_success')) ?></dt><dd class="gp-prop-val"><?= $h['last_success'] > 0 ? gp_e(gmdate('Y-m-d H:i:s', $h['last_success'])) . ' UTC (' . gp_e(gp_age($h['last_success'])) . ' ' . gp_e(gp_t('ago')) . ')' : '—' ?></dd></div>
		<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('job_c_failure')) ?></dt><dd class="gp-prop-val"><?= $h['last_failure'] > 0 ? gp_e(gmdate('Y-m-d H:i:s', $h['last_failure'])) . ' UTC (' . gp_e(gp_age($h['last_failure'])) . ' ' . gp_e(gp_t('ago')) . ')' : '—' ?></dd></div>
		<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('job_c_next')) ?></dt><dd class="gp-prop-val"><?= $h['next_expected'] > 0 ? gp_e(gmdate('Y-m-d H:i', $h['next_expected'])) . ' UTC' : '—' ?></dd></div>
		<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('job_c_runs')) ?></dt><dd class="gp-prop-val"><?= gp_e(gp_num($h['runs'])) ?> · <?= gp_e(gp_t('job_c_failures')) ?> <?= gp_e(gp_num($h['failures'])) ?> · <?= gp_e(gp_t('job_c_skipped')) ?> <?= gp_e(gp_num($h['skipped'])) ?> · <?= gp_e(gp_t('job_c_duration')) ?> <?= gp_e(gp_num($h['duration'])) ?> s · exit <?= gp_e((string)$h['last_exit']) ?></dd></div>
		<?php if ($h['skew']): ?><div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('job_skew')) ?></dt><dd class="gp-prop-val"><?= gp_e(gp_t('job_skew_text')) ?></dd></div><?php endif; ?>
	</dl>
	<?php foreach ($h['warnings'] as $w): ?><p class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('job_s_warning')) ?>: <?= gp_e($w) ?></p><?php endforeach; ?>
	<?php foreach ($h['notes'] as $w): ?><p class="gp-note alert alert-secondary" role="status"><?= gp_e(gp_t('job_notes')) ?>: <?= gp_e($w) ?></p><?php endforeach; ?>
	<?php if (is_array($h['result'])): ?>
	<div class="gp-card-title card-title" style="margin-top:.75rem"><?= gp_e(gp_t('job_result')) ?></div>
	<dl class="gp-props"><?php foreach ($h['result'] as $rk => $rv): ?>
		<div class="gp-prop"><dt class="gp-prop-name gp-mono"><?= gp_e((string)$rk) ?></dt><dd class="gp-prop-val"><?= gp_e(is_scalar($rv) ? (string)$rv : json_encode($rv)) ?></dd></div>
	<?php endforeach; ?></dl>
	<?php endif; ?>
	<?php if ($h['last_error'] !== ''): ?>
	<div class="gp-card-title card-title" style="margin-top:.75rem"><?= gp_e(gp_t('job_last_error')) ?></div>
	<pre class="gp-mono gp-ltr gp-pre"><?= gp_e($h['last_error']) ?></pre>
	<?php endif; ?>
	<?php foreach ($errors as $eb): ?>
	<div class="gp-card-title card-title" style="margin-top:.75rem"><?= gp_e(gp_t('job_captured')) ?></div>
	<pre class="gp-mono gp-ltr gp-pre"><?= gp_e($eb) ?></pre>
	<?php endforeach; ?>
	<?php if ($h['state'] === 'failing'): ?>
	<form method="post" action="index.php?r=jobs">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<button class="gp-btn gp-btn-ghost btn btn-outline-secondary" type="submit" name="seen" value="<?= gp_e($detail) ?>"<?= $h['seen'] ? ' disabled' : '' ?>><?= gp_e(gp_t($h['seen'] ? 'job_seen_already' : 'job_mark_seen')) ?></button>
		<span class="gp-help"><?= gp_e(gp_t('job_seen_help')) ?></span>
	</form>
	<?php endif; ?>
	<?= gp_msg('jobs-detail') ?>
	<?php if ($runs): ?>
	<div class="gp-card-title card-title" style="margin-top:.75rem"><?= gp_e(gp_t('job_recent_runs')) ?></div>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle">
		<thead class="table-light"><tr><th><?= gp_th_time('job_c_when', true) ?></th><th><?= gp_e(gp_t('job_c_state')) ?></th><th>exit</th><th><?= gp_e(gp_t('job_c_duration')) ?></th><th><?= gp_e(gp_t('job_c_error')) ?></th></tr></thead>
		<tbody><?php foreach ($runs as $r): ?>
		<tr><td class="gp-mono"><?= gp_e(gmdate('m-d H:i:s', (int)($r['end'] ?? 0))) ?></td><td><?= gp_e((string)($r['status'] ?? '')) ?></td><td class="gp-mono"><?= gp_e((string)($r['exit'] ?? '')) ?></td>
			<td class="gp-mono"><?= gp_e((string)($r['duration'] ?? '')) ?> s</td><td class="gp-mono gp-ltr"><?= gp_e((string)($r['error'] ?? '')) ?></td></tr>
		<?php endforeach; ?></tbody></table></div>
	<?php endif; ?>
	<p><a href="index.php?r=jobs" data-job-back>&larr; <?= gp_e(gp_t('job_back')) ?></a></p>
	</div>
</section>
<?php endif; ?>

<?php /* ---------------------------------------------------- health table */ ?>
<div class="gp-card card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('job_health')) ?></div></div>
	<div class="card-body">
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle">
		<thead class="table-light"><tr><th><?= gp_e(gp_t('job_c_job')) ?></th><th><?= gp_e(gp_t('job_c_state')) ?></th><th><?= gp_e(gp_t('job_c_success')) ?></th>
			<th><?= gp_e(gp_t('job_c_failure')) ?></th><th><?= gp_th_time('job_c_next', true) ?></th><th><?= gp_e(gp_t('job_c_error')) ?></th></tr></thead>
		<tbody>
		<?php foreach ($health as $jn => $h): ?>
		<tr>
			<td><a href="index.php?r=jobs&amp;job=<?= gp_u($jn) ?>#job-detail"><?= gp_job_name_html($jn) ?></a><br>
				<span class="gp-help"><?= gp_e(gp_t($h['required'] ? 'job_required' : 'job_recommended')) ?> · <?= gp_e(gp_t('job_every')) ?> <?= gp_e(gp_num((int)($h['interval'] / 60))) ?> min</span></td>
			<td><?php $jst = gp_dash_job_state($jn, $h, $cron); ?><span class="gp-badge <?= gp_job_badge($jst) ?> badge"><?= gp_e(gp_t('job_s_' . $jst)) ?></span><?= $h['seen'] ? ' <span class="gp-help">' . gp_e(gp_t('job_seen')) . '</span>' : '' ?></td>
			<td class="gp-mono"><?= $h['last_success'] > 0 ? gp_e(gp_age($h['last_success'])) . ' ' . gp_e(gp_t('ago')) : '—' ?></td>
			<td class="gp-mono"><?= $h['last_failure'] > 0 ? gp_e(gp_age($h['last_failure'])) . ' ' . gp_e(gp_t('ago')) : '—' ?></td>
			<td class="gp-mono"><?= $h['next_expected'] > 0 ? gp_e(gmdate('m-d H:i', $h['next_expected'])) . ' UTC' : '—' ?></td>
			<td class="gp-mono gp-ltr"><?= gp_e(substr($h['first_line'], 0, 120)) ?></td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<p class="gp-help"><?= gp_e(gp_t('job_health_help')) ?></p>
	</div>
</div>

<?php /* ---------------------------------------------------- the Request log's search index (2026.12.18) */ ?>
<?php if (isset($lxc) && is_array($lxc)):
	$lst = $lxc['state']; $ls = $lxc['status']; $lj = $lxc['job']; $lreq = $lxc['request'];
	$lbf = is_array($ls['backfill'] ?? null) ? $ls['backfill'] : array('state' => 'none');
	$lmode = $lst['mode'] === 'index' ? 'index' : (in_array($lst['why'], array('off', 'no_driver', 'old_sqlite', 'missing', 'building', 'broken'), true) ? $lst['why'] : 'missing');
	$ladmin = gp_acl_allows($role ?? '', 'jobs', 'POST');
	$lrun = ($lbf['state'] ?? '') === 'running';
	$lpct = (int)($lbf['bytes_total'] ?? 0) > 0 ? min(100, (int)floor(100 * (int)($lbf['bytes_done'] ?? 0) / (int)$lbf['bytes_total'])) : 0;
	$lrow = function ($k, $v, $attr = '') { return '<div class="gp-stat-row"' . $attr . '><span class="gp-stat-key">' . gp_e($k) . '</span><span class="gp-stat-val">' . $v . '</span></div>'; }; ?>
<section class="gp-card card gp-lx-card" id="jobs-logindex" aria-labelledby="jobs-logindex-h" data-lx-card="<?= gp_e($lmode) ?>">
	<div class="card-header"><h2 class="gp-card-title card-title" id="jobs-logindex-h"><?= gp_e(gp_t('lx_card_title')) ?></h2></div>
	<div class="card-body">
	<?= gp_msg('jobs-logindex') ?>
	<p class="gp-help"><?= gp_e(gp_t('lx_card_help')) ?><?= gp_tip('lx_card') ?></p>
	<?php if ($lxc['lag_warn'] && $lst['why'] !== 'off'): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-lx="card-lag"><?= gp_e(sprintf(gp_t('lx_card_lag'), gp_lxs_ago((int)$lst['lag']))) ?></div>
	<?php endif; ?>
	<?php if (is_array($ls) && empty($ls['ok']) && (string)($ls['error'] ?? '') !== ''): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-lx="card-error"><?= gp_e(gp_t('lx_card_error')) ?> <code class="gp-mono gp-ltr"><?= gp_e(substr((string)$ls['error'], 0, 300)) ?></code></div>
	<?php endif; ?>
	<?php if ($lmode === 'no_driver' || (is_array($ls) && ($ls['mode'] ?? '') === 'no_driver')): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="status" data-lx="card-driver"><?= gp_e(gp_t('lx_card_no_driver')) ?></div>
	<?php endif; ?>
	<?= $lrow(gp_t('lx_card_mode'), '<span class="gp-badge ' . ($lmode === 'index' ? 'gp-badge-on' : ($lmode === 'off' ? 'gp-badge-off' : 'gp-badge-warn')) . ' badge" data-lx="card-mode">'
		. gp_e(gp_t('lx_cm_' . $lmode)) . '</span>') ?>
	<?= $lrow(gp_t('lx_card_rows'), '<span class="gp-mono" data-lx="card-rows">' . gp_e(gp_num((int)($ls['rows'] ?? 0))) . '</span>') ?>
	<?= $lrow(gp_t('lx_card_size'), '<span class="gp-mono">' . gp_e(gp_bytes((int)$lxc['bytes'])) . '</span>') ?>
	<?= $lrow(gp_t('lx_card_days'), '<span class="gp-mono" data-lx="card-days">' . gp_e(sprintf(gp_t('lx_card_days_v'), gp_num((int)($ls['files'] ?? 0)), gp_num((int)$lxc['days_disk']), gp_num((int)$lxc['keep'])))
		. '</span>' . ((string)($ls['scope_from'] ?? '') !== '' ? ' <span class="gp-help">' . gp_e(sprintf(gp_t('lx_card_from'), gp_lxs_iso((string)$ls['scope_from']))) . '</span>' : '')) ?>
	<?= $lrow(gp_t('lx_card_newest'), (int)($ls['newest_ts'] ?? 0) > 0 ? '<span class="gp-mono">' . gp_e(date('Y-m-d H:i:s', intdiv((int)$ls['newest_ts'], 1000))) . '</span>' : '—') ?>
	<?= $lrow(gp_t('lx_card_last'), is_array($ls) && (int)($ls['last_run'] ?? 0) > 0 ? gp_e(gp_age((int)$ls['last_run'])) . ' ' . gp_e(gp_t('ago')) . ' <span class="gp-help">(' . gp_e(sprintf(gp_t('lx_card_run_ms'), gp_num((int)($ls['run_ms'] ?? 0)))) . ')</span>' : gp_e(gp_t('lx_card_never'))) ?>
	<?= $lrow(gp_t('lx_card_lag_k'), $lst['lag'] !== null ? '<span class="gp-badge ' . ($lxc['lag_warn'] ? 'gp-badge-warn' : 'gp-badge-on') . ' badge" data-lx="card-lag-v">' . gp_e(gp_lxs_ago((int)$lst['lag'])) . '</span>' : '—') ?>
	<?php if ((int)($ls['bad_lines'] ?? 0) > 0): ?><?= $lrow(gp_t('lx_card_bad'), '<span class="gp-mono">' . gp_e(gp_num((int)$ls['bad_lines'])) . '</span>') ?><?php endif; ?>
	<?php
	$lbtxt = gp_t('lx_bf_none');
	if ($lrun) { $lbtxt = sprintf(gp_t('lx_bf_running'), gp_num((int)($lbf['days_done'] ?? 0)), gp_num((int)($lbf['days_total'] ?? 0)), gp_num($lpct)) . ((int)($lbf['eta_s'] ?? 0) > 0 ? ' ' . sprintf(gp_t('lx_bf_eta'), gp_lxs_ago((int)$lbf['eta_s'])) : ''); }
	elseif (($lbf['state'] ?? '') === 'done') { $lbtxt = sprintf(gp_t('lx_bf_done'), gp_num((int)($lbf['days_done'] ?? 0)), (int)($lbf['finished'] ?? 0) > 0 ? gp_age((int)$lbf['finished']) . ' ' . gp_t('ago') : ''); }
	elseif (($lbf['state'] ?? '') === 'cancelled') { $lbtxt = gp_t('lx_bf_cancelled'); }
	if (!empty($lreq['backfill']) || !empty($lreq['rebuild']) || !empty($lreq['cancel'])) { $lbtxt .= ' ' . gp_t(!empty($lreq['cancel']) ? 'lx_bf_req_cancel' : (!empty($lreq['rebuild']) ? 'lx_bf_req_rebuild' : 'lx_bf_req_backfill')); }
	?>
	<?= $lrow(gp_t('lx_card_backfill'), '<span data-lx="card-backfill">' . gp_e($lbtxt) . '</span>' . ($lrun ? '<div class="progress mt-1" role="progressbar" aria-label="' . gp_e(gp_t('lx_card_backfill')) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int)$lpct . '" data-lx="card-progress">'
		. '<div class="progress-bar" style="width:' . (int)$lpct . '%"></div></div>' : '')) ?>
	<?php if ((int)$lxc['missing_days'] > 0 && $lmode === 'index' && !$lrun): ?>
	<p class="gp-note alert alert-secondary" data-lx="card-missing"><?= gp_e(sprintf(gp_t('lx_card_missing'), gp_num((int)$lxc['missing_days']))) ?></p>
	<?php endif; ?>
	<?= $lrow(gp_t('lx_card_web'), '<span class="gp-mono gp-ltr">PHP ' . gp_e($lxc['web']['php']) . ' · ' . gp_e($lxc['web']['driver'] !== '' ? $lxc['web']['driver'] : gp_t('lx_card_none')) . ($lxc['web']['sqlite'] !== '' ? ' · SQLite ' . gp_e($lxc['web']['sqlite']) : '') . '</span>') ?>
	<?= $lrow(gp_t('lx_card_job'), is_array($ls) ? '<span class="gp-mono gp-ltr">PHP ' . gp_e((string)($ls['php'] ?? '')) . ' · ' . gp_e((string)($ls['driver'] ?? '') !== '' ? (string)$ls['driver'] : gp_t('lx_card_none')) . ((string)($ls['sqlite'] ?? '') !== '' ? ' · SQLite ' . gp_e((string)$ls['sqlite']) : '') . '</span>' : '—') ?>
	<?php if (is_array($lj)): ?>
	<?= $lrow(gp_t('lx_card_wrapper'), (int)($lj['last_end'] ?? 0) > 0 ? gp_e(gp_age((int)$lj['last_end'])) . ' ' . gp_e(gp_t('ago')) . ((int)($lj['last_exit'] ?? 0) !== 0 ? ' <span class="gp-badge gp-badge-bad badge">exit ' . gp_e((string)(int)$lj['last_exit']) . '</span>' : '') : '—') ?>
	<?php endif; ?>
	<?php if (is_array($ls) && isset($ls['max_rps'])): ?>
	<?= $lrow(gp_t('lx_card_limits'), '<span data-lx="card-limits">' . gp_e((int)$ls['max_rps'] > 0 ? sprintf(gp_t('lx_card_limits_v'), gp_num((int)($ls['throttle'] ?? 0)), gp_num((int)$ls['max_rps']), gp_num((int)($ls['batch'] ?? 0)))
		: sprintf(gp_t('lx_card_limits_nr'), gp_num((int)($ls['throttle'] ?? 0)), gp_num((int)($ls['batch'] ?? 0)))) . '</span>' . gp_tip('lx_card_limits')) ?>
	<?php endif; ?>
	<?= $lrow(gp_t('lx_card_file'), '<code class="gp-mono gp-ltr">' . gp_e($lst['path']) . '</code>') ?>
	<p class="gp-help"><?= gp_e(gp_t('lx_card_runs')) ?> <code class="gp-mono gp-ltr">php scripts/logindex.php backfill</code></p>
	<?php if ($ladmin): ?>
	</div>
	<div class="card-footer gp-lx-card-foot">
	<div class="gp-row-head" data-lx="card-actions">
	<form method="post" action="index.php?r=jobs" class="gp-row-head">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php if ($lmode !== 'off'): ?>
		<?php if (!$lrun): ?><button class="gp-btn gp-btn-primary gp-btn-sm btn btn-primary btn-sm" type="submit" name="logindex" value="backfill" data-lx="card-backfill-btn"><?= gp_e(gp_t('lx_btn_backfill')) ?></button><?php endif; ?>
		<?php if ($lrun || !empty($lreq['backfill'])): ?><button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="logindex" value="cancel" data-lx="card-cancel-btn"><?= gp_e(gp_t('lx_btn_cancel')) ?></button><?php endif; ?>
		<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="logindex" value="off" data-lx="card-off-btn"><?= gp_e(gp_t('lx_btn_off')) ?></button>
		<?php else: ?>
		<button class="gp-btn gp-btn-primary gp-btn-sm btn btn-primary btn-sm" type="submit" name="logindex" value="on" data-lx="card-on-btn"><?= gp_e(gp_t('lx_btn_on')) ?></button>
		<?php endif; ?>
	</form>
	<?php if ($lmode !== 'off'): ?>
	<form method="post" action="index.php?r=jobs" class="gp-row-head" data-confirm="<?= gp_e(gp_t('lx_rebuild_confirm')) ?>">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="logindex" value="rebuild" data-lx="card-rebuild-btn"><?= gp_e(gp_t('lx_btn_rebuild')) ?></button>
	</form>
	<?php endif; ?>
	</div>
	<p class="gp-help mb-0"><?= gp_e(gp_t('lx_card_btn_help')) ?></p>
	</div>
	<?php else: ?>
	</div>
	<?php endif; ?>
</section>
<?php endif; ?>

<?php /* ---------------------------------------------------- crontab check */ ?>
<div class="gp-card card" id="cron-check">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('cron_check_title')) ?>
		<form method="post" action="index.php?r=jobs#cron-check" style="display:inline">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="cron_refresh" value="1"><?= gp_e(gp_t('cron_refresh_btn')) ?></button>
		</form></div></div>
	<div class="card-body">
	<?= gp_msg('jobs-cron') ?>
	<?php if (!is_array($cron['report'])): ?>
	<p class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('cron_unreadable')) ?> <code class="gp-mono">scripts/cron-check.sh</code></p>
	<?php else: ?>
	<p class="gp-help"><?= gp_e(gp_t('cron_source_' . $cron['mode'])) ?><?= (in_array($cron['mode'], array('file', 'cache'), true) && $cron['age'] !== null) ? ' (' . gp_e(gp_age(time() - (int)$cron['age'])) . ' ' . gp_e(gp_t('ago')) . ')' : '' ?></p>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle">
		<thead class="table-light"><tr><th><?= gp_e(gp_t('job_c_job')) ?></th><th><?= gp_e(gp_t('job_c_state')) ?></th><th><?= gp_e(gp_t('cron_c_schedule')) ?></th><th><?= gp_e(gp_t('cron_c_message')) ?></th></tr></thead>
		<tbody><?php foreach ($cron['report']['jobs'] as $cj): ?>
		<tr><td><?= gp_job_name_html($cj['job']) ?></td>
			<td><span class="gp-badge <?= ($cj['severity'] ?? 'ok') === 'ok' ? 'gp-badge-on' : (($cj['severity'] ?? '') === 'critical' ? 'gp-badge-bad' : (($cj['severity'] ?? '') === 'warning' ? 'gp-badge-warn' : 'gp-badge-off')) ?> badge"><?= gp_e(gp_t('cron_s_' . $cj['state'])) ?></span></td>
			<td class="gp-mono gp-ltr"><?= gp_e((string)($cj['schedule'] ?? '')) ?></td><td class="gp-help"><?= gp_e((string)($cj['message'] ?? '')) ?></td></tr>
		<?php endforeach; ?></tbody></table></div>
	<?php $gph = $cron['report']['php'] ?? null; if (is_array($gph)): ?>
	<p class="gp-help"><?= gp_e(gp_t('cron_php_title')) ?>: <code class="gp-mono"><?= gp_e((string)$gph['binary']) ?></code>
		<?= !empty($gph['ok']) ? gp_e(gp_t('cron_php_ok')) . ' (PHP ' . gp_e((string)$gph['version']) . ')' : '<strong>' . gp_e(gp_t('cron_php_bad')) . '</strong>: ' . gp_e((string)$gph['message']) ?></p>
	<?php endif; ?>
	<?php $gpy = $cron['report']['gv_python']; ?>
	<p class="gp-help">GV_PYTHON: <?= !empty($gpy['set']) ? '<code class="gp-mono">' . gp_e($gpy['value']) . '</code> ' . gp_e(gp_t(!empty($gpy['ok']) ? 'cron_py_ok' : 'cron_py_bad')) : gp_e(gp_t('cron_py_unset')) ?></p>
	<?php endif; ?>
	<?php if ($cron_lines): ?>
	<p class="gp-help"><?= gp_e(gp_t('cron_add_lines')) ?> <code class="gp-mono">crontab -e</code></p>
	<pre class="gp-mono gp-ltr gp-pre"><?= gp_e(implode("\n", $cron_lines)) ?></pre>
	<?php endif; ?>
	</div>
</div>

<?php /* ------------------------------------------------------------ the web server's PHP (OPcache) */ ?>
<?php if (isset($php_env) && is_array($php_env)): $php_warn = gp_php_env_warnings($php_env);
	$yn = function ($v) { return gp_e(gp_t($v ? 'yes' : 'no')); }; ?>
<div class="gp-card card" id="web-php">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('wphp_title')) ?></div></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('wphp_help')) ?><?= gp_tip('web_php') ?></p>
	<div class="gp-stat-row"><span class="gp-stat-key">PHP</span><span class="gp-stat-val gp-mono"><?= gp_e($php_env['version']) ?> (<?= gp_e($php_env['sapi']) ?>)</span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">opcache.enable</span><span class="gp-stat-val gp-mono"><?= gp_e($php_env['opcache_enable'] === null ? gp_t('wphp_not_loaded') : $php_env['opcache_enable']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">opcache.validate_timestamps</span><span class="gp-stat-val gp-mono"><?= gp_e($php_env['validate_timestamps'] === null ? gp_t('wphp_not_loaded') : $php_env['validate_timestamps']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">opcache.revalidate_freq</span><span class="gp-stat-val gp-mono"><?= gp_e($php_env['revalidate_freq'] === null ? gp_t('wphp_not_loaded') : $php_env['revalidate_freq']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">GD</span><span class="gp-stat-val"><?= $yn($php_env['gd']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">ZipArchive</span><span class="gp-stat-val"><?= $yn($php_env['zip']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">zlib</span><span class="gp-stat-val"><?= $yn($php_env['zlib']) ?></span></div>
	<?php if ($php_warn): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('al_opcache_no_validate')) ?></div><?php endif; ?>
	</div>
</div>
<?php endif; ?>

<?php /* ------------------------------------------------------------ file permissions */ ?>
<?php if (isset($perms) && is_array($perms)): $perm_bad = gp_perm_has_issues($perms); ?>
<div class="gp-card card" id="perms">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('perm_title')) ?>
		<form method="post" action="index.php?r=jobs#perms" style="display:inline">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="perm_refresh" value="1"><?= gp_e(gp_t('perm_rescan')) ?></button>
		</form></div></div>
	<div class="card-body">
	<?= gp_msg('jobs-perms') ?>
	<p class="gp-help"><?= gp_e(gp_t('perm_help')) ?><?= gp_tip('perm_check') ?></p>
	<p class="gp-help"><?= gp_e(gp_t('perm_scanned')) ?>: <span class="gp-mono"><?= gp_num((int)$perms['scanned']) ?></span>
		(<?= (int)($perms['time'] ?? 0) > 0 ? gp_e(gp_age((int)$perms['time'])) . ' ' . gp_e(gp_t('ago')) . '; ' . gp_e(gp_t('perm_cached')) : gp_e(gp_t('perm_not_scanned')) ?>)</p>
	<?php $perm_inc = !empty($perms['unreadable']) || !empty($perms['truncated']);
	if ($perm_inc): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('perm_incomplete')) ?>
		<?php if (!empty($perms['unreadable'])): ?><?= gp_e(gp_t('perm_unreadable')) ?>: <span class="gp-mono"><?= gp_e(implode(', ', $perms['unreadable'])) ?><?= !empty($perms['unreadable_more']) ? ', ...' : '' ?></span><?php endif; ?>
		<?php if (!empty($perms['truncated'])): ?><?= gp_e(gp_t('perm_truncated')) ?><?php endif; ?></div>
	<?php endif; ?>
	<?php if (!$perm_bad): ?>
	<?php if (!$perm_inc): ?><p><span class="gp-badge gp-badge-on badge"><?= gp_e(gp_t('perm_ok')) ?></span></p><?php endif; ?>
	<?php else: ?>
	<?php if ($perms['secret_readable']): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('perm_secret')) ?>: <span class="gp-mono"><?= gp_e(implode(', ', $perms['secret_readable'])) ?></span></div><?php endif; ?>
	<?php if ($perms['cron_not_exec']): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('perm_cron')) ?>: <span class="gp-mono"><?= gp_e(implode(', ', $perms['cron_not_exec'])) ?></span></div><?php endif; ?>
	<?php if ($perms['writable_dirs'] + $perms['writable_files'] > 0): ?><div class="gp-note alert alert-secondary"><?= gp_e(gp_t('perm_writable')) ?>: <span class="gp-mono"><?= gp_num((int)$perms['writable_dirs']) ?> <?= gp_e(gp_t('perm_dirs')) ?>, <?= gp_num((int)$perms['writable_files']) ?> <?= gp_e(gp_t('perm_files')) ?></span>
		<pre class="gp-mono gp-ltr gp-pre"><?= gp_e(implode("\n", $perms['writable_sample'])) ?></pre></div><?php endif; ?>
	<p class="gp-help"><?= gp_e(gp_t('perm_fix')) ?></p>
	<pre class="gp-mono gp-ltr gp-pre"><?= gp_e(implode("\n", gp_perm_fix_commands($perms))) ?></pre>
	<?php endif; ?>
	</div>
</div>
<?php endif; ?>

<div class="gp-card card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('job_queue')) ?></div></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('job_queue_len')) ?>: <span class="gp-mono"><?= gp_num((int)$queue['length']) ?></span><?= $queue['oldest_age'] !== null ? ' · ' . gp_e(gp_t('job_oldest')) . ': ' . gp_e(gp_age(time() - (int)$queue['oldest_age'])) : '' ?></p>
	</div>
</div>

<section class="gp-card card" id="job-start" aria-labelledby="job-start-h">
	<div class="card-header"><h2 class="gp-card-title card-title" id="job-start-h"><?= gp_e(gp_t('job_start_title')) ?></h2></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('job_start_help')) ?></p>
	<form method="post" action="index.php?r=jobs">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<div class="gp-row-head">
			<?php foreach (array('verify', 'nightly', 'snapshot', 'geo_compile') as $type): ?>
			<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit"
				name="job" value="<?= gp_e($type) ?>" data-job-start><?= gp_job_name_html($type) ?></button>
			<?php endforeach; ?>
		</div>
	</form>
	<?= gp_msg('jobs-start') ?>
	</div>
</section>

<section class="gp-card card" id="job-recent" aria-labelledby="job-recent-h">
	<div class="card-header"><h2 class="gp-card-title card-title" id="job-recent-h">
		<?= gp_e(gp_t('job_recent')) ?>
		<span class="gp-card-sub"><?= gp_num(count($jobs)) ?></span>
	</h2></div>
	<div class="card-body">
	<?php if (!$jobs): ?>
		<p class="gp-help"><?= gp_e(gp_t('no_results')) ?></p>
	<?php else: ?>
	<div class="gp-rows">
		<?php foreach ($jobs as $job):
			$status = (string)($job['status'] ?? 'queued');
			$badge = 'gp-badge-off';
			if ($status === 'done') { $badge = 'gp-badge-on'; }
			elseif ($status === 'failed') { $badge = 'gp-badge-bad'; }
			elseif ($status === 'running') { $badge = 'gp-badge-warn'; }
			$label = 'job_' . ($status === 'done' ? 'done' : $status); ?>
		<div class="gp-row">
			<div class="gp-row-head">
				<span class="gp-badge <?= $badge ?> badge"><?= gp_e(gp_t($label)) ?></span>
				<span><?= gp_job_name_html((string)($job['type'] ?? '')) ?></span>
				<span class="gp-mono gp-ltr"><?= gp_e($job['id'] ?? '') ?></span>
				<span class="gp-mono" style="margin-inline-start:auto">
					<?= gp_e(gp_num_raw(date('m-d H:i:s', (int)($job['requested_at'] ?? 0)))) ?></span>
			</div>
			<div class="gp-row-meta">
				<span><?= gp_e(gp_t('job_requested')) ?>: <?= gp_e($job['requested_by'] ?? '') ?></span>
				<?php if (isset($job['duration'])): ?>
				<span><?= gp_e(gp_t('job_duration')) ?>: <?= gp_num((float)$job['duration'], 1) ?>s</span>
				<?php endif; ?>
			</div>
			<?php if (!empty($job['output'])): ?>
			<div class="gp-detail">
				<pre class="gp-mono gp-ltr" style="white-space:pre-wrap;margin:0"><?= gp_e($job['output']) ?></pre>
			</div>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
	</div>
</section>
