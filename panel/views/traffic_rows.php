<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The rows of Traffic (2026.12.22): one table on a wide screen, two-line rows on a phone. Used by the Traffic page and by the search's
// JSON answer (gp_lxs_rows_html).
//
// In: $rows (log rows with _out), $ro: mode 'day' (rows of one day file: _s is the byte offset) or 'ix' (index rows: _id), f (the day
// view's filter, for its links), back (the address of this list), wrap (true: with the table's head; false: the rows alone, part 'table'
// for the table's body or 'cards' for the phone list).
//
// Everything a row carries was written by the client being judged: every value goes through gp_e().
$ro_ix = ($ro['mode'] ?? 'day') === 'ix';
$ro_f = isset($ro['f']) && is_array($ro['f']) ? $ro['f'] : array();
$ro_back = isset($ro['back']) && (string)$ro['back'] !== '' ? '&back=' . rawurlencode((string)$ro['back']) : '';
$today = date('Ymd');
$items = array();
foreach ($rows as $row) {
	$id = $ro_ix ? (int)($row['_id'] ?? 0) : (isset($row['_s']) ? (int)$row['_s'] : -1);
	$rid = isset($row['rid']) && is_scalar($row['rid']) ? (string)$row['rid'] : '';
	$can = $ro_ix ? $id > 0 : ($id >= 0 && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $rid));
	$url = !$can ? '' : ($ro_ix ? 'index.php?r=logs&ix=' . $id : gp_logs_qs(array('date' => (string)($ro_f['date'] ?? '')), array('row' => $id, 'rid' => $rid)));
	$ts = (int)($row['ts'] ?? 0);
	$p = (string)($row['p'] ?? '');
	$q = (string)($row['q'] ?? '');
	$full = $p . ($q !== '' ? '?' . $q : '');
	// A friendly shop URL is rewritten to _route_=<the path>: that parameter only repeats the path, so the list leaves it out (2026.12.01).
	$shown_q = $p === '/' || $p === '/index.php' ? $q : gp_route_query($p, $q)[0];
	$shown = gp_url_show($p) . ($shown_q !== '' ? '?' . gp_url_show($shown_q) : '');
	$items[] = array(
		'key' => $ro_ix ? 'i' . $id : 'd' . $id, 'url' => $url, 'src' => $url === '' ? '' : $url . '&frag=1' . $ro_back, 'href' => $url === '' ? '' : $url . $ro_back,
		'time' => date('H:i:s', $ts), 'day' => date('Ymd', $ts) === $today ? '' : date('m-d', $ts), 'iso' => gmdate('c', $ts), 'full_time' => date('Y-m-d H:i:s', $ts),
		'res' => gp_result($row['act'] ?? ''), 'why' => $why = gp_why($row), 'why_url' => isset($why[2]) ? gp_reason_page($why[2], function_exists('gp_current_role') ? gp_current_role() : '') : '', 'ip' => (string)($row['ip'] ?? ''), 'net' => isset($row['asn']) || !empty($row['cc']) ? gp_net_name($row['asn'] ?? 0) : '',
		'cc' => (string)($row['cc'] ?? ''), 'ua' => gp_ua_short($row['ua'] ?? ''), 'ua_full' => (string)($row['ua'] ?? ''), 'page' => $shown, 'full' => $full, 'm' => (string)($row['m'] ?? ''),
		'msg' => gp_msg('log-' . $id),
	);
}
?>
<?php if (!empty($ro['wrap'])): ?>
<div class="g-tw g-wide-only">
<table class="g-t" data-logs="table">
	<thead><tr>
		<th scope="col"><?= gp_th_time('logs_time') ?></th><th scope="col"><?= gp_e(gp_t('tr_result')) ?></th><th scope="col"><?= gp_e(gp_t('tr_visitor')) ?></th>
		<th scope="col" class="g-hm"><?= gp_e(gp_t('tr_network')) ?></th><th scope="col" class="g-hn"><?= gp_e(gp_t('tr_browser')) ?></th><th scope="col" class="g-cp"><?= gp_e(gp_t('tr_page')) ?></th><th scope="col" class="g-cw"><?= gp_e(gp_t('tr_why')) ?></th>
	</tr></thead>
