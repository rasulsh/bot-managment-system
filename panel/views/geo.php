<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// GeoIP: active databases, source upload, compile, rollback and the lookup tester.
//
// Source file names, tag names and error text come from files an operator
// uploaded or from the compile step: all of it goes through gp_e().
$st = $status;
$now = time();
$warn = gp_geo_warnings($st, (int)$geo_rules, $cfg);
$limit = (int)$st['limit'];
$web_limit = gp_geo_web_limit($cfg);
$mb = function ($b) { return $b >= 1048576 ? sprintf('%.1f MiB', $b / 1048576) : sprintf('%.0f KiB', $b / 1024); };
?>

<div class="g-stack">
<?php foreach ($warn as $w): ?>
<div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('geo_w_' . $w)) ?></span></div>
<?php endforeach; ?>

<section class="g-card g-sec" id="geo-db">
	<div class="g-ch"><h1><?= gp_e(gp_t('geo_title')) ?></h1><span class="g-mut"><?= gp_e(gp_t('geo_sub')) ?></span></div>
	<div class="g-ch g-ch-sub"><h2 id="geo-active-h"><?= gp_e(gp_t('geo_active')) ?></h2><?= gp_tip('geo_active') ?></div>
	<?php /* A scrolling table with no control inside must take keyboard focus itself, so a keyboard user can scroll it (axe scrollable-region-focusable, P5). */ ?>
	<div class="gp-table-wrap table-responsive" tabindex="0" role="region" aria-labelledby="geo-active-h" data-geo="db-table">
	<table class="g-t g-stackt">
		<thead><tr>
			<th><?= gp_e(gp_t('geo_c_db')) ?></th><th><?= gp_e(gp_t('geo_c_source')) ?></th><th><?= gp_e(gp_t('geo_c_built')) ?></th>
			<th><?= gp_e(gp_t('geo_c_age')) ?></th><th><?= gp_e(gp_t('geo_c_v4')) ?></th><th><?= gp_e(gp_t('geo_c_v6')) ?></th><th><?= gp_e(gp_t('tbl_actions')) ?></th>
		</tr></thead>
		<tbody>
		<?php foreach (array('country' => 'geo_country', 'asn' => 'geo_asn_db') as $k => $label): $d = $st[$k]; ?>
		<tr>
			<td class="g-main-cell"><strong><?= gp_e(gp_t($label)) ?></strong><span class="g-sub gp-mono"><?= gp_e($k) ?>.bin</span></td>
			<?php if ($d === null): ?>
			<td colspan="5"><?= gp_e(gp_t('geo_none')) ?></td>
			<?php elseif (!$d['valid']): ?>
			<td colspan="5"><span class="gp-badge gp-badge-bad badge"><?= gp_e(gp_t('geo_w_corrupt')) ?></span></td>
			<?php else: ?>
			<td class="gp-mono gp-ltr g-wrap"><?= gp_e($d['source']) ?></td>
			<td data-l="<?= gp_e(gp_t('geo_c_built')) ?>"><?= gp_e(gmdate('Y-m-d H:i', $d['built'])) ?> UTC</td>
			<td data-l="<?= gp_e(gp_t('geo_c_age')) ?>"><span class="gp-badge <?= $d['age_days'] > GP_GEO_STALE_DAYS ? 'gp-badge-warn' : 'gp-badge-on' ?> badge"><?= gp_e(gp_num($d['age_days'])) ?> <?= gp_e(gp_t('geo_days')) ?></span></td>
			<td data-l="<?= gp_e(gp_t('geo_c_v4')) ?>"><?= gp_e(gp_num($d['v4'])) ?></td>
			<td data-l="<?= gp_e(gp_t('geo_c_v6')) ?>"><?= gp_e(gp_num($d['v6'])) ?></td>
			<?php endif; ?>
			<td class="g-act">
				<?php if ($d !== null && $d['prev']): ?>
				<form method="post" action="index.php?r=geo" data-confirm="<?= gp_e(sprintf(gp_t('geo_rb_confirm'), $k)) ?>" style="display:inline">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="kind" value="<?= gp_e($k) ?>">
					<?= gp_sure('<button class="g-btn g-s" type="submit" name="do" value="rollback" aria-label="' . gp_e(gp_t('geo_rollback') . ': ' . $k) . '">' . gp_e(gp_t('geo_rollback')) . '</button>', sprintf(gp_t('geo_rb_confirm'), $k), gp_t('geo_rollback')) ?><?= gp_tip('geo_rollback') ?>
				</form>
				<?php endif; ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<div class="g-body">
	<?= gp_msg('geo-status') ?>
	<?php if ($st['compile']): ?>
	<p class="gp-help"><?= gp_e(gp_t('geo_last_compile')) ?>: <?= gp_e(gp_age($st['compile']['time'])) ?> <?= gp_e(gp_t('ago')) ?>
		<span class="gp-badge <?= $st['compile']['ok'] ? 'gp-badge-on' : 'gp-badge-bad' ?> badge"><?= gp_e(gp_t($st['compile']['ok'] ? 'geo_ok' : 'geo_failed')) ?></span></p>
	<?php endif; ?>
	<?php foreach ($st['errors'] as $e): ?><p class="gp-text-bad gp-ltr gp-mono"><?= gp_e((string)$e) ?></p><?php endforeach; ?>
	<?php if ($st['ignored_tags']): ?>
	<p class="gp-help"><?= gp_e(gp_t('geo_ignored')) ?>: <span class="gp-mono gp-ltr"><?= gp_e(implode(', ', array_slice(array_keys($st['ignored_tags']), 0, 60))) ?></span></p>
	<?php endif; ?>
	<details class="g-more"><summary><?= gp_e(gp_t('geo_how')) ?></summary><p class="g-mut"><?= gp_e(gp_t('geo_unknown_rule')) ?> <?= gp_e(gp_t('geo_meta')) ?></p></details>
	</div>
