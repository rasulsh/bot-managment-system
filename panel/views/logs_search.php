<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The Request log as a search of every retained day (2026.12.18): the index (panel/logindex.php, written by the background job only) answers,
// newest first, 100 rows a page. The filter form is the day view's own; the day is replaced by a range (From / To, both optional).
//
// Without JavaScript the page is a plain GET form, and Load more is a link to the next page (before=<id>). With it, Apply and Load more
// fetch the same search as JSON (?api=search): a new search cancels the one still running (AbortController), the address bar follows the
// search (history.replaceState), so Share link, a reload and Saved filters keep working.
//
// 2026.12.18: drawn in the Metis markup (alerts, buttons, form controls) and the results in the day view's Metis table card: its header
// holds the status line and "Index up to HH:MM:SS" (gp_lxs_fresh_html: every request logged before that time is in the results), its
// footer Load more.
//
// In: $m (gp_lxs_page), $lx (gp_lx_state), $dates (log days, newest first), $user, $role.
// Everything rendered below was written by the clients this system is fighting: every value goes through gp_e().
$f = $m['filter'];
$res = $m['res'];
$q = $m['q'];
$first = $m['before'] === '';
$range_txt = $m['from'] !== '' && $m['to'] !== '' ? sprintf(gp_t('lx_range'), str_replace('T', ' ', $m['from']), str_replace('T', ' ', $m['to']))
	: ($m['from'] !== '' ? sprintf(gp_t('lx_range_from'), str_replace('T', ' ', $m['from'])) : ($m['to'] !== '' ? sprintf(gp_t('lx_range_to'), str_replace('T', ' ', $m['to'])) : gp_t('lx_range_all')));
$day_link = gp_logs_qs($f, array('view' => 'day', 'date' => $m['to_ms'] > 0 ? date('Ymd', intdiv((int)$m['to_ms'], 1000)) : ($dates ? (string)$dates[0] : date('Ymd'))));
$cov = $m['coverage'];
$lag = $lx['lag'];
?>

<?php ob_start(); ?>
		<span class="gp-badge gp-badge-info badge" data-logs="lx-mode" data-lx-mode="index"><?= gp_e(gp_t('lx_mode_index')) ?></span>
		<span class="gp-sep">·</span>
		<span data-lx="range"><?= gp_e($range_txt) ?></span>
		<span class="gp-sep">·</span> <?= gp_docs_link('14-REASON-CODES.md', '', 'logs_reason_docs') ?>
<?php $logs_meta = ob_get_clean();
ob_start();
if ($lag !== null && $lag > GP_LX_LAG_WARN): ?>
<p class="gp-note gp-note-strong alert alert-warning" data-lx="lag" role="status"><?= gp_e(sprintf(gp_t('lx_lag'), gp_lxs_ago($lag))) ?> <a class="gp-link" href="index.php?r=jobs#jobs-logindex"><?= gp_e(gp_t('lx_fb_where')) ?></a></p>
<?php endif;
if ($cov !== null):
	$bf = $cov['backfill']; ?>
<p class="gp-note alert alert-secondary" data-lx="coverage" role="status"><?= gp_e(sprintf(gp_t('lx_cov'), gp_lxs_iso($cov['scope']), gp_lxs_iso($cov['oldest']))) ?>
	<?php if (is_array($bf) && ($bf['state'] ?? '') === 'running'): ?>
	<?= gp_e(sprintf(gp_t('lx_cov_running'), gp_num((int)($bf['days_done'] ?? 0)), gp_num((int)($bf['days_total'] ?? 0)))) ?>
	<?php endif; ?>
	<a class="gp-link" href="index.php?r=jobs#jobs-logindex"><?= gp_e(gp_t('lx_cov_build')) ?></a>
	<a class="gp-link" href="<?= gp_e($day_link) ?>" data-logs="lx-day"><?= gp_e(gp_t('lx_day_view')) ?></a></p>
<?php endif;
$after_h = ob_get_clean(); ?>
<?= gp_page_header(gp_t('logs_title'), array('sub' => gp_t('lx_sub'), 'meta_html' => '<span class="gp-latin">' . $logs_meta . '</span>', 'after_html' => $after_h)) ?>

<?php
// The filter bar: the day view's fields, with the range (From / To) in place of the day and the jump to a time. No page size: a page is 100 rows.
$dmin = $dates ? gp_lxs_iso((string)$dates[count($dates) - 1]) . 'T00:00' : '';
$dmax = date('Y-m-d') . 'T23:59';
$dt_val = function ($t, $end) { return $t === '' ? '' : (strlen($t) === 10 ? $t . ($end ? 'T23:59' : 'T00:00') : $t); };
ob_start(); ?>
		<?php foreach (array('from' => array('lx_from', false), 'to' => array('lx_to', true)) as $rk => $rd): $gp_fid = gp_fid(); ?>
		<div class="gp-field" data-fbar-key="<?= gp_e($rk) ?>">
			<span class="gp-label form-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t($rd[0])) ?></label><?= gp_tip($rd[0]) ?></span>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr form-control" type="datetime-local" name="<?= gp_e($rk) ?>" value="<?= gp_e($dt_val($m[$rk], $rd[1])) ?>"<?= $dmin !== '' ? ' min="' . gp_e($dmin) . '"' : '' ?> max="<?= gp_e($dmax) ?>" data-lx="<?= gp_e($rk) ?>">
		</div>
		<?php endforeach; ?>
		<?php foreach (gp_log_filter_quick() as $k) { echo gp_log_filter_field_html($k, $f, 'flt'); } ?>
		<?= gp_qfilter_fields_html($f, 'flt', 'qp') ?>
