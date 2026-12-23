<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// IP lists: the lists table, the editor (paste or upload), the entries of one list,
// the lookup tester and the compile status.
//
// List names, notes, entries and error text come from the operator or from uploaded
// files: all of it goes through gp_e().
$now = time();
$form = is_array($edit ?? null) ? $edit : null;
$sv = is_array($save ?? null) ? $save : null;
$errors = $sv ? $sv['errors'] : array();
$report = $sv ? $sv['report'] : null;
$mb = function ($b) { return $b >= 1048576 ? sprintf('%.1f MiB', $b / 1048576) : sprintf('%.0f KiB', $b / 1024); };
$sel = function ($a, $b) { return $a === $b ? ' selected' : ''; };
// A role that may only read (ui-audit UX-2): no "New ... list", "View" instead of "Edit", one line instead of Save.
$can_edit = gp_acl_allows($role ?? 'admin', 'iplists', 'POST');
$wcodes = array();
foreach ($health as $h) { $wcodes[] = $h; }
?>

<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// IP lists (2026.12.23): the lists, the automatic feeds, the never-check list and an address check on one page; the editor and the
// entries of a list are panels at its side.
//
// List names, notes, entries and error text come from the operator or from uploaded files: all of it goes through gp_e().
$now = time();
$form = is_array($edit ?? null) ? $edit : null;
$sv = is_array($save ?? null) ? $save : null;
$errors = $sv ? $sv['errors'] : array();
$report = $sv ? $sv['report'] : null;
$mb = function ($b) { return $b >= 1048576 ? sprintf('%.1f MiB', $b / 1048576) : sprintf('%.0f KiB', $b / 1024); };
$sel = function ($a, $b) { return $a === $b ? ' selected' : ''; };
// A role that may only read (ui-audit UX-2): no "New ... list", "View" instead of "Edit", one line instead of Save.
$can_edit = gp_acl_allows($role ?? 'admin', 'iplists', 'POST');
$wcodes = is_array($health) ? $health : array();
// NAV-4 / NAV-5: the editor, the entries of one list and the feed editor are panels at the side of this one page (?new=1, ?edit=,
// ?list=, ?new_feed=, ?edit_feed=; the same addresses as before, and their #ipl-* anchors still land on them).
$ipl_feed = is_array($feed_edit ?? null) ? $feed_edit : null;
$ipl_list_name = function ($id) use ($all) { foreach ($all as $r) { if ($r['id'] === $id) { return (string)$r['name']; } } return (string)$id; };
$ipl_obj = '';
if ($form !== null) {
	$ipl_obj = $form['id'] === '' ? gp_t('ipl_new_' . ($form['type'] === 'allow' ? 'allow' : 'block')) : sprintf(gp_t($can_edit ? 'ipl_edit_title' : 'ipl_view_title'), (string)$form['name'] !== '' ? (string)$form['name'] : (string)$form['id']);
}
$ipl_feeds = is_array($feeds_state ?? null) ? $feeds_state['feeds'] : array();
$ipl_never = isset($never) && is_array($never) ? $never : null;
$ipl_never_n = $ipl_never === null ? 0 : array_sum(array_map(function ($k) use ($ipl_never) { return count($ipl_never[$k] ?? array()); }, array('paths', 'params')));

// D7 (2026.11.54): ?sort= on the Lists table. The counters come from the compiled status and the hit counts; a list without them sorts last.
$ipl_sort = gp_sort_get(array('name', 'type', 'mode', 'status', 'entries', 'addresses', 'hits', 'last'));
$visible = gp_sort_rows($visible, array(
	'name' => function ($r) { return (string)$r['name']; }, 'type' => function ($r) { return gp_t('ipl_type_' . $r['type']); },
	'mode' => function ($r) { return gp_t('rules_mode_' . $r['mode']); }, 'status' => function ($r) { return $r['enabled'] ? 1 : 0; },
	'entries' => function ($r) { return $r['stat'] ? (int)$r['stat']['entries'] : null; },
	'addresses' => function ($r) { return $r['stat'] ? (int)$r['stat']['addresses'] : null; },
	'hits' => function ($r) { return $r['hit'] ? (int)($r['hit']['h24'] ?? 0) : null; },
	'last' => function ($r) { return !empty($r['hit']['last']) ? (int)$r['hit']['last'] : null; }), $ipl_sort);
$so = function ($k, $label_key, $o = array()) use ($ipl_sort) { return gp_sort_th(gp_e(gp_t($label_key)), $k, 'iplists', $ipl_sort, array_merge(array('keep' => array('name', 'type', 'mode', 'status'), 'anchor' => '#ipl-lists'), $o)); };
$ipl_drop_rows = array();
foreach ($all as $r) { $c = $r['stat']; if ($c && ((int)($c['dropped_n'] ?? 0) > 0 || (int)($c['invalid'] ?? 0) > 0)) { $ipl_drop_rows[] = array($r, $c); } }
?>
<div class="g-stack">
<?php if ($state['state'] === 'invalid'): ?><div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('ipl_file_invalid')) ?></span></div><?php endif; ?>
<?php foreach ($wcodes as $h): if ($pending && $h[0] === 'pending') { continue; } // the note under the address check says it ?>
<div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('al_iplist_' . $h[0])) ?><?= $h[1] !== '' ? ': ' . gp_e((string)$h[1]) : '' ?></span></div>
<?php endforeach; ?>
<?php foreach ($warnings as $w): ?>
<div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><strong><?= gp_e(gp_t('ipl_w_' . $w[0])) ?></strong><?= $w[1] !== '' ? ' <span class="gp-mono gp-ltr">' . gp_e($w[1]) . '</span>' : '' ?></span></div>
<?php endforeach; ?>

