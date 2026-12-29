<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// System -> Export -> Queries (panel/queries.php), a part of views/export.php. Run and Daily report leave a request for the background job; while
// it works, the script below fetches this page and replaces [data-q=result], so typed text stays. The download form has data-no-lock.
list($q_state, $q_r) = gp_q_state();
$q_live = $q_state === 'waiting' || $q_state === 'running';
$q_typed = isset($q_text) ? (string)$q_text : ($q_r !== null && empty($q_r['daily']) ? (string)$q_r['text'] : '');
$q_schema = gp_q_schema();
?>
<section class="g-card g-sec" id="queries" data-q="card">
	<div class="g-ch"><h2><?= gp_e(gp_t('q_title')) ?></h2><span class="g-mut"><?= gp_e(gp_t('q_sub')) ?></span></div>
	<div class="g-body">
	<?= gp_msg('queries') ?>
	<form method="post" action="index.php?r=export" class="gp-form" id="q-form" data-q="form">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<div class="gp-field">
			<label class="gp-label" for="q-text"><?= gp_e(gp_t('q_text')) ?></label>
			<textarea class="gp-input g-mono" id="q-text" name="q_text" rows="8" dir="ltr" spellcheck="false" autocapitalize="off" autocomplete="off" aria-describedby="q-text-help" placeholder="-- name: Busiest IP addresses of today&#10;SELECT ip, count(*) AS n FROM log WHERE id &gt;= since(1) GROUP BY ip ORDER BY n DESC;"><?= gp_e($q_typed) ?></textarea>
			<span class="gp-help" id="q-text-help"><?= gp_e(gp_t('q_text_help')) ?></span>
		</div>
		<div class="gp-field">
			<label class="gp-check"><input type="checkbox" name="q_mask" value="1"<?= !empty($_POST['q_mask']) || !empty($q_r['mask']) ? ' checked' : '' ?> data-q="mask"><span><?= gp_e(gp_t('exp_mask')) ?></span></label>
			<span class="gp-help"><?= gp_e(gp_t('q_mask_help')) ?></span>
		</div>
		<div class="gp-actions">
			<?= gp_button(gp_t('q_run'), 'primary', array('name' => 'q_do', 'value' => 'run', 'attrs' => array('data-q' => 'run'))) ?>
			<?= gp_button(gp_t('q_daily'), 'secondary', array('name' => 'q_do', 'value' => 'daily', 'attrs' => array('data-q' => 'daily'))) ?>
			<?= gp_button(gp_t('q_schema_copy'), 'secondary', array('type' => 'button', 'attrs' => array('data-q' => 'copy', 'data-done' => gp_t('q_copied')))) ?>
		</div>
		<p class="gp-help"><?= gp_e(gp_t('q_help')) ?></p>
	</form>
	<details class="g-more" data-q="schema-box"><summary><?= gp_e(gp_t('q_schema_see')) ?></summary>
		<textarea class="gp-input g-mono" rows="14" dir="ltr" readonly data-q="schema" aria-label="<?= gp_e(gp_t('q_schema_see')) ?>"><?= gp_e($q_schema) ?></textarea>
	</details>
	<div data-q="result" data-live="<?= $q_live ? '1' : '0' ?>">
	<?php if ($q_live): ?>
		<p role="status" data-q="status"><?php if ($q_state === 'running') { echo gp_e(sprintf(gp_t('q_running'), gp_num(max(1, (int)$q_r['at_query'])), gp_num($q_r['n']))); }
			else { echo gp_e(gp_t('q_waiting')); if (time() - (int)$q_r['at'] > 180) { echo ' <a class="g-lnk" href="index.php?r=jobs">' . gp_e(gp_t('q_waiting_long')) . '</a>'; } } ?></p>
		<p><a class="g-lnk" href="index.php?r=export#queries"><?= gp_e(gp_t('q_refresh')) ?></a></p>
	<?php elseif ($q_state === 'done'): $q_list = gp_q_clean(gp_q_split($q_r['text']), gp_export_needles(gp_export_secret_values()), !empty($q_r['mask'])); ?>
		<form method="post" action="index.php?r=export" class="gp-form" data-no-lock data-q="download-form">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="q_do" value="download">
			<p class="g-mut" role="status" data-q="status"><?= gp_e(sprintf(gp_t('q_done'), !empty($q_r['daily']) ? gp_t('q_daily') : gp_t('q_title'), gp_age((int)$q_r['started']), (string)$q_r['by'])) ?></p>
			<?= gp_button(gp_t('q_download'), 'primary', array('attrs' => array('data-q' => 'download'))) ?>
		</form>
		<?php if ($q_r['error'] !== ''): ?><div class="gp-flash gp-flash-error" role="alert" data-q="run-error"><?= gp_e(gp_t($q_r['error'])) ?></div><?php endif; ?>
		<?php foreach ($q_r['error'] !== '' && !$q_r['results'] ? array() : $q_list as $k => $one): $x = $q_r['results'][$k + 1] ?? null; ?>
		<div class="gp-q" data-q="query">
			<h3><?= gp_e(($k + 1) . '. ' . $one['title']) ?></h3>
			<p class="gp-help<?= $x === null || $x['error'] !== '' ? ' gp-q-bad' : '' ?>" data-q="note"><?= gp_e(gp_q_note($x)) ?></p>
			<?php if ($x !== null && $x['rows']): ?>
			<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e($one['title']) ?>"><table class="g-t gp-q-t" dir="ltr"><thead><tr><?php foreach ($x['cols'] as $c) { echo '<th scope="col">', gp_e($c), '</th>'; } ?></tr></thead><tbody>
			<?php foreach (array_slice($x['rows'], 0, GP_Q_PAGE_ROWS) as $row) { echo '<tr>'; foreach ($row as $c) { echo '<td>', $c === null ? '<span class="g-mut">NULL</span>' : gp_e(gp_cut($c, 300)), '</td>'; } echo "</tr>\n"; } ?>
			</tbody></table></div>
			<?php if (count($x['rows']) > GP_Q_PAGE_ROWS): ?><p class="gp-help"><?= gp_e(sprintf(gp_t('q_more'), GP_Q_PAGE_ROWS)) ?></p><?php endif; ?>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	<?php endif; ?>
	</div>
	</div>
</section>
<script>
(function () {
	var pick = function (n, d) { return (d || document).querySelector('[data-q=' + n + ']'); };
	pick('copy').addEventListener('click', function () {
		var b = this, t = pick('schema'), was = b.textContent;
		var byHand = function () { pick('schema-box').open = true; t.focus(); t.select(); try { return document.execCommand('copy'); } catch (e) { return false; } };
		var done = function () { b.textContent = b.getAttribute('data-done'); setTimeout(function () { b.textContent = was; }, 2000); };
		if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(t.value).then(done, function () { if (byHand()) { done(); } }); }
		else if (byHand()) { done(); }
	});
	(function poll() {
		if (pick('result').getAttribute('data-live') !== '1') { return; }
		setTimeout(function () {
			fetch('index.php?r=export', { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (h) {
				var n = pick('result', new DOMParser().parseFromString(h, 'text/html'));
				if (n) { pick('result').replaceWith(document.importNode(n, true)); }
			}).catch(function () {}).then(poll);
		}, 4000);
	})();
})();
</script>
