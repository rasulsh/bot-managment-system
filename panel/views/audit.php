<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Audit trail: append-only, read-only. Every config change, override, job and
// login attempt lands here.
?>
<?= gp_page_header(gp_t('aud_title'), array('sub' => gp_t('aud_sub'), 'meta_html' => gp_e(gp_t('aud_readonly')))) ?>

<?php
// FL-8 (2026.11.56): a date range (from / to, days in the panel's time zone) and an Older pager (before = a byte offset of the
// append-only trail). The range keeps the other filters and the other filters keep the range; a new filter starts at the newest page.
$range = $range ?? array('from' => '', 'to' => '', 'before' => null, 'bad' => array());
$rq = array_filter(array('from' => $range['from'], 'to' => $range['to']), 'strlen');
$aq = function (array $extra = array(), array $drop = array()) use ($filter, $rq) {
	$q = array_diff_key(array_merge(gp_filter_qs($filter), $rq), array_flip($drop));
	return 'index.php?' . http_build_query(array_merge(array('r' => 'audit'), $q, $extra));
};
$rchips = array();
foreach (array('from' => 'flt_from', 'to' => 'flt_to') as $rk => $rw) {
	if ($range[$rk] === '') { continue; }
	$rchips[] = array('key' => $rk, 'label' => gp_t('aud_range'), 'not' => false, 'kind' => 'range', 'text' => $range[$rk], 'href' => $aq(array(), array($rk)),
		'op' => '', 'name' => '', 'opword' => gp_t($rw));
}
$rfield = '<div class="gp-field" data-fbar-key="range"><span class="gp-label form-label"><label for="f-audit-from">' . gp_e(gp_t('aud_range')) . '</label>' . gp_tip('aud_range') . '</span>'
	. '<div class="gp-fgroup gp-range-group">'
	. '<input class="gp-input gp-ltr form-control" type="date" id="f-audit-from" name="from" value="' . gp_e($range['from']) . '" aria-label="' . gp_e(gp_t('aud_range') . ' ' . gp_t('flt_from')) . '" data-aud="from">'
	. '<input class="gp-input gp-ltr form-control" type="date" id="f-audit-to" name="to" value="' . gp_e($range['to']) . '" aria-label="' . gp_e(gp_t('aud_range') . ' ' . gp_t('flt_to')) . '" data-aud="to">'
	. '</div></div>';
?>
<?= gp_filter_form_html('audit', array(
	'event' => array('aud_event', 'is', gp_audit_events(), 'flt_event'),
	'actor' => array('aud_actor', 'is', $actors ?? array(), 'flt_actor'),
	'q' => array('search', 'has', array(), 'flt_q')), $filter, array(), array(),
	array('keep' => $rq, 'quick_extra' => $rfield, 'extra_chips' => $rchips, 'clear' => 'index.php?r=audit')) ?>
<?php if ($range['bad']): ?>
<?= gp_alert('warn', sprintf(gp_t('aud_bad_day'), implode(', ', array_map(function ($k) { return gp_t($k === 'from' ? 'flt_from' : 'flt_to'); }, $range['bad'])))) ?>
<?php endif; ?>
<?php if ($range['before'] !== null): ?>
<p class="gp-help" data-aud="older-page"><?= gp_e(gp_t('aud_older_page')) ?> <a class="gp-link" href="<?= gp_e($aq()) ?>"><?= gp_e(gp_t('aud_newest')) ?></a></p>
<?php endif; ?>

<div class="gp-card card card-body">
	<?php if (!$entries): ?>
		<p class="gp-help" data-aud="empty"><?= gp_e(gp_t($range['before'] !== null ? 'aud_no_older' : ($filter || $rq ? 'flt_no_match' : 'no_results'))) ?></p>
	<?php else: ?>
	<div class="gp-rows">
		<?php foreach ($entries as $entry):
			$event = (string)($entry['event'] ?? '');
			$badge = 'gp-badge-off';
			if ($event === 'login_failed' || $event === 'login_locked') { $badge = 'gp-badge-bad'; }
			elseif ($event === 'login_ok') { $badge = 'gp-badge-on'; }
			elseif ($event === 'config' || $event === 'config_reset') { $badge = 'gp-badge-info'; }
			elseif ($event === 'killswitch') { $badge = 'gp-badge-warn'; } ?>
		<div class="gp-row">
			<div class="gp-row-head">
				<span class="gp-badge <?= $badge ?> badge"><?= gp_e($event) ?></span>
				<span class="gp-mono"><?= gp_e($entry['actor'] ?? '') ?></span>
				<span class="gp-mono gp-ltr"><?= gp_e($entry['ip'] ?? '') ?></span>
				<span class="gp-mono" style="margin-inline-start:auto">
					<?= gp_e(gp_num_raw(date('Y-m-d H:i:s', (int)($entry['ts'] ?? 0)))) ?> <span class="gp-th-tz"><?= gp_e(gp_tz_label()) ?></span></span>
			</div>
			<?php if (isset($entry['key'])): ?>
			<div class="gp-row-meta">
				<span class="gp-mono"><?= gp_e($entry['key']) ?></span>
				<?php if (array_key_exists('old', $entry)): ?>
				<span><?= gp_e(gp_t('aud_old')) ?>:
					<code class="gp-mono gp-ltr" data-aud="old"><?= gp_log_value((string)json_encode($entry['old'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 120) ?></code></span>
				<?php endif; ?>
				<?php if (array_key_exists('new', $entry)): ?>
				<span><?= gp_e(gp_t('aud_new')) ?>:
					<code class="gp-mono gp-ltr" data-aud="new"><?= gp_log_value((string)json_encode($entry['new'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 120) ?></code></span>
				<?php endif; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
</div>
<?php if ($range['before'] !== null || !empty($older)): ?>
<nav class="gp-logs-nav" aria-label="<?= gp_e(gp_t('aud_pager')) ?>" data-aud="pager">
	<?php if ($range['before'] !== null): ?><a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-aud="newest" href="<?= gp_e($aq()) ?>"><?= gp_e(gp_t('aud_newest')) ?></a>
	<?php else: ?><span class="gp-btn gp-btn-ghost gp-btn-sm gp-btn-off btn btn-outline-secondary btn-sm" aria-disabled="true"><?= gp_e(gp_t('aud_newest')) ?></span><?php endif; ?>
	<?php if (!empty($older)): ?><a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-aud="older" rel="next" href="<?= gp_e($aq(array('before' => (int)$older))) ?>"><?= gp_e(gp_t('logs_older')) ?></a>
	<?php else: ?><span class="gp-btn gp-btn-ghost gp-btn-sm gp-btn-off btn btn-outline-secondary btn-sm" aria-disabled="true"><?= gp_e(gp_t('logs_older')) ?></span><?php endif; ?>
</nav>
<?php if (!empty($capped)): ?><p class="gp-help" data-aud="capped"><?= gp_e(gp_t('aud_capped')) ?></p><?php endif; ?>
<?php endif; ?>
