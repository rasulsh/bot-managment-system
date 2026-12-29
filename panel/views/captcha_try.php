<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The "Try it" page of the strong CAPTCHA mode (panel/captchatry.php). In: $pz (gv_strong_puzzle() or null), $t (the page texts),
// $tries (gp_try_list), $stats (gp_try_stats), $shapes (gp_try_shapes_read), $type (captcha.type), $mode (captcha.mode).
require_once __DIR__ . '/../../guard/shapes.php';
$try_type = isset($try_type) ? (string)$try_type : '';
$pick = '';
foreach (array('classic', 'shapes', 'text') as $k) { $pick .= '<a class="g-btn g-s" href="index.php?r=captcha_try&amp;type=' . $k . '"' . ($try_type === $k ? ' aria-current="page"' : '') . '>' . gp_e(gp_ct_label($k)) . '</a> '; }
if ($try_type === 'classic'): ?>
<section class="g-card g-sec" id="captcha-try">
	<div class="g-body"><p><?= $pick ?></p>
		<?php if ($classic === null): ?><p class="gp-note" data-try-nogd><?= gp_e(gp_t('cap_gd_missing')) ?></p><?php else: ?>
		<form method="post" action="index.php?r=captcha_try" class="gp-form" data-allow id="try-classic"><input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="type" value="classic"><input type="hidden" name="nonce" value="<?= gp_e($classic[0]) ?>">
			<img class="g-cap" alt="" width="240" height="76" src="<?= gp_e($classic[1]) ?>">
			<?php $f = gp_fid(); ?><?= gp_field($f, gp_t('try_type_it'), '<input id="' . gp_e($f) . '" class="g-inp gp-ltr" type="text" name="answer" autocomplete="off" autocapitalize="characters" spellcheck="false" dir="ltr" maxlength="20" required>') ?>
			<div class="gp-row-head"><button class="g-btn g-p g-formgo" type="submit"><?= gp_e(gp_t('try_check')) ?></button> <a class="g-btn" href="index.php?r=captcha_try&amp;type=classic"><?= gp_e(gp_t('cap_preview_btn')) ?></a></div>
		</form><?php endif; ?>
	</div>
</section>
<?php return; endif;
$digits = gv_strong_digits($t); ?>
<section class="g-card g-sec" id="captcha-try">
	<div class="g-body">
		<p class="gp-help"><?= gp_e(gp_t('try_intro')) ?></p>
		<p class="gp-help" data-try-mode><?= gp_e(sprintf(gp_t('try_now'), gp_t('opt_captcha_mode_' . $mode), gp_t('opt_captcha_type_' . $type))) ?> <a class="g-lnk" href="index.php?r=settings#set-captcha"><?= gp_e(gp_t('nav_settings')) ?></a></p>
		<p data-try-pick><?= $pick ?></p>
		<div class="g-try">
			<?php if ($pz === null): ?>
			<p class="gp-note" data-try-nogd><?= gp_e(gp_t('cap_gd_missing')) ?></p>
			<?php else: ?>
			<div class="gvp" dir="<?= gp_e($t['sc_dir']) ?>" lang="<?= $t['sc_dir'] === 'rtl' ? 'fa' : 'en' ?>">
				<p><?= gp_e($pz['kind'] === 's' ? $t['sc_sub'] : $t['sc_sub_text']) ?></p>
				<?= gv_strong_widget($pz, $t) ?>
				<?php if ($t['sc_help'] !== ''): ?><p class="hint" style="display:block"><?= gv_captcha_help_text($t['sc_help']) ?></p><?php endif; ?>
			</div>
			<form method="post" action="index.php?r=captcha_try" id="try-form" data-allow>
				<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
				<input type="hidden" name="type" value="<?= gp_e($try_type) ?>">
				<input type="hidden" name="nonce" value="<?= gp_e($pz['nonce']) ?>">
				<input type="hidden" name="answer" value="">
			</form>
			<?php endif; ?>
			<div class="g-try-side" data-try-stats>
				<dl>
					<dt><?= gp_e(gp_t('try_rate')) ?></dt><dd data-try="rate"><?= $stats[2] === null ? '&mdash;' : gp_e(gp_num($stats[2], 0)) . ' %' ?></dd>
					<dt><?= gp_e(gp_t('try_median')) ?></dt><dd data-try="median"><?= $stats[3] === null ? '&mdash;' : gp_e(gp_num($stats[3], 1)) . ' s' ?></dd>
					<dt><?= gp_e(gp_t('try_tries')) ?></dt><dd data-try="tries"><?= gp_num($stats[1]) ?> / <?= gp_num($stats[0]) ?></dd>
				</dl>
				<?php $rows = gp_try_shape_rows($shapes); ?>
				<?php if ($rows): ?>
				<h3 class="g-try-h"><?= gp_e(gp_t('try_shapes_title')) ?></h3>
				<table class="g-t g-try-shapes" data-try-shapes><thead><tr><th><?= gp_e(gp_t('try_shapes_shape')) ?></th><th><?= gp_e(gp_t('try_shapes_missed')) ?></th><th><?= gp_e(gp_t('try_shapes_asked')) ?></th></tr></thead><tbody>
				<?php foreach ($rows as $row): ?>
					<tr data-kind="<?= gp_e($row[0]) ?>"><td><svg class="g-try-ico" viewBox="-1.35 -1.35 2.7 2.7" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="<?php
					foreach (gv_shapes_outline($row[0]) as $ring) { foreach ($ring as $n => $pt) { echo ($n ? 'L' : 'M'), round($pt[0], 2), ' ', round($pt[1], 2); } echo 'Z'; } ?>"/></svg><?= gp_e(gp_t('shape_' . $row[0])) ?></td>
						<td><?= gp_num($row[2]) ?></td><td><?= gp_num($row[1]) ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<?php if ($shapes['order'] > 0): ?><p class="g-mut" data-try-order><?= gp_e(sprintf(gp_t('try_order'), gp_num($shapes['order']))) ?></p><?php endif; ?>
				<?php endif; ?>
				<?php if (!$tries): ?><p class="g-mut"><?= gp_e(gp_t('try_none')) ?></p><?php else: ?>
				<ul class="g-try-list"><?php foreach (array_slice($tries, 0, 10) as $r): ?>
					<li><span class="g-bd <?= !empty($r['ok']) ? 'g-ok' : 'g-bad' ?>"><?= gp_e(gp_t(!empty($r['ok']) ? 'try_solved' : 'try_missed')) ?></span>
						<?= gp_e(gp_num($r['ms'] / 1000, 1)) ?> s <span class="g-mut"><?= gp_e(gp_t('opt_captcha_type_' . ($r['type'] === 'text' ? 'text' : 'shapes'))) ?>, <?= gp_e(date('H:i:s', (int)$r['t'])) ?></span></li>
				<?php endforeach; ?></ul>
				<form method="post" action="index.php?r=captcha_try" data-allow><input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<button type="submit" class="g-btn g-s" name="clear" value="1"><?= gp_e(gp_t('try_clear')) ?></button></form>
				<?php endif; ?>
			</div>
		</div>
	</div>
