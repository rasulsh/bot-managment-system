<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Reachability (2026.12.39): opened on a phone on each network. Every script of an outside service is loaded in a frame of its own, under the
// policy visitors get, and timed; the calls that check answers are tried from this server. In: $list (gp_ct_reach_list), $server (type => result).
$csrf = gp_csrf_token();
$scripts = gp_ct_reach_scripts();
$host = function ($u) { return (string)parse_url($u, PHP_URL_HOST); };
$res = function ($x) { return $x === null ? '<span class="g-mut">&mdash;</span>' : '<span class="g-bd ' . ($x[0] ? 'g-ok' : 'g-bad') . '">' . gp_e($x[0] ? sprintf(gp_t('ct_ms'), gp_num($x[1])) : gp_t('ct_r_no')) . '</span>'; };
?>
<div class="g-title"><h1><?= gp_e(gp_t('nav_captcha_reach')) ?></h1><span class="g-mut"><?= gp_e(gp_t('ct_r_sub')) ?></span></div>
<!--gp-after-header-->
<div class="g-stack">
<?= gp_msg('captcha-reach') ?>
<section class="g-card g-sec" id="reach-browser">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_r_browser')) ?></h2></div>
	<div class="g-body"><p><?= gp_e(gp_t('ct_r_browser_x')) ?></p>
		<p class="g-mut" data-reach-net><?= gp_e(sprintf(gp_t('ct_r_net'), $net)) ?></p></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_r_browser')) ?>"><table class="g-t g-stackt">
		<thead><tr><th scope="col"><?= gp_e(gp_t('ct_type')) ?></th><th scope="col"><?= gp_e(gp_t('ct_r_addr')) ?></th><th scope="col"><?= gp_e(gp_t('ct_r_result')) ?></th></tr></thead>
		<tbody><?php foreach ($scripts as $id => $s): ?>
		<tr data-reach="<?= gp_e($id) ?>"><td class="g-main-cell"><b><?= gp_e(gp_ct_label($s[0])) ?></b></td><td data-l="<?= gp_e(gp_t('ct_r_addr')) ?>"><bdi class="g-ltr"><?= gp_e($host($s[1])) ?></bdi></td>
			<td data-l="<?= gp_e(gp_t('ct_r_result')) ?>"><span class="g-bd" data-reach-res role="status"><?= gp_e(gp_t('ct_r_idle')) ?></span></td></tr>
		<?php endforeach; ?></tbody></table></div>
	<form method="post" action="index.php?r=captcha_reach" id="reach-form" class="g-body" style="padding-top:14px"><input type="hidden" name="csrf" value="<?= gp_e($csrf) ?>"><input type="hidden" name="do" value="browser"><input type="hidden" name="res" value="">
		<button type="button" class="g-btn g-p" id="reach-again"><?= gp_e(gp_t('ct_r_start')) ?></button> <noscript><span class="g-mut"><?= gp_e(gp_t('ct_r_js')) ?></span></noscript> <span class="g-mut" id="reach-kept" role="status"></span></form>
	<div id="reach-frames" aria-hidden="true" style="position:absolute;width:1px;height:1px;overflow:hidden;opacity:0"></div>
</section>
<section class="g-card g-sec" id="reach-server">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_r_server')) ?></h2></div>
	<div class="g-body"><p><?= gp_e(gp_t('ct_r_server_x')) ?></p></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_r_server')) ?>"><table class="g-t g-stackt">
		<thead><tr><th scope="col"><?= gp_e(gp_t('ct_type')) ?></th><th scope="col"><?= gp_e(gp_t('ct_r_addr')) ?></th><th scope="col"><?= gp_e(gp_t('ct_r_result')) ?></th></tr></thead>
		<tbody><?php $last = null; foreach ($list as $x) { if ($x['by'] === 'server') { $last = $x; break; } }
		foreach (gp_ct_ext() as $t): ?>
		<tr data-reach-server="<?= gp_e($t) ?>"><td class="g-main-cell"><b><?= gp_e(gp_ct_label($t)) ?></b></td><td data-l="<?= gp_e(gp_t('ct_r_addr')) ?>"><bdi class="g-ltr"><?= gp_e($host(gv_ct_adapter($t)['verify'])) ?></bdi></td>
			<td data-l="<?= gp_e(gp_t('ct_r_result')) ?>"><?= $res($last['r'][$t] ?? null) ?></td></tr>
		<?php endforeach; ?></tbody></table></div>
	<form method="post" action="index.php?r=captcha_reach" class="g-body" style="padding-top:14px"><input type="hidden" name="csrf" value="<?= gp_e($csrf) ?>">
		<button class="g-btn g-p g-formgo" type="submit" name="do" value="server"><?= gp_e(gp_t('ct_r_test')) ?></button> <?= $last ? '<span class="g-mut">' . gp_e(sprintf(gp_t('ap_pv_at'), gp_age($last['t']))) . '</span>' : '' ?></form>