</section>

<section class="g-card g-sec gp-form" id="geo-sources">
	<div class="g-ch"><h2><?= gp_e(gp_t('geo_sources')) ?></h2><?= gp_tip('geo_sources') ?><span class="g-count"><?= gp_num(count($st['sources'])) ?> / <?= gp_num((int)$st['sources_all']) ?></span></div>
	<?= gp_msg('geo-sources') ?>
	<?php
	$gflt = array('name' => array('geo_c_file', 'has'), 'use' => array('geo_c_use', 'is'));
	$gchips = gp_filter_chips($filter, array_map(function ($d) { return gp_t($d[0]); }, $gflt), array('name' => 'text', 'use' => 'choice'),
		function ($q) { return 'index.php?' . http_build_query(array_merge(array('r' => 'geo'), $q)) . '#geo-sources'; });
	?>
	<?php if ($st['sources'] || $filter): // nothing to filter before the first source file ?>
	<details class="g-fold"<?= $filter ? ' open' : '' ?>><summary><?= gp_e(gp_t('rules_more_filters')) ?></summary>
	<form method="get" action="index.php#geo-sources" class="gp-form">
		<input type="hidden" name="r" value="geo">
		<div class="gp-filters gp-filters-2">
			<?php foreach ($gflt as $fk => $fd): $fv = isset($filter[$fk]) ? $filter[$fk] : null; ?>
			<div class="gp-field">
				<span class="gp-label form-label"><label for="gf-<?= gp_e($fk) ?>"><?= gp_e(gp_t($fd[0])) ?></label><?= gp_tip($fk === 'name' ? 'geo_filter' : 'flt_use') ?></span>
				<div class="gp-fgroup">
					<?= gp_filter_op_select($fk, $fv, $fd[1]) ?>
					<?= gp_multi_input('gf-' . $fk, $fk, gp_filter_text($fv), $fk === 'use' ? array('used', 'unused', 'new', 'error') : array(), $fk === 'use' ? 'placeholder="used,unused,new,error"' : '') ?>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
		<div class="gp-row-head">
			<button class="gp-btn gp-btn-ghost btn btn-outline-secondary" type="submit"><?= gp_e(gp_t('filter')) ?></button>
			<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=geo#geo-sources"><?= gp_e(gp_t('reset')) ?></a>
		</div>
		<?= gp_filter_chips_html($gchips) ?>
	</form>
	</details>
	<?php endif; ?>
	<div class="g-body">
	<?php if (!$st['dir_writable']): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('geo_up_nowrite')) ?>: <?= gp_e($st['dir']) ?></div><?php endif; ?>
	<?php if ($st['sources']): ?>
	<div class="g-tw">
	<table class="g-t g-stackt g-t-flush">
		<thead><tr><th><?= gp_e(gp_t('geo_c_file')) ?></th><th><?= gp_e(gp_t('geo_c_size')) ?></th><th><?= gp_e(gp_t('geo_c_mtime')) ?></th><th><?= gp_e(gp_t('geo_c_use')) ?></th><th><?= gp_e(gp_t('tbl_actions')) ?></th></tr></thead>
		<tbody>
		<?php foreach ($st['sources'] as $s): ?>
		<tr>
			<td class="g-main-cell gp-mono gp-ltr gp-col-name"><?= gp_e((string)($s['name'] ?? '')) ?></td>
			<td data-l="<?= gp_e(gp_t('geo_c_size')) ?>"><?= gp_e($mb((int)($s['size'] ?? 0))) ?></td>
			<td data-l="<?= gp_e(gp_t('geo_c_mtime')) ?>"><?= gp_e(gmdate('Y-m-d H:i', (int)($s['mtime'] ?? 0))) ?> UTC</td>
			<td>
				<?php if (!empty($s['error'])): ?><span class="gp-badge gp-badge-bad badge"><?= gp_e((string)$s['error']) ?></span>
				<?php elseif (!empty($s['new'])): ?><span class="gp-badge gp-badge-info badge"><?= gp_e(gp_t('geo_not_compiled')) ?></span>
				<?php elseif (!empty($s['used'])): ?><span class="gp-badge gp-badge-on badge"><?= gp_e(implode(' + ', array_map('strval', $s['used']))) ?></span>
				<?php else: ?><span class="gp-badge gp-badge-off badge"><?= gp_e(gp_t('geo_unused')) ?></span><?php endif; ?>
			</td>
			<td class="g-act">
				<form method="post" action="index.php?r=geo" data-confirm="<?= gp_e(sprintf(gp_t('geo_del_confirm'), (string)($s['name'] ?? ''))) ?>" style="display:inline">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="name" value="<?= gp_e((string)($s['name'] ?? '')) ?>">
					<?= gp_sure(gp_button(gp_t('geo_delete'), 'danger', array('size' => 'sm', 'name' => 'do', 'value' => 'delete', 'aria' => gp_t('geo_delete') . ': ' . (string)($s['name'] ?? ''))), sprintf(gp_t('geo_del_confirm'), (string)($s['name'] ?? '')), gp_t('geo_delete'), 'g-btn g-s g-danger') ?><?= gp_tip('geo_delete') ?>
				</form>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php endif; ?>

	<form method="post" action="index.php?r=geo" enctype="multipart/form-data">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $fid = gp_fid(); ?>
		<?= gp_field($fid, gp_t('geo_upload'), '<input id="' . gp_e($fid) . '" class="gp-input form-control" type="file" name="source" accept=".mmdb,.dat" data-gp-max-bytes="' . gp_e((string)$web_limit) . '"'
			. ' data-gp-too-big="' . gp_e(sprintf(gp_t('geo_up_js_big'), $st['dir'])) . '">'
			. '<span class="gp-help">' . gp_e(gp_t('geo_upload_limit')) . ': ' . gp_e($mb($web_limit)) . '. ' . gp_e(gp_t('geo_upload_sftp')) . '</span>', array('tip' => 'geo_upload')) ?>
		<div class="gp-upload-msg" data-gp-upload-msg hidden></div>
		<div class="gp-row-head">
			<button class="gp-btn gp-btn-primary btn btn-primary" type="submit" name="do" value="upload" data-gp-upload-send><?= gp_e(gp_t('geo_upload_btn')) ?></button>
			<button class="gp-btn gp-btn-ghost btn btn-outline-secondary" type="submit" name="do" value="compile"><?= gp_e(gp_t('geo_compile')) ?></button><?= gp_tip('geo_compile') ?>
		</div>
	</form>
	<?= gp_msg('geo-upload') ?>
	<details class="g-more"><summary><?= gp_e(gp_t('geo_how_upload')) ?></summary>
		<p class="g-mut"><?= gp_e(gp_t('geo_sources_help')) ?> <code class="gp-mono gp-ltr"><?= gp_e($st['dir']) ?></code></p>
		<p class="g-mut"><?= gp_e(gp_t('geo_upload_help')) ?> <?= gp_e(gp_t('geo_upload_limit')) ?>: <?= gp_e($mb($web_limit)) ?> (<?= gp_e(gp_t('geo_upload_limit_by')) ?>). <?= gp_e(gp_t('geo_upload_proxy')) ?></p>
		<p class="g-mut"><?= gp_e(gp_t('geo_upload_city')) ?></p>
		<p class="g-mut"><?= gp_e(gp_t('geo_compile_help')) ?></p>
	</details>
	<?php if ($jobs): ?>
	<div class="gp-help"><?= gp_e(gp_t('geo_jobs')) ?>:
		<?php foreach ($jobs as $j): ?>
		<span class="gp-badge gp-badge-off gp-ltr badge"><?= gp_e((string)($j['status'] ?? '?')) ?></span>
		<span class="gp-mono"><?= gp_e(gp_age((float)($j['requested_at'] ?? 0))) ?> <?= gp_e(gp_t('ago')) ?></span>
		<?php endforeach; ?>
		<a class="g-lnk" href="index.php?r=jobs"><?= gp_e(gp_t('nav_jobs')) ?></a>
	</div>
	<?php endif; ?>
	</div>
