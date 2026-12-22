<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Audit trail: append-only, read-only. Every config change, override, job and
// login attempt lands here.
?>
<div class="g-stack">
<div class="g-title"><h1><?= gp_e(gp_t('aud_title')) ?></h1><span class="g-mut"><?= gp_e(gp_t('aud_sub')) ?> <?= gp_e(gp_t('aud_readonly')) ?></span></div>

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
<section class="g-card g-sec"><details class="g-fold g-audit-f"<?= $filter || $rq || $range['bad'] ? ' open' : '' ?>><summary><?= gp_e(gp_t('rules_more_filters')) ?></summary>
<?= gp_filter_form_html('audit', array(
	'event' => array('aud_event', 'is', gp_audit_events(), 'flt_event'),
	'actor' => array('aud_actor', 'is', $actors ?? array(), 'flt_actor'),
	'q' => array('search', 'has', array(), 'flt_q')), $filter, array(), array(),
	array('keep' => $rq, 'quick_extra' => $rfield, 'extra_chips' => $rchips, 'clear' => 'index.php?r=audit')) ?>
</details></section>
<?php if ($range['bad']): ?>
<?= gp_alert('warn', sprintf(gp_t('aud_bad_day'), implode(', ', array_map(function ($k) { return gp_t($k === 'from' ? 'flt_from' : 'flt_to'); }, $range['bad'])))) ?>
<?php endif; ?>
<?php if ($range['before'] !== null): ?>
<p class="gp-help" data-aud="older-page"><?= gp_e(gp_t('aud_older_page')) ?> <a class="gp-link" href="<?= gp_e($aq()) ?>"><?= gp_e(gp_t('aud_newest')) ?></a></p>
<?php endif; ?>

<div class="g-card g-sec g-audit">
	<?php if (!$entries): ?>
		<p class="gp-help" data-aud="empty"><?= gp_e(gp_t($range['before'] !== null ? 'aud_no_older' : ($filter || $rq ? 'flt_no_match' : 'no_results'))) ?></p>
	<?php else: ?>
	<div class="gp-rows">
		<?php foreach ($entries as $entry):
			$event = (string)($entry['event'] ?? '');
			$badge = 'gp-badge-off';
			if ($event === 'login_failed' || $event === 'login_locked' || $event === 'acl_denied') { $badge = 'gp-badge-bad'; }
			elseif ($event === 'login_ok') { $badge = 'gp-badge-on'; }
			elseif ($event === 'config' || $event === 'config_reset') { $badge = 'gp-badge-info'; }
			elseif ($event === 'killswitch') { $badge = 'gp-badge-warn'; }
			// What happened in words; a code this version does not know stays as it is.
			$word = in_array($event, gp_audit_events(), true) ? gp_t('aev_' . $event) : $event;
			// A plain before and after for single values; everything exact is behind the row.
			$plain = function ($v) { return is_bool($v) ? gp_t($v ? 'on' : 'off') : (is_scalar($v) && (string)$v !== '' ? (string)$v : null); };
			$was = array_key_exists('old', $entry) ? $plain($entry['old']) : null;
			$now_is = array_key_exists('new', $entry) ? $plain($entry['new']) : null;
			$json = function ($v) { return gp_log_value((string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 120); }; ?>
		<div class="gp-row">
			<details class="g-aud">
				<summary>
					<span class="gp-badge <?= $badge ?> badge"><?= gp_e($word) ?></span>
					<span class="g-aud-what gp-ltr">
						<?php // for a sign-in the key is the role, which says nothing next to the name
						if (isset($entry['key']) && $event !== 'login_ok' && $event !== 'logout' && (string)$entry['key'] !== (string)($entry['actor'] ?? '')): ?><bdi class="gp-mono"><?= gp_e($entry['key']) ?></bdi><?php endif; ?>
						<?php if ($now_is !== null && mb_strlen($now_is, 'UTF-8') <= 60): ?><span class="g-mut"><?php if ($was !== null && mb_strlen($was, 'UTF-8') <= 60): ?><bdi><?= gp_e($was) ?></bdi> <?php endif; ?>&rarr; <bdi><?= gp_e($now_is) ?></bdi></span><?php endif; ?>
					</span>
					<span class="g-aud-who"><bdi><?= gp_e($entry['actor'] ?? '') ?></bdi></span>
					<span class="g-aud-when g-mut"><?= gp_e(gp_num_raw(date('Y-m-d H:i:s', (int)($entry['ts'] ?? 0)))) ?> <span class="gp-th-tz"><?= gp_e(gp_tz_label()) ?></span></span>
				</summary>
				<dl class="g-kvl">
					<dt><?= gp_e(gp_t('aud_raw_event')) ?></dt><dd class="gp-mono gp-ltr" data-aud="event"><?= gp_e($event) ?></dd>
					<dt>IP</dt><dd class="gp-mono gp-ltr"><?= gp_e($entry['ip'] ?? '') ?></dd>
					<?php if (isset($entry['key'])): ?><dt><?= gp_e(gp_t('aud_raw_key')) ?></dt><dd class="gp-mono gp-ltr"><?= gp_e($entry['key']) ?></dd><?php endif; ?>
					<?php if (array_key_exists('old', $entry)): ?><dt><?= gp_e(gp_t('aud_old')) ?></dt><dd><code class="gp-mono gp-ltr" data-aud="old"><?= $json($entry['old']) ?></code></dd><?php endif; ?>
					<?php if (array_key_exists('new', $entry)): ?><dt><?= gp_e(gp_t('aud_new')) ?></dt><dd><code class="gp-mono gp-ltr" data-aud="new"><?= $json($entry['new']) ?></code></dd><?php endif; ?>
				</dl>
			</details>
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
</div>