<?php
$quick_h = ob_get_clean();
$more_h = '';
$more_n = 0;
foreach (array_values(array_diff(array_keys(gp_log_filter_fields()), gp_log_filter_quick())) as $k) {
	$more_h .= gp_log_filter_field_html($k, $f, 'flt');
	if ($k === 'method') { $more_h .= gp_qfilter_fields_html($f, 'flt', 'qs'); }
	if (isset($f[$k])) { $more_n++; }
}
if (isset($f['qs'])) { $more_n++; }
foreach (array('esc_min', 'esc_max', 'sc_min', 'sc_max') as $k) { if (isset($f[$k])) { $more_n++; } }
$more_h .= gp_log_range_fields_html($f, 'flt');
$chips = gp_lxs_chips($m);
$export_url = gp_logs_qs($f, $q + ($first ? array() : array('before' => $m['before'])) + array('export' => 'csv'));
ob_start(); ?>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="<?= gp_e($export_url) ?>" data-logs="export" title="<?= gp_e(gp_t('lx_export_hint')) ?>"><?= gp_e(gp_t('lx_export')) ?></a>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="<?= gp_e($m['url']) ?>" data-logs="share" data-copy-link><?= gp_e(gp_t('logs_share')) ?></a>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="<?= gp_e($day_link) ?>" data-logs="lx-day" title="<?= gp_e(gp_t('lx_day_hint')) ?>"><?= gp_e(gp_t('lx_day_view')) ?></a>
<?php
$tools_h = ob_get_clean();
echo gp_fbar_html(array('route' => 'logs', 'id' => 'fbar-logs', 'hidden' => array('x' => $m['hide'] ? '1' : '0'), 'quick' => $quick_h, 'more' => $more_h,
	'more_open' => $more_n > 0, 'more_n' => $more_n, 'chips' => $chips, 'n' => count($chips), 'clear' => 'index.php?r=logs', 'tools' => $tools_h));
echo gp_sf_panel_html($user ?? '', $role ?? '', 'logs', http_build_query(gp_filter_qs($f) + $q));
$skip_ips = gp_log_skip_ips();
?>
<?php if ($skip_ips): ?>
<p class="gp-note alert alert-secondary" data-logs="skip-ips"><?= gp_e(sprintf(gp_t('logs_skip_ips'), gp_num(count($skip_ips)))) ?> (<a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a>)</p>
<?php endif; ?>
<div data-lx="hidden"><?= gp_lxs_hidden_html($m) ?></div>

<?php
// The results: the Metis table card of the day view. Its header: the status line (rows shown, the total, the time; "Searching…" with a
// spinner while a search runs) and "Index up to HH:MM:SS"; its body: the rows or the empty state; its footer: where a page stopped early and
// Load more. Above the card: the note of an older page and the error with Retry.
$shown_h = implode('<span data-lx="shown">' . gp_e(gp_num(count($res['rows']))) . '</span>', array_map('gp_e', explode('%s', gp_t('lx_shown'), 2)));
$fresh_h = gp_lxs_fresh_html($lx);
?>
<section class="gp-lx" data-lx="results" aria-label="<?= gp_e(gp_t('lx_results')) ?>" aria-busy="false" data-shown="<?= (int)count($res['rows']) ?>"
	data-l-error="<?= gp_e(gp_t('lx_error')) ?>" data-l-fallback="<?= gp_e(gp_t('lx_err_index')) ?>">
	<?php if (!$first): ?>
	<p class="gp-note alert alert-secondary" data-lx="older" role="status"><?= gp_e(gp_t('lx_page_older')) ?> <a class="gp-link" href="<?= gp_e($m['url']) ?>" data-lx="newest"><?= gp_e(gp_t('lx_newest')) ?></a></p>
	<?php endif; ?>
	<div class="gp-note gp-note-strong gp-lx-error alert alert-danger" data-lx="error" role="alert" hidden>
		<span data-lx="error-text"></span>
		<button type="button" class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-lx="retry"><?= gp_e(gp_t('lx_retry')) ?></button>
	</div>
	<div class="card gp-log-card">
		<div class="card-header gp-log-card-head">
			<div class="gp-lx-bar gp-latin" data-lx="bar" role="status" aria-live="polite" aria-atomic="true">
				<span class="gp-lx-busy" data-lx="busy" hidden><span class="spinner-border spinner-border-sm text-primary gp-spinner" aria-hidden="true"></span><?= gp_e(gp_t('lx_searching')) ?></span>
				<span data-lx="summary"><?= $shown_h ?><span data-lx="total-wrap"<?= $res['total'] === null ? ' hidden' : '' ?>><span class="gp-sep">·</span><span data-lx="total"><?= gp_lxs_total_html($res) ?></span></span><span class="gp-sep">·</span><span data-lx="took"><?= gp_lxs_took_html($res) ?></span></span>
			</div>
			<p class="gp-lx-fresh gp-latin mb-0"<?= $fresh_h === '' ? ' hidden' : '' ?> data-lx="fresh-wrap"><span data-lx="fresh"><?= $fresh_h ?></span><span class="gp-sep">·</span><?= gp_e(gp_t('lx_fresh_next')) ?><?= gp_tip('lx_fresh') ?></p>
		</div>
		<div class="card-body p-0 table-responsive gp-log-scroll" data-lx="list"><?= gp_lxs_list_html($m) ?></div>
		<div class="card-footer gp-log-card-foot gp-lx-foot">
			<div data-lx="partial"><?= gp_lxs_partial_html($m) ?></div>
			<div class="gp-logs-nav" data-lx="more-wrap"><?= gp_lxs_more_html($m) ?></div>
		</div>
	</div>