</section>
<?php $seen = array_filter($list, function ($x) { return $x['by'] === 'browser'; }); if ($seen): ?>
<section class="g-card g-sec" id="reach-list">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_r_before')) ?></h2></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_r_before')) ?>"><table class="g-t g-stackt">
		<thead><tr><th scope="col"><?= gp_e(gp_t('ct_r_network')) ?></th><th scope="col"><?= gp_e(gp_t('ct_r_when')) ?></th><?php foreach ($scripts as $s): ?><th scope="col"><bdi class="g-ltr"><?= gp_e($host($s[1])) ?></bdi></th><?php endforeach; ?></tr></thead>
		<tbody><?php foreach (array_slice($seen, 0, 30) as $x): ?>
		<tr><td class="g-main-cell"><?= gp_e($x['net']) ?></td><td data-l="<?= gp_e(gp_t('ct_r_when')) ?>"><?= gp_e(date('Y-m-d H:i', $x['t'])) ?></td>
			<?php foreach ($scripts as $id => $s): ?><td data-l="<?= gp_e($host($s[1])) ?>"><?= $res($x['r'][$id] ?? null) ?></td><?php endforeach; ?></tr>
		<?php endforeach; ?></tbody></table></div>
</section>
<?php endif; ?>
</div>
<script>
// One after another, so that they do not slow each other down.
(function () {
	var ids = <?= gv_strong_json(array_map('strval', array_keys($scripts))) ?>, T = <?= gv_strong_json(array('wait' => gp_t('ct_r_wait'), 'no' => gp_t('ct_r_no'), 'ms' => gp_t('ct_ms'), 'kept' => gp_t('ct_r_kept'))) ?>;
	var box = document.getElementById('reach-frames'), form = document.getElementById('reach-form'), again = document.getElementById('reach-again'), kept = document.getElementById('reach-kept'), out = {}, at = -1, timer = 0;
	function cell(id) { return document.querySelector('[data-reach="' + id + '"] [data-reach-res]'); }
	function show(id, r) { var c = cell(id); c.textContent = r[0] ? T.ms.replace('%s', r[1].toLocaleString('en-US')) : T.no; c.className = 'g-bd ' + (r[0] ? 'g-ok' : 'g-bad'); }
	function next() {
		clearTimeout(timer); box.textContent = ''; at++;
		if (at >= ids.length) {
			again.disabled = false;
			form.elements.res.value = JSON.stringify(out);
			fetch(form.action, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams(new FormData(form))}).then(function (r) { kept.textContent = r.ok ? T.kept : ''; }, function () { kept.textContent = ''; });
			return;
		}
		var f = document.createElement('iframe'); f.src = 'index.php?r=captcha_reach&frame=' + ids[at]; f.title = ids[at];
		box.appendChild(f);
		timer = setTimeout(function () { got(ids[at], false, 20000); }, 20000);
	}
	function got(id, ok, ms) { if (id !== ids[at] || out[id]) { return; } out[id] = [ok, ms]; show(id, out[id]); next(); }
	addEventListener('message', function (e) { var d = e.data; if (d && typeof d.ct === 'string' && box.firstChild && e.source === box.firstChild.contentWindow) { got(d.ct, d.ok === true, Math.round(+d.ms || 0)); } });
	function start() { out = {}; at = -1; again.disabled = true; kept.textContent = ''; ids.forEach(function (id) { var c = cell(id); c.textContent = T.wait; c.className = 'g-bd'; }); next(); }
	again.addEventListener('click', start);
})();
</script>