<?php endif; ?>
<?php if (empty($ro['part']) || $ro['part'] === 'table'): ?>
	<tbody data-logs="rows">
	<?php foreach ($items as $it): ?>
		<tr<?= $it['src'] !== '' ? ' data-row data-src="' . gp_e($it['src']) . '"' : '' ?> data-key="<?= gp_e($it['key']) ?>">
			<td class="g-mut"><time class="g-ltr" datetime="<?= gp_e($it['iso']) ?>" title="<?= gp_e($it['full_time']) ?>"><?= $it['day'] !== '' ? gp_e($it['day']) . ' ' : '' ?><?= gp_e($it['time']) ?></time></td>
			<td><span class="g-bd <?= gp_e($it['res'][2]) ?>"><?= gp_e($it['res'][1]) ?></span></td>
			<td><?php if ($it['href'] !== ''): ?><a class="g-rb g-ltr" href="<?= gp_e($it['href']) ?>" data-open><?= gp_e($it['ip']) ?><span class="sr-only">, <?= gp_e($it['time'] . ' ' . $it['m'] . ' ' . gp_cut($it['page'], 60)) ?></span></a><?php else: ?><b class="g-ltr"><?= gp_e($it['ip']) ?></b><?php endif; ?></td>
			<td class="g-mut g-hm" title="<?= gp_e($it['net']) ?>"><?= $it['cc'] !== '' ? gp_flag_html($it['cc']) . ' ' : '' ?><?= gp_e($it['net'] !== '' ? $it['net'] : '—') ?></td>
			<td class="g-hn" title="<?= gp_e($it['ua_full']) ?>"><?= gp_e($it['ua']) ?></td>
			<td class="g-el" title="<?= gp_e($it['m'] . ' ' . $it['full']) ?>"><span class="g-ltr"><?= gp_e($it['page']) ?></span></td>
			<td class="g-el <?= $it['why'][1] ? 'g-why-test' : 'g-mut' ?>" title="<?= gp_e($it['why'][0]) ?>"><?php if ($it['why_url'] !== ''): ?><a class="g-lnk" href="<?= gp_e($it['why_url']) ?>" data-why-link><?= gp_e($it['why'][0]) ?></a><?php else: ?><?= gp_e($it['why'][0]) ?><?php endif; ?></td>
		</tr>
		<?php if ($it['msg'] !== ''): // an action on this request came back: its message under its row ?>
		<tr class="g-msgrow"><td colspan="7"><?= $it['msg'] ?></td></tr>
		<?php endif; ?>
	<?php endforeach; ?>
	</tbody>
<?php endif; ?>
<?php if (!empty($ro['wrap'])): ?>
</table>
</div>
<div class="g-prows" data-logs="cards">
<?php endif; ?>
<?php if (empty($ro['part']) || $ro['part'] === 'cards'): ?>
<div data-logs="cards-page">
<?php foreach ($items as $it): ?>
	<a class="g-prow" data-key="<?= gp_e($it['key']) ?>"<?= $it['href'] !== '' ? ' href="' . gp_e($it['href']) . '" data-open data-src="' . gp_e($it['src']) . '"' : '' ?>>
		<span><span class="g-bd <?= gp_e($it['res'][2]) ?>"><?= gp_e($it['res'][1]) ?></span><b class="g-ltr g-el"><?= gp_e($it['ip']) ?></b><time datetime="<?= gp_e($it['iso']) ?>"><?= $it['day'] !== '' ? gp_e($it['day']) . ' ' : '' ?><?= gp_e($it['time']) ?></time></span>
		<span><span class="g-el g-ltr"><?= gp_e($it['page']) ?></span><span class="g-end"><?= gp_e($it['ua']) ?></span></span>
	</a>
	<?php if ($it['msg'] !== ''): // the same message for the phone list (the table is hidden there): without the id, which the table's copy has ?>
	<div class="g-msgrow"><?= preg_replace('/ id="msg-[a-z0-9-]+"/', '', $it['msg'], 1) ?></div>
	<?php endif; ?>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php if (!empty($ro['wrap'])): ?>
</div>
<?php endif; ?>