</section>

<script>
// The search without a page load (2026.12.18). Apply and Load more fetch ?api=search (JSON, the page's own session and role); the rows come
// rendered and escaped by the server, the same markup as the page. A new search aborts the one still running. Without this script the form
// and the Load more link work as they are.
(function () {
	var form = document.getElementById('fbar-logs'), box = document.querySelector('[data-lx="results"]');
	if (!form || !box || !window.fetch || !window.URLSearchParams || !window.AbortController) { return; }
	var q = function (k) { return box.querySelector('[data-lx="' + k + '"]'); };
	var apply = form.querySelector('[data-fbar-apply]'), list = q('list'), part = q('partial'), more = q('more-wrap'), busy = q('busy');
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
		box.classList.toggle('gp-lx-running', on);
		busy.hidden = !on;
		if (apply) { apply.disabled = on; }
	};
	var fail = function (msg) { errText.textContent = msg || box.getAttribute('data-l-error'); err.hidden = false; };
	// The chips of the filter card are in its footer (gp_fbar_html()); the number of active filters is in its header and on the phone's
	// Filters button.
	var swapChips = function (html, n) {
		var foot = form.querySelector(':scope > .gp-fbar-foot');
		if (html) {
			if (!foot) { foot = document.createElement('div'); foot.className = 'card-footer gp-fbar-foot'; form.appendChild(foot); }
			foot.innerHTML = html;
		} else if (foot) { foot.remove(); }
		var badge = form.querySelector('[data-fbar="n"]');
		if (badge) { badge.textContent = fmt(n || 0); badge.className = 'gp-badge ' + (n > 0 ? 'gp-badge-info' : 'gp-badge-off') + ' badge'; }
		var title = form.querySelector('.gp-fbar-title');
		if (title) {
			var pill = title.querySelector('.badge');
			if (n > 0) {
				if (!pill) { pill = document.createElement('span'); pill.className = 'badge rounded-pill bg-primary-subtle text-primary-emphasis ms-1'; title.appendChild(document.createTextNode(' ')); title.appendChild(pill); }
				pill.textContent = fmt(n);
			} else if (pill) { pill.remove(); }
		}
	};
	var show = function (j, append) {
		if (!append) {
			list.innerHTML = j.list_html || '';
			shown = j.shown || 0;
			q('total').innerHTML = j.total_html || '';
			q('total-wrap').hidden = !j.total_html;
			var hid = document.querySelector('[data-lx="hidden"]'); if (hid) { hid.innerHTML = j.hidden_html || ''; }
			var older = q('older'); if (older) { older.remove(); }
			swapChips(j.chips_html, j.chips_n);
			var share = document.querySelector('[data-logs="share"]'), exp = document.querySelector('[data-logs="export"]');
			if (share && j.url) { share.setAttribute('href', j.url); }
			if (exp && j.export_url) { exp.setAttribute('href', j.export_url); }
			if (j.url && window.history && history.replaceState) { history.replaceState(null, '', j.url); }
		} else {
			var tbl = list.querySelector('[data-logs="table"]');
			if (tbl && j.rows_html) { tbl.insertAdjacentHTML('beforeend', j.rows_html); }
			shown += j.shown || 0;
			if (tbl) { tbl.setAttribute('aria-rowcount', String(shown + 1)); }
		}
		q('shown').textContent = fmt(shown);
		q('took').innerHTML = j.took_html || '';
		q('fresh').innerHTML = j.fresh_html || '';
		q('fresh-wrap').hidden = !j.fresh_html;
		part.innerHTML = j.partial_html || '';
		more.innerHTML = j.more_html || '';
		if (window.gpLogDetails) { window.gpLogDetails(list); }
		if (window.gpTips) { window.gpTips(list); }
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
		}).catch(function (e) {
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