</section>

<section class="g-card g-sec" id="geo-tester">
<form method="get" action="index.php#geo-tester" class="gp-form">
	<input type="hidden" name="r" value="geo">
	<div class="g-ch"><h2><?= gp_e(gp_t('geo_tester')) ?></h2></div>
	<div class="g-body">
	<p class="gp-help"><?= gp_e(gp_t('geo_tester_help')) ?></p>
	<?= gp_tester_links('geo') ?>
	<div class="gp-grid-2">
		<?php $f1 = gp_fid(); $f2 = gp_fid(); $f3 = gp_fid(); ?>
		<?= gp_field($f1, gp_t('rules_test_ip'), '<input id="' . gp_e($f1) . '" class="gp-input gp-ltr form-control" type="text" name="ip" value="' . gp_e($test_in['ip']) . '" placeholder="203.0.113.7" spellcheck="false">', array('tip' => 'geo_ip')) ?>
		<?= gp_field($f2, gp_t('rules_test_ua'), '<input id="' . gp_e($f2) . '" class="gp-input gp-ltr form-control" type="text" name="ua" value="' . gp_e($test_in['ua']) . '" spellcheck="false">', array('tip' => 'geo_ua')) ?>
		<?= gp_field($f3, gp_t('rules_test_path'), '<input id="' . gp_e($f3) . '" class="gp-input gp-ltr form-control" type="text" name="path" value="' . gp_e($test_in['path']) . '" placeholder="/">', array('tip' => 'geo_path')) ?>
	</div>
	<label class="gp-check"><input class="form-check-input" type="checkbox" name="verified" value="1"<?= $test_in['verified'] ? ' checked' : '' ?>>
		<span><?= gp_e(gp_t('rules_test_verified')) ?></span><?= gp_tip('geo_verified') ?></label>
	<div class="gp-row-head"><?= gp_button(gp_t('rules_test_run'), 'secondary', array('name' => 'test', 'value' => '1')) ?></div>
	<?php if ($test_ran && $test === null): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('geo_bad_ip')) ?></div>
	<?php elseif ($test !== null): ?>
	<div class="gp-note alert alert-secondary" role="status">
		<dl class="gp-dl">
			<dt><?= gp_e(gp_t('geo_cc')) ?></dt><dd class="gp-mono"><?= $test['cc'] !== '' ? gp_flag_html($test['cc']) : gp_e(gp_t('geo_unknown')) ?></dd>
			<dt><?= gp_e(gp_t('geo_asn')) ?></dt><dd class="gp-mono"><?= gp_e($test['asn'] > 0 ? 'AS' . $test['asn'] : gp_t('geo_unknown')) ?></dd>
		</dl>
		<?php if ($test['winner']): $w = $test['winner']; ?>
		<div><strong><?= gp_e(gp_t('rules_test_winner')) ?>:</strong> <bdi><?= gp_e($w['name']) ?></bdi> (<code class="gp-mono"><?= gp_e($w['id']) ?></code>)
			&rarr; <?= gp_e(gp_t('rules_act_' . $w['action'])) ?>, <?= gp_e(gp_t('rules_mode_' . $w['mode'])) ?></div>
		<?php else: ?><div><?= gp_e(gp_t('rules_test_none')) ?></div><?php endif; ?>
		<?php if (count($test['matches']) > 1 || $test['skipped']): ?>
		<div class="gp-help"><?= gp_e(gp_t('rules_test_also')) ?>:
			<?php foreach ($test['matches'] as $m): ?><code class="gp-mono"><?= gp_e($m['id']) ?></code><?= in_array($m['id'], $test['skipped'], true) ? ' (' . gp_e(gp_t('rules_test_skipped')) . ')' : '' ?> <?php endforeach; ?>
		</div>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	</div>
</form>
</section>
</div>