</section>
<style>
<?= gv_strong_css() ?>
.g-try{display:flex;flex-wrap:wrap;gap:2rem;align-items:flex-start;margin-top:1rem}
.g-try .gvp{flex:0 1 336px;width:100%;margin:0;direction:inherit}
.g-try .gvp[dir=rtl]{direction:rtl}
.g-try-side{flex:1 1 14rem}
.g-try-side dl{display:grid;grid-template-columns:auto auto;gap:.3rem 1rem;justify-content:start;margin:0 0 1rem}
.g-try-side dd{margin:0;min-width:5rem;font-weight:600}
.g-try-h{font-size:1rem;margin:0 0 .4rem}.g-try-shapes{width:auto;margin:0 0 1rem}.g-try-shapes td,.g-try-shapes th{padding:.25rem .9rem .25rem 0;text-align:start}
.g-try-ico{width:18px;height:18px;vertical-align:-4px;margin-inline-end:.45rem}
.g-try-list{list-style:none;padding:0;margin:0 0 1rem}.g-try-list li{padding:.2rem 0}
[data-mode="dark"] .gvp{--fg:#e8eaed;--mut:#a9b0b8;--line:#3a3f46;--card:#202327;--acc:#3b74e8;--err:#ff8a80}
[data-mode="dark"] .gvp button.alt{color:#8ab4ff;border-color:#8ab4ff}
</style>
<?php if ($pz !== null): ?>
<script>
<?= gv_strong_board_js() ?>

(function () {
	var go = document.getElementById('gv-s'), form = document.getElementById('try-form'),
		P = gvPuzzle(<?= $pz['kind'] === 's' ? (int)$pz['targets'] : 0 ?>, <?= gv_strong_json($digits) ?>, function (ok) { go.disabled = !ok; });
	var send = function () {
		if (!P.ready()) { return; }
		form.elements.answer.value = P.answer();
		go.disabled = true; P.lock(); form.submit();
	};
	go.addEventListener('click', send);
	document.getElementById('gv-n').addEventListener('click', function () { location.href = 'index.php?r=captcha_try<?= $try_type !== '' ? '&type=' . gp_e($try_type) : '' ?>'; });
	var inp = document.getElementById('gv-a');
	if (inp) { inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(); } }); }
})();
</script>
<?php endif; ?>
