<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// One Request log row on a page of its own: where the Details link leads without JavaScript (2026.11.54, ui-roadmap D5). With the script
// the same panel opens in place on the Request log. $row is null when the offset or the request id does not match a row of that day.
// An index row (2026.12.18, $ix set: ?r=logs&ix=<id>[&raw=1]) goes back to the search; a day view row to its day.
$ix_row = isset($ix) && (string)$ix !== '';
$back = ($list_url ?? '') !== '' ? $list_url : ($ix_row ? gp_logs_qs(array()) : gp_logs_qs(array('date' => (string)$day)));
echo gp_page_header(gp_t('logs_row_title'), array(
	'crumbs' => array(array(gp_t('logs_title'), $back), array(gp_t('logs_row_title'), '')),
	'meta_html' => (string)$day !== '' ? '<bdi class="gp-mono">guard-' . gp_e($day) . '.jsonl</bdi>' : '',
));
?>
<?php if ($row === null): ?>
<div class="gp-card card card-body"><p class="gp-help" role="alert" data-logs="detail-missing"><?= gp_e(gp_t($ix_row && !empty($raw) ? 'lx_raw_missing' : 'logs_detail_missing')) ?></p>
	<p><a class="gp-link" href="<?= gp_e($back) ?>"><?= gp_e(gp_t('logs_title')) ?></a></p></div>
<?php else:
	$f = $ix_row ? array() : array('date' => (string)$day); ?>
<div class="gp-card gp-log-detail gp-log-detail-page card card-body" data-logs="detail-page">
	<?php require __DIR__ . ($ix_row ? '/logs_ixdetail.php' : '/logs_detail.php'); ?>
</div>
<?php endif; ?>