<?php // Three parts of one page. With the script the links are tabs (one part at a time); without it every part is on the page. ?>
<div class="g-title g-parts">
	<h1><?= gp_e(gp_t('ipl_title')) ?></h1>
	<nav class="g-seg" aria-label="<?= gp_e(gp_t('ipl_parts')) ?>" data-ipl="parts">
		<a href="#ipl-lists"><?= gp_e(gp_t('ipl_tab_lists')) ?> <span class="g-count"><?= gp_e(gp_num(count($all))) ?></span></a>
		<a href="#ipl-feeds"><?= gp_e(gp_t('ipl_part_feeds')) ?> <span class="g-count"><?= gp_e(gp_num(count($ipl_feeds))) ?></span></a>
		<?php if ($ipl_never !== null): ?><a href="#ipl-never"><?= gp_e(gp_t('nav_exempt')) ?> <span class="g-count"><?= gp_e(gp_num($ipl_never_n)) ?></span></a><?php endif; ?>
	</nav>
</div>

<section class="g-card g-sec" id="ipl-lists" data-part="lists" aria-label="<?= gp_e(gp_t('ipl_list')) ?>">
	<div class="g-ch">
		<h2><?= gp_e(gp_t('ipl_tab_lists')) ?></h2>
		<?php if ($can_edit): ?>
		<div class="g-r">
			<a class="g-btn g-s" href="index.php?r=iplists&amp;new=1&amp;type=allow#ipl-editor"><?= gp_icon('plus') ?><?= gp_e(gp_t('ipl_new_allow')) ?></a>
			<a class="g-btn <?= $form === null && $ipl_feed === null && $eid === '' ? 'g-p' : 'g-s' ?>" href="index.php?r=iplists&amp;new=1&amp;type=block#ipl-editor"><?= gp_icon('plus') ?><?= gp_e(gp_t('ipl_new_block')) ?></a>
		</div>
		<?php endif; ?>
	</div>
	<?= gp_msg('ipl-lists') ?>
	<div class="g-body" id="ipl-tester">
		<form method="get" action="index.php#ipl-tester" class="g-inline" data-ipl="tester">
			<input type="hidden" name="r" value="iplists">
			<input class="g-inp gp-ltr" type="text" name="ip" value="<?= gp_e($test_ip) ?>" placeholder="<?= gp_e(gp_t('ipl_check_ph')) ?>" aria-label="<?= gp_e(gp_t('rules_test_ip')) ?>" spellcheck="false" autocomplete="off">
			<button class="g-btn g-s" type="submit" name="test" value="1"><?= gp_icon('search') ?><?= gp_e(gp_t('ipl_check_btn')) ?></button>
			<?= gp_tip('ipl_ip') ?>
		</form>
		<?php if ($test_ran && $test === null): ?>
		<div class="g-note g-warn g-result" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('geo_bad_ip')) ?></span></div>
		<?php elseif ($test !== null): ?>
		<div class="g-result" role="status" data-ipl="test-result">
			<p><strong><?= gp_e(gp_t('ipl_effective')) ?>:</strong> <?= gp_e(gp_t('ipl_eff_' . ($test['effective'] === '' ? 'none' : $test['effective']))) ?></p>
			<?php foreach ($test['live'] as $t => $l): ?>
			<p><?= gp_e(gp_t('ipl_live')) ?>: <span class="g-bd <?= $t === 'block' ? 'g-bad' : 'g-ok' ?>"><?= gp_e(gp_t('ipl_type_' . $t)) ?></span> &rarr; <code class="gp-mono"><?= gp_e($l['id']) ?></code> (<?= gp_e(gp_t($l['monitor'] ? 'rules_mode_monitor' : 'rules_mode_enforce')) ?>)</p>
			<?php endforeach; ?>
			<?php if ($test['matches']): ?>
			<ul>
				<?php foreach ($test['matches'] as $m): ?><li><bdi><?= gp_e($m['name']) ?></bdi> (<code class="gp-mono"><?= gp_e($m['id']) ?></code>) · <span class="g-bd <?= $m['type'] === 'block' ? 'g-bad' : 'g-ok' ?>"><?= gp_e(gp_t('ipl_type_' . $m['type'])) ?></span>
					<?= gp_e(gp_t($m['enabled'] ? 'on' : 'off')) ?> · <?= gp_e(gp_t('rules_mode_' . $m['mode'])) ?> · <span class="gp-mono gp-ltr"><?= gp_e($m['entry']) ?></span> (<?= gp_e(gp_t('ipl_c_line')) ?> <?= gp_e((string)$m['line']) ?>)</li><?php endforeach; ?>
			</ul>
			<?php else: ?><p><?= gp_e(gp_t('ipl_no_match')) ?></p><?php endif; ?>
		</div>
		<?php endif; ?>
		<?php if ($test_ran): ?><div class="g-result-also"><?= gp_tester_links('iplists') ?></div><?php endif; ?>
		<?php if ($pending): ?><p class="g-note g-warn g-result" data-ipl="pending"><?= gp_icon('clock') ?><span><?= gp_e(gp_t('ipl_pending')) ?> <a class="g-lnk" href="#ipl-compile"><?= gp_e(gp_t('ipl_compile_now')) ?></a></span></p><?php endif; ?>
	</div>
	<?php if (!$visible): ?>
		<div class="g-emp" data-ipl="lists-empty"><?= gp_icon('list-filter') ?><p><?= gp_e(gp_t(!$all ? 'ipl_empty' : ($filter ? 'flt_no_match' : 'no_results'))) ?></p></div>
	<?php else: ?>
	<div class="g-tw"><table class="g-t g-stackt" data-ipl="lists-table">
		<thead><tr data-sort-label="<?= gp_e(gp_t('rules_sort') . ':') ?>">
			<?php // Mode and address count share a column with state and entries; each keeps its own sort (IPL-04).
			$also = function ($k, $label_key, $desc = false) use ($ipl_sort) {
				$next = $ipl_sort[0] === $k ? ($ipl_sort[1] ? $k : '-' . $k) : ($desc ? '-' . $k : $k);
				return ' <a class="gp-sort g-sort-also" href="' . gp_e(gp_sort_href('iplists', $next, '#ipl-lists', array('name', 'type', 'mode', 'status'))) . '" data-sort="' . gp_e($k) . '">' . gp_e(gp_t($label_key)) . ($ipl_sort[0] === $k ? ' <span aria-hidden="true">' . ($ipl_sort[1] ? '&darr;' : '&uarr;') . '</span>' : '')
					. '<span class="sr-only"> (' . gp_e(gp_t($ipl_sort[0] === $k ? ($ipl_sort[1] ? 'sort_desc' : 'sort_asc') : 'sort_by')) . ')</span></a>';
			}; ?>
			<?= $so('name', 'ipl_f_name') ?><?= $so('type', 'ipl_f_type') ?><?= $so('status', 'ipl_c_state', array('after_html' => $also('mode', 'ipl_f_mode'))) ?><?= $so('entries', 'ipl_c_entries', array('class' => 'gp-num', 'first_desc' => true, 'after_html' => $also('addresses', 'ipl_c_addr', true))) ?>
			<?= $so('hits', 'rules_c_hits', array('class' => 'gp-num', 'first_desc' => true)) ?><?= $so('last', 'rules_c_last', array('class' => 'g-hm', 'first_desc' => true)) ?><th scope="col"><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th>
		</tr></thead>
		<tbody>
		<?php foreach ($visible as $r):
			$c = $r['stat']; $h = $r['hit'];
			$owned = function_exists('gp_feed_owner') && gp_feed_owner($r['id']) !== null;
			$chip = !$r['enabled'] ? 'off' : ($r['mode'] === 'enforce' ? 'on' : 'test');
			// TB-10 (2026.11.54): every row action is named for its list ("Delete: Hosting ranges"), not only "Delete".
			$post = function ($do, $label, array $extra = array(), $confirm = '', $danger = false) use ($r) {
				return gp_row_menu_post($label, 'index.php?r=iplists', array_merge(array('id' => $r['id']), $extra), array('do', $do),
					array('confirm' => $confirm, 'danger' => $danger, 'aria' => $label . ': ' . $r['name']));
			};
		?>
		<tr data-list="<?= gp_e($r['id']) ?>" data-row class="<?= $chip === 'off' ? 'g-r-off' : '' ?><?= ($form !== null && $form['id'] === $r['id']) || $eid === $r['id'] ? ' g-on' : '' ?>">
			<td class="g-main-cell">
				<a class="g-rb" href="index.php?r=iplists&amp;edit=<?= gp_u($r['id']) ?>#ipl-editor" title="<?= gp_e(gp_t($can_edit ? 'rules_edit' : 'rules_view')) ?>"><bdi><?= gp_e($r['name']) ?></bdi></a>
				<span class="g-sub"><?php if ($r['note'] !== ''): ?><bdi><?= gp_e($r['note']) ?></bdi><?php else: ?><span class="gp-ltr"><?= gp_e($r['id']) ?></span><?php endif; ?></span>
			</td>
			<td><span class="g-bd <?= $r['type'] === 'block' ? 'g-bad' : 'g-ok' ?>"><?= gp_e(gp_t('ipl_type_' . $r['type'])) ?></span></td>
			<td data-state-cell>
				<?php if ($can_edit && !$owned): ?>
				<form method="post" action="index.php?r=iplists" class="g-state" data-state>
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="do" value="set">
					<input type="hidden" name="id" value="<?= gp_e($r['id']) ?>">
					<?php // On and Test switch the list on in that mode; Off sends enabled=0, which wins over the hidden 1 before it. ?>
					<input type="hidden" name="enabled" value="1">
					<?php foreach (array('on' => array('mode', 'enforce', 'rules_tab_active'), 'test' => array('mode', 'monitor', 'rules_tab_test'), 'off' => array('enabled', '0', 'rules_tab_off')) as $v => $d): ?>
					<button type="submit" name="<?= $d[0] ?>" value="<?= $d[1] ?>" class="g-st-<?= $v ?>" aria-pressed="<?= $chip === $v ? 'true' : 'false' ?>" aria-label="<?= gp_e(gp_t($d[2]) . ': ' . $r['name']) ?>"><?= gp_e(gp_t($d[2])) ?></button>
					<?php endforeach; ?>
				</form>
				<?php else: ?><span class="g-bd <?= $chip === 'on' ? 'g-ok' : ($chip === 'test' ? 'g-pur' : '') ?>" data-mode-pill="<?= gp_e($r['mode']) ?>"><?= gp_e(gp_t('rules_tab_' . ($chip === 'on' ? 'active' : $chip))) ?></span><?php if ($owned): ?><span class="g-sub"><?= gp_e(gp_t('ipl_from_feed')) ?></span><?php endif; ?><?php endif; ?>
			</td>
			<td class="gp-num" data-l="<?= gp_e(gp_t('ipl_c_entries')) ?>">
				<a class="g-lnk" href="index.php?r=iplists&amp;list=<?= gp_u($r['id']) ?>#ipl-entries" aria-label="<?= gp_e(($c ? gp_num((int)$c['entries']) . ' · ' : '') . gp_t('ipl_entries') . ': ' . $r['name']) ?>"><?= $c ? gp_e(gp_num((int)$c['entries'])) : '—' ?></a>
				<?php if ($c && $c['invalid']): ?><span class="g-bd g-warn"><?= gp_e(gp_num((int)$c['invalid'])) ?> <?= gp_e(gp_t('ipl_invalid_short')) ?></span><?php endif; ?>
				<?php if ($c): ?><span class="g-sub"><?= gp_e(gp_num((int)$c['addresses'])) ?> <?= gp_e(gp_t((int)$c['addresses'] === 1 ? 'ipl_address_word' : 'ipl_addresses_word')) ?><?= $c['v6'] ? ' + ' . gp_e(gp_num((int)$c['v6'])) . ' IPv6' : '' ?></span><?php endif; ?>
			</td>
			<td class="gp-num" data-l="<?= gp_e(gp_t('rules_c_hits')) ?>"><?= $h ? gp_e(gp_num((int)($h['h24'] ?? 0)) . ' / ' . gp_num((int)($h['d7'] ?? 0))) : '—' ?></td>
			<td class="g-hm g-mut"><?= !empty($h['last']) ? gp_e(gp_age((int)$h['last'])) . ' ' . gp_e(gp_t('ago')) : '—' ?></td>
			<td class="g-act">
				<?= gp_row_menu($r['name'], array(
					gp_row_menu_link(gp_t($can_edit ? 'rules_edit' : 'rules_view'), 'index.php?r=iplists&edit=' . gp_u($r['id']) . '#ipl-editor', gp_t($can_edit ? 'rules_edit' : 'rules_view') . ': ' . $r['name']),
					gp_row_menu_link(gp_t('ipl_entries'), 'index.php?r=iplists&list=' . gp_u($r['id']) . '#ipl-entries', gp_t('ipl_entries') . ': ' . $r['name']),
					gp_row_menu_link(gp_t('ipl_export'), 'index.php?r=iplists&export=' . gp_u($r['id']), gp_t('ipl_export') . ': ' . $r['name']),
					'divider',
					$post('delete', gp_t('rules_delete'), array(), sprintf(gp_t('ipl_delete_confirm'), $r['name']), true),
				)) ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
	<?php if ($all): ?>
	<details class="g-fold" data-ipl="filters"<?= $filter ? ' open' : '' ?>>
		<summary><?= gp_e(gp_t('rules_more_filters')) ?></summary>
		<?= gp_filter_form_html('iplists', array(
			'name' => array('ipl_f_name', 'has', array(), 'ipl_filter_name'),
			'type' => array('ipl_f_type', 'is', array('allow' => gp_t('ipl_type_allow'), 'block' => gp_t('ipl_type_block')), 'ipl_type', 'select'),
			'mode' => array('ipl_f_mode', 'is', array('enforce' => gp_t('rules_mode_enforce'), 'monitor' => gp_t('rules_mode_monitor')), 'ipl_mode', 'select'),
			'status' => array('ipl_f_status', 'is', array('enabled' => gp_t('on'), 'disabled' => gp_t('off')), 'ipl_enabled', 'select')),
			$filter, gp_sort_hidden($ipl_sort), array(), array('id' => 'fbar-ipl-lists', 'anchor' => '#ipl-lists')) ?>
	</details>
	<?php endif; ?>
	<details class="g-fold" data-ipl="precedence"><summary><?= gp_e(gp_t('ipl_precedence_title')) ?></summary><p><?= gp_e(gp_t('ipl_precedence')) ?></p></details>
