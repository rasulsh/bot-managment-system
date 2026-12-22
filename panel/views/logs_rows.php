<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The rows of the Request log: the day view's page (panel/views/logs.php) and the index search's pages (gp_lxs_rows_html). One markup for both.
//
// In: $rows (log rows with _out), $ro: mode 'day' (rows of one day file: _s is the byte offset, the Details link carries the day) or 'ix'
// (index rows: _id is the row's id, the Details panel is built from the index and the original line loads on demand), wrap (true: the list
// with its header row; false: the row groups alone, added below an earlier page by Load more), start (rows above this page), f (the day
// view's filter, for its Details link), back (the address of this list: filter, range and position; an action in a row's Details returns
// there), card (wrap only: array(head, foot) HTML; the list is drawn in the Metis table card .gp-log-card,
// its header and footer holding head and foot, as the day view shows its Older / Newer links; without it the list alone, which the index
// search puts in a card of its own, views/logs_search.php).
//
// TB-4 / TB-5 / PF-2 (2026.11.54): the rows are a table for assistive technology (role=table, a visible header row, cells), each row has ONE
// Details control, and the Details panel is fetched when it is opened (D5): Look up a visitor and Quick block moved into it. The link
// works without JavaScript (the panel on a page of its own); the script turns it into a button that loads the panel in place.
//
// Everything rendered below was written by the clients this system is fighting. Every single value goes through gp_e().
$ro_ix = ($ro['mode'] ?? 'day') === 'ix';
$ro_start = max(0, (int)($ro['start'] ?? 0));
$ro_f = isset($ro['f']) && is_array($ro['f']) ? $ro['f'] : array();
$dash = '—';
$ro_back = isset($ro['back']) && (string)$ro['back'] !== '' ? '&back=' . rawurlencode((string)$ro['back']) : '';
$detail_q = function ($row, $frag = '') use ($ro_ix, $ro_f, $ro_back) {
	if ($ro_ix) { return 'index.php?r=logs&ix=' . (string)(int)$row['_id'] . $frag . $ro_back; }
	return gp_logs_qs(array('date' => (string)($ro_f['date'] ?? '')), array('row' => (int)($row['_s'] ?? 0), 'rid' => (string)($row['rid'] ?? ''))) . $frag . $ro_back;
};
?>
<?php $ro_card = !empty($ro['wrap']) && isset($ro['card']) && is_array($ro['card']); ?>
<?php if ($ro_card): ?>
<section class="card gp-log-card" aria-label="<?= gp_e(gp_t('logs_title')) ?>">
<div class="card-header gp-log-card-head"><?= (string)($ro['card']['head'] ?? '') ?></div>
<div class="card-body p-0 table-responsive gp-log-scroll">
<?php endif; ?>
<?php if (!empty($ro['wrap'])): ?>
<span id="gp-logs-l10n" hidden data-loading="<?= gp_e(gp_t('logs_detail_loading')) ?>" data-error="<?= gp_e(gp_t('logs_detail_error')) ?>"></span>
<div class="gp-log-list<?= $ro_ix ? ' gp-log-list-ix' : '' ?> gp-latin" role="table" aria-label="<?= gp_e(gp_t('logs_title')) ?>" aria-rowcount="<?= count($rows) + 1 ?>" data-logs="table">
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
<?php endif; ?>
	<?php foreach ($rows as $i => $row):
		$act = (string)($row['act'] ?? '');
		$badge = 'gp-badge-off';
		if ($act === 'allow' || $act === 'allow_bot' || $act === 'allow_preview' || $act === 'allow_override') { $badge = 'gp-badge-on'; }
		elseif ($act === '403' || $act === 'nonce_bad' || $act === 'nonce_replay' || $act === 'pow_bad') { $badge = 'gp-badge-bad'; }
		elseif ($act === '429' || $act === 'challenge' || $act === 'mint_limited') { $badge = 'gp-badge-warn'; }
		$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null;
		$detail_id = $ro_ix ? 'gp-dx-' . (string)(int)($row['_id'] ?? 0) : 'gp-d-' . (int)$i;
		$ts = (int)($row['ts'] ?? 0);
		$sc = (int)($row['sc'] ?? 0);
		$esc = (int)($row['esc'] ?? 0);
		$score_cls = $esc >= 60 ? 'gp-badge-bad' : ($esc >= 30 ? 'gp-badge-warn' : 'gp-badge-off');
		$reasons = array_values(array_filter((array)($row['rs'] ?? array()), 'is_string'));
		$can_detail = $ro_ix ? (int)($row['_id'] ?? 0) > 0
			: isset($row['_s'], $row['rid']) && is_scalar($row['rid']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$row['rid']);
	?>
	<div class="gp-log" role="rowgroup">
		<div class="gp-log-line" role="row" aria-rowindex="<?= $ro_start + (int)$i + 2 ?>">
			<span class="gp-log-cell" role="cell"><time class="gp-log-time gp-ltr" datetime="<?= gp_e(gmdate('c', $ts)) ?>"
				title="<?= gp_e(date('Y-m-d H:i:s', $ts)) ?>"><?php if ($ro_ix): ?><span class="gp-log-date"><?= gp_e(date('Y-m-d', $ts)) ?></span> <?php endif; ?><?= gp_e(date('H:i:s', $ts)) ?></time></span>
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
			<div class="gp-log-rq gp-ltr" role="cell"><?= gp_route_query_html((string)($row['p'] ?? ''), (string)($row['q'] ?? '')) ?></div>
			<div class="gp-log-ip gp-ltr" role="cell"><?= gp_e($row['ip'] ?? '') ?>
				<?php if ((string)($row['cc'] ?? '') !== ''): ?><span class="gp-badge gp-badge-off badge" data-cc><?= gp_flag_html((string)$row['cc']) ?></span><?php endif; ?></div>
			<div class="gp-log-score gp-ltr" role="cell"
				title="<?= gp_e(gp_t('logs_sc')) ?> / <?= gp_e(gp_t('logs_esc')) ?>">
				<?php if ($sc !== $esc): ?><span class="gp-log-base"><?= gp_e(gp_latin($sc)) ?> →</span><?php endif; ?>
				<span class="gp-badge <?= $score_cls ?> badge"><?= gp_e(gp_latin($esc)) ?></span>
			</div>
			<div class="gp-log-status gp-ltr" role="cell">
				<?php if ($out !== null && isset($out['st'])): ?>
					<span class="gp-badge <?= gp_log_status_badge($out['st']) ?> badge"><?= gp_e(gp_latin((int)$out['st'])) ?></span>
				<?php else: ?><span class="gp-log-none"><?= $dash ?></span><?php endif; ?>
			</div>
			<div class="gp-log-actions" role="cell">
				<?php if ($can_detail): ?>
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= gp_e($detail_q($row)) ?>" data-log-detail="<?= gp_e($detail_id) ?>"
					data-src="<?= gp_e($detail_q($row, '&frag=1')) ?>"><?= gp_e(gp_t('logs_detail')) ?><span class="sr-only"> <?= gp_e(date($ro_ix ? 'Y-m-d H:i:s' : 'H:i:s', $ts) . ' ' . (string)($row['m'] ?? '') . ' ' . gp_cut(gp_url_show((string)($row['p'] ?? '')), 60)) ?></span></a>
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
		<?php $row_msg = gp_msg('log-' . (string)(int)($row[$ro_ix ? '_id' : '_s'] ?? 0)); if ($row_msg !== ''): // an action in this row's Details came back ?>
		<div class="gp-log-sub" role="row"><div role="cell" aria-colspan="8"><?= $row_msg ?></div></div>
		<?php endif; ?>
		<?php if ($can_detail): ?>
		<div class="gp-log-sub gp-log-sub-detail" role="row"><div role="cell" aria-colspan="8">
			<div class="gp-log-detail" id="<?= gp_e($detail_id) ?>" role="region" aria-label="<?= gp_e(gp_t('logs_detail')) ?>" hidden data-logs="detail"></div>
		</div></div>
		<?php endif; ?>
	</div>
	<?php endforeach; ?>
<?php if (!empty($ro['wrap'])): ?>
</div>
<?php endif; ?>
<?php if ($ro_card): ?>
</div>
<div class="card-footer gp-log-card-foot"><?= (string)($ro['card']['foot'] ?? '') ?></div>
</section>
<?php endif; ?>