</section>

<?php require __DIR__ . '/iplists_feeds.php'; ?>

<?php if ($ipl_never !== null) { require __DIR__ . '/iplists_never.php'; } ?>

<section class="g-card g-sec" data-part="lists">
	<details class="g-fold" id="ipl-compile"<?= $pending || !empty($status['errors']) || gp_has_msg('ipl-compile') || gp_has_msg('ipl-status') ? ' open' : '' ?>>
		<summary><?= gp_e(gp_t('ipl_compile_title')) ?><?php if ($status): ?> <span class="g-bd <?= !empty($status['ok']) ? 'g-ok' : 'g-bad' ?>"><?= gp_e(gp_t(!empty($status['ok']) ? 'geo_ok' : 'geo_failed')) ?></span> <span class="g-count"><?= gp_e(gp_age((int)$status['time'])) ?> <?= gp_e(gp_t('ago')) ?></span><?php endif; ?></summary>
		<?= gp_msg('ipl-status') ?>
		<div class="g-tw"><table class="g-t g-stackt"><thead><tr><th><?= gp_e(gp_t('ipl_f_type')) ?></th><th><?= gp_e(gp_t('geo_c_built')) ?></th><th class="gp-num">IPv4</th><th class="gp-num">IPv6</th><th><?= gp_e(gp_t('ipl_c_lists')) ?></th><th><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th></tr></thead><tbody>
			<?php foreach (array('allow', 'block') as $t): $ti = ($status && is_array($status['types'][$t] ?? null)) ? $status['types'][$t] : null; ?>
			<tr><td class="g-main-cell"><span class="g-bd <?= $t === 'block' ? 'g-bad' : 'g-ok' ?>"><?= gp_e(gp_t('ipl_type_' . $t)) ?></span> <code><?= gp_e($t) ?>.bin</code></td>
				<?php if ($ti): ?><td data-l="<?= gp_e(gp_t('geo_c_built')) ?>"><?= gp_e(gmdate('Y-m-d H:i', (int)$ti['built'])) ?> UTC</td><td class="gp-num" data-l="IPv4"><?= gp_e(gp_num((int)$ti['v4'])) ?></td><td class="gp-num" data-l="IPv6"><?= gp_e(gp_num((int)$ti['v6'])) ?></td>
				<td class="g-wrap gp-ltr g-wide"><?= gp_e(implode(', ', array_map('strval', (array)$ti['lists']))) ?></td>
				<?php else: ?><td colspan="4" class="g-mut"><?= gp_e(gp_t('ipl_no_file')) ?></td><?php endif; ?>
				<td class="g-act"><?php if ($prev[$t] && $can_edit): ?>
					<form method="post" action="index.php?r=iplists" data-confirm="<?= gp_e(sprintf(gp_t('ipl_rb_confirm'), $t)) ?>">
						<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="type" value="<?= gp_e($t) ?>">
						<?= gp_sure('<button class="g-btn g-s" type="submit" name="do" value="rollback" aria-label="' . gp_e(gp_t('geo_rollback') . ': ' . $t . '.bin') . '">' . gp_icon('history') . gp_e(gp_t('geo_rollback')) . '</button>', sprintf(gp_t('ipl_rb_confirm'), $t), gp_t('geo_rollback')) ?></form>
				<?php endif; ?></td></tr>
			<?php endforeach; ?>
		</tbody></table></div>
		<?php if ($status): ?><p class="g-mut"><?= gp_e(gp_t('geo_last_compile')) ?>: <?= gp_e(gp_age((int)$status['time'])) ?> <?= gp_e(gp_t('ago')) ?> (<?= gp_e((string)($status['by'] ?? '?')) ?>)</p>
		<?php foreach ((array)($status['errors'] ?? array()) as $e): ?><p class="gp-text-bad gp-ltr gp-mono"><?= gp_e((string)$e) ?></p><?php endforeach; ?>
		<?php endif; ?>
		<div data-ipl="dropped">
			<h3><?= gp_e(gp_t('ipl_dropped_title')) ?></h3>
			<?php if (!$ipl_drop_rows): ?><p class="g-mut"><?= gp_e(gp_t('ipl_none_dropped')) ?></p>
			<?php else: ?>
			<p class="g-mut"><?= gp_e(gp_t('ipl_dropped_help')) ?></p>
			<ul>
				<?php foreach ($ipl_drop_rows as $dr): $r = $dr[0]; $c = $dr[1]; ?>
				<li><strong><bdi><?= gp_e($r['name']) ?></bdi></strong>:
					<?php foreach ((array)($c['dropped'] ?? array()) as $why => $n): if ((int)$n > 0): ?><span class="gp-badge gp-badge-warn"><?= gp_e(gp_t('ipl_why_' . $why)) ?>: <?= gp_e(gp_num((int)$n)) ?></span> <?php endif; endforeach; ?>
					<?php if ((int)($c['invalid'] ?? 0) > 0): ?><span class="gp-badge gp-badge-warn"><?= gp_e(gp_num((int)$c['invalid'])) ?> <?= gp_e(gp_t('ipl_invalid_short')) ?></span><?php endif; ?>
					<span class="g-sub gp-mono gp-ltr"><?php foreach ((array)($c['dropped_samples'] ?? array()) as $sm): ?><?= gp_e((string)$sm[0]) ?> (<?= gp_e((string)$sm[1]) ?>)<br><?php endforeach; ?>
					<?php foreach ((array)($c['invalid_samples'] ?? array()) as $sm): ?><?= gp_e(gp_t('ipl_c_line') . ' ' . (string)$sm[0] . ': ' . (string)$sm[1]) ?><br><?php endforeach; ?></span></li>
				<?php endforeach; ?>
			</ul>
			<?php endif; ?>
		</div>
		<?= gp_msg('ipl-compile') ?>
		<?php if ($can_edit): ?>
		<form method="post" action="index.php?r=iplists" class="g-inline">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<button class="g-btn <?= $pending ? 'g-p' : 'g-s' ?>" type="submit" name="do" value="compile" data-ipl="compile-btn"><?= gp_icon('refresh-cw') ?><?= gp_e(gp_t('ipl_compile_now')) ?></button><?= gp_tip('ipl_compile') ?>
			<label class="gp-check"><input type="checkbox" name="job" value="1"><span><?= gp_e(gp_t('ipl_compile_job')) ?></span></label><?= gp_tip('ipl_compile_job') ?>
		</form>
		<p class="g-mut"><?= gp_e(gp_t('ipl_compile_help')) ?></p>
		<?php endif; ?>
		<?php if ($jobs): ?>
		<p class="g-mut"><?= gp_e(gp_t('geo_jobs')) ?>:
			<?php foreach ($jobs as $j): ?><span class="g-bd"><?= gp_e((string)($j['status'] ?? '?')) ?></span> <?= gp_e(gp_age((float)($j['requested_at'] ?? 0))) ?> <?= gp_e(gp_t('ago')) ?> <?php endforeach; ?>
			<a class="g-lnk" href="index.php?r=jobs"><?= gp_e(gp_t('nav_jobs')) ?></a></p>
		<?php endif; ?>
	</details>
</section>
</div>

<?php /* ------------------------------------------------------------ panels at the side */ ?>
<?php if ($form !== null): ?>
<?= gp_drawer_begin('ipl-editor', $ipl_obj, 'index.php?r=iplists', $form['id'] !== '' ? '<span class="gp-mono">' . gp_e((string)$form['id']) . '</span>' : '') ?>
<form method="post" action="index.php?r=iplists" enctype="multipart/form-data" class="gp-form g-form" data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="id" value="<?= gp_e((string)$form['id']) ?>">
	<?php if ($form['id'] !== '' && !empty($form['base_version'])): ?><input type="hidden" name="base_version" value="<?= gp_e((string)$form['base_version']) ?>"><?php endif; ?>
	<?php if ($sv && $sv['pending'] !== ''): ?><input type="hidden" name="pending" value="<?= gp_e($sv['pending']) ?>"><?php endif; ?>
	<?php if ($report && ($report['invalid_n'] || $report['refused_n'])): // only when a line was not accepted (a clean preview has nothing to skip) ?>
	<div class="gp-note gp-note-strong" role="alert" data-ipl="not-accepted">
		<strong><?= gp_e(gp_t('ipl_confirm_title')) ?></strong>
		<?php if ($report['invalid_n']): ?>
		<p><?= gp_e(gp_t('ipl_bad_lines')) ?> (<?= gp_num($report['invalid_n']) ?>):</p>
		<div class="gp-table-wrap"><table class="gp-table g-t"><thead><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th></tr></thead><tbody>
			<?php foreach ($report['invalid'] as $b): ?><tr><td class="gp-mono"><?= gp_e((string)$b[0]) ?></td><td class="gp-mono gp-ltr"><?= gp_e($b[1]) ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php endif; ?>
		<?php if ($report['refused_n']): ?>
		<p><?= gp_e(gp_t('ipl_refused_lines')) ?> (<?= gp_num($report['refused_n']) ?>):</p>
		<div class="gp-table-wrap"><table class="gp-table g-t"><thead><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th><th><?= gp_e(gp_t('ipl_c_why')) ?></th></tr></thead><tbody>
			<?php foreach ($report['refused'] as $b): ?><tr><td class="gp-mono"><?= gp_e((string)$b[0]) ?></td><td class="gp-mono gp-ltr"><?= gp_e($b[1]) ?></td><td><?= gp_e(gp_t('ipl_why_' . $b[2])) ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php endif; ?>
		<label class="gp-check"><input type="checkbox" name="accept" value="1"><span><?= gp_e(gp_t('ipl_accept')) ?></span><?= gp_tip('ipl_accept') ?></label>
	</div>
	<?php endif; ?>
	<?php if ($sv && $sv['msg'] === 'ipl_preview' && is_array($sv['diff'] ?? null)): $df = $sv['diff']; ?>
	<div class="gp-note gp-note-strong" role="status" data-ipl="preview">
		<strong><?= gp_e(gp_t('ipl_preview')) ?></strong>
		<p data-ipl="diff-counts"><span class="gp-badge gp-badge-on"><?= gp_e(gp_t('ipl_diff_added')) ?>: <?= gp_e(gp_num($df['added_n'])) ?></span>
			<span class="gp-badge gp-badge-bad"><?= gp_e(gp_t('ipl_diff_removed')) ?>: <?= gp_e(gp_num($df['removed_n'])) ?></span>
			<span class="gp-badge gp-badge-off"><?= gp_e(gp_t('ipl_diff_unchanged')) ?>: <?= gp_e(gp_num($df['unchanged'])) ?></span>
			· <?= gp_e(gp_t('ipl_diff_total')) ?>: <?= gp_e(gp_num($df['total'])) ?></p>
		<?php if (!empty($df['nothing'])): ?><p><?= gp_e(gp_t('ipl_diff_nothing')) ?></p><?php endif; ?>
		<?php if ($df['mode'] === 'replace' && (int)$df['total'] === 0 && (int)$df['removed_n'] > 0): ?>
		<p class="gp-error" role="alert" data-ipl="remove-all"><?= gp_e(sprintf(gp_t('ipl_diff_remove_all'), gp_num((int)$df['removed_n']))) ?></p>
		<?php endif; ?>
		<?php foreach (array('added' => 'ipl_diff_added', 'removed' => 'ipl_diff_removed') as $dk => $dl): if ($df[$dk]): ?>
		<p class="gp-help"><?= gp_e(gp_t($dl)) ?> (<?= gp_e(gp_num($df[$dk . '_n'])) ?>):</p>
		<pre class="gp-mono gp-ltr gp-pre" data-ipl="diff-<?= gp_e($dk) ?>"><?= gp_e(implode("\n", $df[$dk]) . ($df[$dk . '_n'] > count($df[$dk]) ? "\n…" : '')) ?></pre>
		<?php endif; endforeach; ?>
		<?php if (!empty($sv['report']['invalid_n']) || !empty($sv['report']['refused_n'])): ?>
		<p class="gp-help"><?= gp_e(gp_t('ipl_preview_skipped')) ?> (<?= gp_e(gp_num((int)$sv['report']['invalid_n'] + (int)$sv['report']['refused_n'])) ?>)</p>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<fieldset class="gp-section">
		<legend class="gp-label"><?= gp_e(gp_t('ipl_sec_details')) ?></legend>
		<div class="gp-grid-2">
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" type="text" name="name" maxlength="80" dir="auto" value="<?= gp_e($form['name']) ?>">
				<?php if (isset($errors['name'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_err_name')) ?></span><?php endif; ?>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_name'), $gp_ctl, array('tip' => 'ipl_name')) ?>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<?php if ($form['id'] !== ''): ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" type="text" value="<?= gp_e(gp_t('ipl_type_' . $form['type'])) ?>" disabled>
				<?php else: ?>
				<select id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" name="type">
					<option value="block"<?= $sel($form['type'], 'block') ?>><?= gp_e(gp_t('ipl_type_block')) ?></option>
					<option value="allow"<?= $sel($form['type'], 'allow') ?>><?= gp_e(gp_t('ipl_type_allow')) ?></option>
				</select>
				<?php endif; ?>
				<span class="gp-help"><?= gp_e(gp_t('ipl_h_type_' . $form['type'])) ?></span>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_type'), $gp_ctl, array('tip' => 'ipl_type')) ?>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<select id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" name="mode">
					<option value="monitor"<?= $sel($form['mode'], 'monitor') ?>><?= gp_e(gp_t('rules_mode_monitor')) ?></option>
					<option value="enforce"<?= $sel($form['mode'], 'enforce') ?>><?= gp_e(gp_t('rules_mode_enforce')) ?></option>
				</select>
				<span class="gp-help"><?= gp_e(gp_t('ipl_h_mode')) ?></span>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_mode'), $gp_ctl, array('tip' => 'ipl_mode')) ?>
			<div class="gp-field">
				<label class="gp-check"><input type="checkbox" name="enabled" value="1"<?= !empty($form['enabled']) ? ' checked' : '' ?>><span><?= gp_e(gp_t('ipl_f_enabled')) ?></span><?= gp_tip('ipl_enabled') ?></label>
			</div>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" type="text" name="note" maxlength="200" dir="auto" value="<?= gp_e($form['note']) ?>">
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_note'), $gp_ctl, array('tip' => 'ipl_note')) ?>
		</div>
	</fieldset>
	<fieldset class="gp-section">
		<legend class="gp-label"><?= gp_e(gp_t('ipl_sec_content')) ?></legend>
		<p class="gp-help"><?= gp_e(gp_t('ipl_format_help')) ?></p>
		<?php if (!empty($form['text_big'])): ?>
		<div class="gp-note" role="status" data-ipl="big"><?= gp_e(sprintf(gp_t('ipl_big_notice'), gp_num((int)$form['text_lines']), gp_num(gp_ipl_editor_lines()))) ?>
			<a href="index.php?r=iplists&amp;export=<?= gp_u((string)$form['id']) ?>"><?= gp_e(gp_t('ipl_export')) ?></a> ·
			<a href="index.php?r=iplists&amp;list=<?= gp_u((string)$form['id']) ?>#ipl-entries"><?= gp_e(gp_t('ipl_tab_entries')) ?></a></div>
		<?php endif; ?>
		<?php if ($form['id'] !== ''): $em = (string)($form['edit_mode'] ?? 'add'); ?>
		<fieldset class="gp-field gp-radios" data-ipl="modes">
			<legend class="gp-label"><?= gp_e(gp_t('ipl_edit_mode')) ?><?= gp_tip('ipl_edit_mode') ?></legend>
			<?php foreach (array('add', 'replace', 'remove') as $mk): ?>
			<label class="gp-check"><input type="radio" name="edit_mode" value="<?= gp_e($mk) ?>"<?= $em === $mk ? ' checked' : '' ?>><span><strong><?= gp_e(gp_t('ipl_mode_' . $mk)) ?></strong> — <?= gp_e(gp_t('ipl_mode_' . $mk . '_h')) ?></span></label>
			<?php endforeach; ?>
		</fieldset>
		<?php endif; ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<textarea id="<?= gp_e($gp_fid) ?>" class="gp-textarea gp-ltr g-inp" name="text" rows="<?= $form['id'] !== '' && !empty($form['text']) ? 14 : 8 ?>" spellcheck="false" placeholder="203.0.113.0/24&#10;2001:db8::/32&#10;198.51.100.7"><?= gp_e((string)($form['text'] ?? '')) ?></textarea>
			<?php if ($form['id'] !== ''): ?><span class="gp-help"><?= gp_e(gp_t('ipl_h_text_edit')) ?></span><?php endif; ?>
			<span class="gp-help"><?= gp_e(gp_t('ipl_h_expires')) ?></span>
			<?php if (isset($errors['text'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_err_' . $errors['text'])) ?></span><?php endif; ?>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_text'), $gp_ctl, array('tip' => 'ipl_text')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" type="file" name="file" accept=".txt,.csv,.lst,.list">
			<span class="gp-help"><?= $limit > 0 ? gp_e(gp_t('geo_upload_limit')) . ': ' . gp_e($mb($limit)) . '. ' : '' ?><?= gp_e(gp_t('ipl_upload_sftp')) ?></span>
			<?php if (isset($errors['file'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_up_toobig')) ?></span><?php endif; ?>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_file'), $gp_ctl, array('tip' => 'ipl_file')) ?>
		<div class="gp-field">
			<label class="gp-check"><input type="checkbox" name="force" value="1"<?= !empty($form['force']) ? ' checked' : '' ?> data-ipl="force"><span><?= gp_e(gp_t('ipl_f_force')) ?></span><?= gp_tip('ipl_force') ?></label>
			<span class="gp-help"><?= gp_e(gp_t('ipl_h_force')) ?></span>
			<?php $gp_fid = gp_fid(); ?>
			<?= gp_field($gp_fid, gp_t('ipl_force_confirm'), '<input id="' . gp_e($gp_fid) . '" class="gp-input g-inp" type="text" name="force_confirm" value="" autocomplete="off" spellcheck="false" placeholder="' . gp_e(gp_t('ipl_f_name')) . '">',
				array('class' => 'gp-ipl-force-confirm', 'error' => isset($errors['force']) ? gp_t('ipl_force_unconfirmed') : '')) ?>
		</div>
	</fieldset>
	<?php if (!$can_edit): ?>
	<div class="gp-row-head"><p class="gp-readonly-note" data-readonly-note><?= gp_e(gp_t('readonly_note')) ?></p>
		<a class="gp-btn gp-btn-ghost" href="index.php?r=iplists"><?= gp_e(gp_t('close')) ?></a></div>
	<?php else: ?>
	<div class="gp-row-head g-sticky-foot">
		<?php if ($form['id'] !== '' && !($sv && $sv['msg'] === 'ipl_preview')): ?>
		<button class="gp-btn gp-btn-primary" type="submit" name="do" value="preview" data-ipl="preview-btn"><?= gp_e(gp_t('ipl_btn_preview')) ?></button>
		<?php else: ?>
		<?= gp_button(gp_t($form['id'] !== '' ? 'ipl_btn_confirm' : 'save'), 'primary', array('name' => 'do', 'value' => 'save')) ?>
		<?php if ($form['id'] !== ''): ?><button class="gp-btn gp-btn-ghost" type="submit" name="do" value="preview"><?= gp_e(gp_t('ipl_btn_preview_again')) ?></button><?php endif; ?>
		<?php endif; ?>
		<a class="gp-btn gp-btn-ghost" href="index.php?r=iplists" data-close><?= gp_e(gp_t('cancel')) ?></a>
	</div>
	<?php endif; ?>
	<?= gp_msg('ipl-editor') ?>
</form>
<?= gp_drawer_end() ?>
<?php elseif ($ipl_feed !== null): ?>
<?php require __DIR__ . '/iplists_feed_edit.php'; ?>
<?php elseif ($eid !== ''): ?>
<?= gp_drawer_begin('ipl-entries', sprintf(gp_t('ipl_entries_title'), $ipl_list_name($eid)), 'index.php?r=iplists', gp_e(gp_num($entries[1]) . ' / ' . gp_num($entries[2]) . ' ' . gp_t('ipl_c_entries')) . ($entries[3] ? ', ' . gp_e(gp_num($entries[3]) . ' ' . gp_t('ipl_invalid_short')) : '') . ($entries[1] > GP_IPL_SHOW_MAX ? ' — ' . gp_e(gp_t('ipl_first') . ' ' . gp_num(GP_IPL_SHOW_MAX)) : '')) ?>
	<?php $ec = ($status && isset($status['lists'][$eid]) && is_array($status['lists'][$eid])) ? $status['lists'][$eid] : array(); ?>
	<?php if ($ec && (int)($ec['expired'] ?? 0) > 0): ?>
	<div class="g-note" role="status"><?= gp_icon('clock') ?><span><?= gp_e(str_replace('%d', (string)(int)$ec['expired'], gp_t('ipl_expired_removed'))) ?></span></div>
	<?php endif; ?>
	<?php if ($ec && ((int)($ec['dropped_n'] ?? 0) > 0 || (int)($ec['invalid'] ?? 0) > 0)): ?>
	<div class="gp-note" role="status"><strong><?= gp_e(gp_t('ipl_dropped_title')) ?>:</strong>
		<?php foreach ((array)($ec['dropped'] ?? array()) as $why => $n): if ((int)$n > 0): ?><span class="gp-badge gp-badge-warn"><?= gp_e(gp_t('ipl_why_' . $why)) ?>: <?= gp_e(gp_num((int)$n)) ?></span> <?php endif; endforeach; ?>
		<span class="gp-mono gp-ltr"><?php foreach ((array)($ec['dropped_samples'] ?? array()) as $sm): ?><br><?= gp_e((string)$sm[0]) ?> (<?= gp_e((string)$sm[1]) ?>)<?php endforeach; ?>
		<?php foreach ((array)($ec['invalid_samples'] ?? array()) as $sm): ?><br><?= gp_e(gp_t('ipl_c_line') . ' ' . (string)$sm[0] . ': ' . (string)$sm[1]) ?><?php endforeach; ?></span></div>
	<?php endif; ?>
	<div class="g-esearch" data-ipl="entry-search">
		<?= gp_filter_form_html('iplists', array(
			'entry' => array('ipl_c_text', 'has', array(), 'ipl_f_entry'),
			'family' => array('ipl_c_family', 'is', array('v4' => 'IPv4', 'v6' => 'IPv6'), 'ipl_f_family', 'select')),
			$efilter, array('list' => $eid), array(), array('anchor' => '#ipl-entries', 'id' => 'fbar-ipl-entries')) ?>
	</div>
	<?= gp_msg('ipl-entries') ?>
	<?php $own = function_exists('gp_feed_owner') && gp_feed_owner($eid) !== null; ?>
	<?php if ($own): ?><p class="g-note"><?= gp_icon('rss') ?><span><?= gp_e(gp_t('ipl_feed_owned')) ?></span></p>
	<?php elseif ($can_edit): ?>
	<form method="post" action="index.php?r=iplists" class="g-inline" data-ipl="entry-add">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($eid) ?>">
		<input class="g-inp gp-ltr" type="text" name="entry" maxlength="100" value="<?= gp_e(isset($entry_keep) && $entry_keep !== null ? (string)$entry_keep : '') ?>" placeholder="203.0.113.0/24" spellcheck="false" autocomplete="off" aria-label="<?= gp_e(gp_t('ipl_entry_add_label')) ?>">
		<button class="g-btn g-p" type="submit" name="do" value="entry_add"><?= gp_e(gp_t('ipl_entry_add')) ?></button><?= gp_tip('ipl_entry_add') ?>
	</form>
	<?php endif; ?>
	<?php if ($entries[0]): ?>
	<div class="g-tw"><table class="g-t"><thead><tr><th><?= gp_e(gp_t('ipl_c_text')) ?></th><th><?= gp_e(gp_t('ipl_c_expires')) ?></th><th><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th></tr></thead><tbody>
		<?php foreach ($entries[0] as $en): ?><tr><td class="gp-ltr g-wrap"><span class="gp-mono"><?= gp_e($en['text']) ?></span><span class="g-sub"><?= gp_e(gp_t('ipl_c_line') . ' ' . $en['line']) ?> · IPv<?= gp_e((string)$en['v']) ?></span></td>
			<td><?php if (!empty($en['exp'])): ?><span class="g-bd <?= (int)$en['exp'] <= time() ? 'g-warn' : '' ?>"><?= gp_e(gmdate('Y-m-d H:i', (int)$en['exp'])) ?> UTC<?= (int)$en['exp'] <= time() ? ' (' . gp_e(gp_t('ipl_expired_word')) . ')' : '' ?></span><?php else: ?><span class="g-mut">&mdash;</span><?php endif; ?></td>
			<td class="g-act"><?php if (!$own && $can_edit): ?><form method="post" action="index.php?r=iplists" data-confirm="<?= gp_e($rm_msg = sprintf(gp_t('ipl_entry_remove_confirm'), $en['text'], $ipl_list_name($eid))) ?>">
				<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($eid) ?>"><input type="hidden" name="entry" value="<?= gp_e($en['text']) ?>">
				<?= gp_sure('<button class="g-btn g-s g-danger" type="submit" name="do" value="entry_remove" aria-label="' . gp_e(gp_t('ipl_entry_remove') . ': ' . $en['text']) . '">' . gp_e(gp_t('ipl_entry_remove')) . '</button>', $rm_msg, gp_t('ipl_entry_remove'), 'g-btn g-s g-danger') ?></form><?php endif; ?></td></tr><?php endforeach; ?>
	</tbody></table></div>
	<?php elseif ($efilter): ?><p class="g-mut" data-ipl="entries-empty"><?= gp_e(gp_t('ipl_entries_no_match')) ?></p>
	<?php else: ?><p class="g-mut" data-ipl="entries-empty"><?= gp_e(gp_t('no_results')) ?></p>
	<?php endif; ?>
<?= gp_drawer_end() ?>
<?php endif; ?>
<script>
// The three parts as tabs. The address says which part (#ipl-feeds, #ipl-never; a feed panel is in feeds); a part that holds the message of
// the last action opens by itself.
(function () {
	var nav = document.querySelector('[data-ipl=parts]'), parts = document.querySelectorAll('[data-part]');
	if (!nav) { return; }
	var pick = function () {
		var h = location.hash, q = location.search;
		if (/[?&](new_feed|edit_feed)=/.test(q)) { return 'feeds'; }
		var t = h ? document.getElementById(h.slice(1)) : null, in_ = t ? t.closest('[data-part]') : null;   // a part, or something inside one (the message of the last action)
		if (in_) { return in_.getAttribute('data-part'); }
		if (h) { return 'lists'; }
		var m = document.querySelector('[data-part] .gp-msg, [data-part] .gp-flash');
		return m ? m.closest('[data-part]').getAttribute('data-part') : 'lists';
	};
	var show = function () {
		var on = pick();
		parts.forEach(function (p) { p.hidden = p.getAttribute('data-part') !== on; });
		nav.querySelectorAll('a').forEach(function (a) {
			if (a.getAttribute('href') === '#ipl-' + on) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); }
		});
	};
	window.addEventListener('hashchange', show);
	show();
})();
</script>
