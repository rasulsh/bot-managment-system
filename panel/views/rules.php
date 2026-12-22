<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Access rules (2026.11.46): filter chips, one card per rule with its plain sentence, the When / Then editor (a side panel on wide
// screens, below the list on narrow ones), "What this rule would catch" on demand, and the test box.
//
// Every UA, path and rule name here is operator or client data: all of it goes through gp_e(). The sentences are built in rules.php
// (gp_rule_sentence), which escapes every value. The form posts exactly the fields it always did (ua_op, ua_type, ua_values, path_*,
// country_*, asn_*, action, mode, ...): only the words and the layout changed.
$errors  = is_array($errors ?? null) ? $errors : array();
$details = is_array($details ?? null) ? $details : array();
$form    = is_array($draft ?? null) ? $draft : null;     // a rule being created or edited
$now     = time();
$rule_hits = (is_array($snapshot) && isset($snapshot['rules']) && is_array($snapshot['rules'])) ? $snapshot['rules'] : array();
$has_hits = is_array($snapshot) && isset($snapshot['rules']);
$err_text = function ($field) use ($errors, $details) {
	if (!isset($errors[$field])) { return ''; }
	// A per-field message first (rerr_<code>_<field>), then the shared one: "out_of_range" is one code for priority, expiry and pow bits,
	// and the shared text named only the pow bits (ui-audit F-7). The reason codes themselves are unchanged.
	$k = 'rerr_' . $errors[$field] . '_' . $field;
	$t = gp_t($k);
	if ($t === $k) { $k = 'rerr_' . $errors[$field]; $t = gp_t($k); }
	return ($t === $k ? $errors[$field] : $t) . (isset($details[$field]) ? ' (' . $details[$field] . ')' : '');
};
$show = in_array($_GET['show'] ?? '', array('active', 'test', 'quiet'), true) ? $_GET['show'] : 'all';
$chips = gp_rules_chip_counts($all, $rule_hits, $has_hits);
// A role that may only read (ui-audit UX-2): no "New rule", "View" instead of "Edit", and one line instead of Save in the editor.
$can_edit = gp_acl_allows($role ?? 'admin', 'rules', 'POST');
$qs_keep = $_GET; unset($qs_keep['r'], $qs_keep['show'], $qs_keep['edit'], $qs_keep['new'], $qs_keep['impact']);
// D7 (2026.11.54): ?sort= on the cards: priority (the order the guard applies them; the default), name, matches in 24 h (most first),
// last changed (newest first). The chips and the filter keep it.
$rsort = gp_sort_get(array('priority', 'name', 'hits', 'changed'));
?>

<?php
// NAV-5 / UX-10: editing (or creating, or viewing) a rule is a sub-page: a breadcrumb and an h1 that names the rule, its id in grey.
$new_btn = $can_edit ? gp_button(gp_t('rules_new'), $form === null ? 'primary' : 'secondary', array('href' => 'index.php?r=rules&new=1#rule-editor', 'icon' => 'bi-plus-lg', 'attrs' => array('data-rules' => 'new'))) : '';
if ($form !== null) {
	$rname = $form['id'] === '' ? '' : ((string)$form['name'] !== '' ? (string)$form['name'] : (string)$form['id']);
	$rtitle = $form['id'] === '' ? gp_t('rules_new') : sprintf(gp_t($can_edit ? 'rules_edit_title' : 'rules_view_title_n'), $rname);
	echo gp_page_header($rtitle, array('crumbs' => array(array(gp_t('rules_title'), 'index.php?r=rules'), array($rtitle, '')),
		'sub' => gp_t('rules_sub'), 'about' => gp_t('rules_precedence'), 'meta_html' => $form['id'] !== '' ? '<span class="gp-tech" data-rule-id>' . gp_e($form['id']) . '</span>' : '', 'actions_html' => $new_btn));
} else {
	echo gp_page_header(gp_t('rules_title'), array('sub' => gp_t('rules_sub'), 'about' => gp_t('rules_precedence'), 'actions_html' => $new_btn));
}
?>

<?php if ($state['state'] === 'invalid'): ?>
<div class="gp-note gp-note-strong alert alert-warning">
	<?= gp_e(gp_t('rules_file_invalid')) ?>
	<?php if ($state['rules'] || $state['dropped']): ?>
	<form method="post" action="index.php?r=rules" data-confirm="<?= gp_e(gp_t('rules_discard_confirm')) ?>" style="display:inline">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<button class="gp-btn gp-btn-danger gp-btn-sm btn btn-danger btn-sm" type="submit" name="do" value="discard_invalid">
			<?= gp_e(gp_t('rules_discard')) ?></button>
	</form>
	<?php endif; ?>
	<?= gp_msg('rules-file') ?>
</div>
<?php endif; ?>

<div class="gp-rules-layout<?= $form !== null ? ' gp-rules-editing' : '' ?>">
<div class="gp-rules-main">

<?php /* ------------------------------------------------------------ the filters, above the cards (FL-9) */ ?>
<?= gp_filter_form_html('rules', array(
	'action' => array('rules_flt_action', 'is', array('block', 'challenge', 'log'), 'rule_action', 'select'),
	'mode' => array('rules_flt_mode', 'is', array('enforce', 'monitor'), 'rule_mode', 'select'),
	'state' => array('rules_flt_state', 'is', array('active', 'disabled', 'expired'), 'flt_state', 'select'),
	'q' => array('rules_flt_q', 'has', array(), 'flt_q'),
	'cc' => array('geo_cc', 'is', array(GP_FILTER_NONE), 'flt_rule_cc'),
	'asn' => array('geo_asn', 'is', array(GP_FILTER_NONE), 'flt_rule_asn'),
	'ua' => array('logs_ua', 'has', array(), 'flt_ua')),
	// The chip row above the cards (All / Active / Test / Quiet) is kept by the filter form and its chips: it travels as ?show=.
	$filter, array_merge($show !== 'all' ? array('show' => $show) : array(), gp_sort_hidden($rsort)), array('cc', 'asn', 'ua')) ?>

<?php /* ------------------------------------------------------------ the rules, as cards */ ?>
<section class="gp-card card" id="rules-list" aria-label="<?= gp_e(gp_t('rules_list')) ?>">
	<div class="card-header"><div class="gp-card-title card-title">
		<span><?= gp_e(gp_t('rules_list')) ?> <span class="gp-card-sub"><?= gp_num(count($visible)) ?> / <?= gp_num(count($all)) ?></span></span>
	</div></div>
	<div class="card-body">
	<nav class="gp-rchips" aria-label="<?= gp_e(gp_t('rules_chips')) ?>" data-rules="chips">
		<?php foreach (array('all', 'active', 'test', 'quiet') as $ck): if ($ck === 'quiet' && !$has_hits) { continue; } ?>
		<a class="gp-rchip<?= $show === $ck ? ' gp-rchip-on' : '' ?>" href="index.php?<?= gp_e(http_build_query(array_merge(array('r' => 'rules'), $qs_keep, $ck === 'all' ? array() : array('show' => $ck)))) ?>"<?= $show === $ck ? ' aria-current="page"' : '' ?> data-chip="<?= gp_e($ck) ?>"><?= gp_e(gp_t('rules_chip_' . $ck)) ?> <span class="gp-rchip-n"><?= gp_num($chips[$ck]) ?></span></a>
		<?php endforeach; ?>
	</nav>
	<?= gp_msg('rules-list') ?>
	<?php
	$cards = array();
	foreach ($visible as $r) {
		if ($show === 'active' && gp_rules_chip_of($r) !== 'active') { continue; }
		if ($show === 'test' && gp_rules_chip_of($r) !== 'test') { continue; }
		if ($show === 'quiet' && !gp_rules_is_quiet($r, $rule_hits)) { continue; }
		$cards[] = $r;
	}
	$cards = gp_sort_rows($cards, array(
		'priority' => function ($r) { return is_int($r['priority']) ? $r['priority'] : (int)$r['priority']; },
		'name' => function ($r) { return (string)$r['name']; },
		'hits' => function ($r) use ($rule_hits) { return isset($rule_hits[$r['id']]['h24']) ? (int)$rule_hits[$r['id']]['h24'] : null; },
		'changed' => function ($r) { $t = max((int)($r['updated_at'] ?? 0), (int)($r['created_at'] ?? 0)); return $t > 0 ? $t : null; }), $rsort);
	?>
	<nav class="gp-rsort" aria-label="<?= gp_e(gp_t('rules_sort')) ?>" data-rules="sort"><span class="gp-help"><?= gp_e(gp_t('rules_sort')) ?>:</span>
		<?php foreach (array('priority' => false, 'name' => false, 'hits' => true, 'changed' => true) as $sk => $sdesc):
			$on = $rsort[0] === $sk || ($rsort[0] === '' && $sk === 'priority');
			$val = $sk === 'priority' ? '' : ($sdesc ? '-' : '') . $sk; ?>
		<a class="gp-rchip<?= $on ? ' gp-rchip-on' : '' ?>" href="<?= gp_e(gp_sort_href('rules', $val, '#rules-list')) ?>"<?= $on ? ' aria-current="true"' : '' ?> data-sort="<?= gp_e($sk) ?>"><?= gp_e(gp_t('rules_sort_' . $sk)) ?></a>
		<?php endforeach; ?>
	</nav>
	<?php if (!$cards): ?>
		<p class="gp-help" data-rules="empty"><?= gp_e(gp_t(!$all ? 'rules_empty' : ($filter || $show !== 'all' ? 'flt_no_match' : 'no_results'))) ?></p>
	<?php else: ?>
	<div class="gp-rcards">
	<?php foreach ($cards as $r):
		$h = isset($rule_hits[$r['id']]) && is_array($rule_hits[$r['id']]) ? $rule_hits[$r['id']] : array();
		$expired = ((int)$r['expires_at'] !== 0 && (int)$r['expires_at'] <= $now);
		$post = function ($do, $label, $extra = '', $confirm = '', $aria = '', $kind = 'gp-btn-ghost btn-outline-secondary') use ($r) {
			return '<form method="post" action="index.php?r=rules" class="gp-inline-form"' . ($confirm !== '' ? ' data-confirm="' . gp_e($confirm) . '"' : '') . '>'
				. '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '">'
				. '<input type="hidden" name="id" value="' . gp_e($r['id']) . '">' . $extra
				// P5 (UX-3, as TB-10 for IP lists): every row button is named for its rule ("Delete: Scripted clients"), not only "Delete".
				. '<button class="gp-btn ' . $kind . ' gp-btn-sm btn-sm btn" type="submit" name="do" value="' . gp_e($do) . '" aria-label="' . gp_e(($aria !== '' ? $aria : $label) . ': ' . ($r['name'] !== '' ? $r['name'] : $r['id'])) . '">' . gp_e($label) . '</button></form>';
		};
		$editing = ($form !== null && $form['id'] === $r['id']);
	?>
	<article class="gp-rcard<?= $editing ? ' gp-rcard-on' : '' ?><?= (!$r['enabled'] || $expired) ? ' gp-rcard-off' : '' ?>" data-rule="<?= gp_e($r['id']) ?>" data-chip="<?= gp_rules_chip_of($r) ?>">
		<div class="gp-rcard-head">
			<h2 class="gp-rcard-name" dir="auto"><?= gp_e($r['name'] !== '' ? $r['name'] : $r['id']) ?></h2>
			<span class="gp-badge <?= $r['mode'] === 'enforce' ? 'gp-badge-on' : 'gp-badge-warn' ?> badge" data-mode-pill="<?= gp_e($r['mode']) ?>"><?= gp_e(gp_t('rules_mode_' . $r['mode'])) ?></span>
			<?php if (!$r['enabled']): ?><span class="gp-badge gp-badge-off badge"><?= gp_e(gp_t('rules_card_off')) ?></span><?php elseif ($expired): ?><span class="gp-badge gp-badge-off badge"><?= gp_e(gp_t('rules_card_expired')) ?></span><?php endif; ?>
			<span class="gp-tech" title="id"><?= gp_e($r['id']) ?></span>
		</div>
		<p class="gp-rcard-sentence" data-rule-sentence><?= gp_rule_sentence($r) ?></p>
		<p class="gp-rcard-stats"><?php if ($has_hits): ?>
			<?= gp_e(gp_t('rules_card_24h')) ?> <b><?= gp_num((int)($h['h24'] ?? 0)) ?></b> · <?= gp_e(gp_t('rules_card_7d')) ?> <b><?= gp_num((int)($h['d7'] ?? 0)) ?></b>
			· <?= gp_e(gp_t('rules_card_last')) ?> <b><?= !empty($h['last']) ? gp_e(gp_age((int)$h['last'])) . ' ' . gp_e(gp_t('ago')) : gp_e(gp_t('rules_card_never')) ?></b>
			<?php else: ?><?= gp_e(gp_t('rules_card_nostats')) ?><?php endif; ?>
			<?php if ($r['expires_at']): ?> · <?= gp_e(gp_t('rules_f_expires')) ?> <span class="gp-mono"><?= gp_e(gmdate('Y-m-d', (int)$r['expires_at'])) ?> UTC</span><?php endif; ?></p>
		<div class="gp-rcard-actions">
			<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=rules&amp;edit=<?= gp_u($r['id']) ?>#rule-editor"><?= gp_e(gp_t($can_edit ? 'rules_edit' : 'rules_view')) ?></a>
			<?= $post('duplicate', gp_t('rules_duplicate')) ?>
			<?= $post('toggle', gp_t($r['enabled'] ? 'rules_disable' : 'rules_enable')) ?>
			<?= $post('delete', gp_t('rules_delete'), '', gp_t('rules_delete_confirm'), '', 'gp-btn-danger btn-outline-danger') ?>
			<span class="gp-rcard-order"><span class="gp-help"><?= gp_e(gp_t('rules_c_pri')) ?> <span class="gp-mono"><?= gp_e((string)$r['priority']) ?></span></span>
				<?= $post('move', "\u{2191}", '<input type="hidden" name="dir" value="up">', '', gp_t('rules_c_pri') . ' ' . "\u{2191}") ?>
				<?= $post('move', "\u{2193}", '<input type="hidden" name="dir" value="down">', '', gp_t('rules_c_pri') . ' ' . "\u{2193}") ?></span>
		</div>
	</article>
	<?php endforeach; ?>
	</div>
	<?php endif; ?>

		<form method="post" action="index.php?r=rules" style="margin-top:.5rem">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="starter"><?= gp_e(gp_t('rules_starter')) ?></button>
			<span class="gp-help"><?= gp_e(gp_t('rules_starter_help')) ?></span>
		</form>
	</div>
</section>

<?php /* ------------------------------------------------------------ test box */ ?>
<form method="get" action="index.php#rules-test" class="gp-card gp-form card" id="rules-test" aria-labelledby="rules-test-h">
	<input type="hidden" name="r" value="rules">
	<div class="card-header"><h2 class="gp-card-title card-title" id="rules-test-h"><?= gp_e(gp_t('tester_name')) ?></h2></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('rules_test_help')) ?></p>
	<?= gp_tester_links('rules') ?>
	<div class="gp-grid-2">
		<?php $f1 = gp_fid(); $f2 = gp_fid(); $f3 = gp_fid(); ?>
		<?= gp_field($f1, gp_t('rules_test_ua'), '<input id="' . gp_e($f1) . '" class="gp-input gp-ltr form-control" type="text" name="test_ua" value="' . gp_e($test_in['ua']) . '" spellcheck="false">') ?>
		<?= gp_field($f2, gp_t('rules_test_path'), '<input id="' . gp_e($f2) . '" class="gp-input gp-ltr form-control" type="text" name="test_path" value="' . gp_e($test_in['path']) . '" placeholder="/">') ?>
		<?= gp_field($f3, gp_t('rules_test_ip'), '<input id="' . gp_e($f3) . '" class="gp-input gp-ltr form-control" type="text" name="test_ip" value="' . gp_e($test_in['ip']) . '" placeholder="203.0.113.7">') ?>
	</div>
	<label class="gp-check"><input class="form-check-input" type="checkbox" name="test_verified" value="1"<?= $test_in['verified'] ? ' checked' : '' ?>>
		<span><?= gp_e(gp_t('rules_test_verified')) ?></span></label>
	<div class="gp-row-head"><?= gp_button(gp_t('rules_test_run'), 'secondary', array('name' => 'test', 'value' => '1')) ?></div>
	<?php if ($test !== null): ?>
	<div class="gp-note<?= $test['winner'] ? ' gp-note-strong' : '' ?> alert alert-secondary" role="status">
		<?php if ($test['ip'] !== ''): ?><div><?= gp_e(gp_t('rules_test_geo')) ?>: <code class="gp-mono"><?= $test['cc'] !== '' ? gp_flag_html($test['cc']) : gp_e(gp_t('geo_unknown')) ?></code>
			/ <code class="gp-mono"><?= gp_e($test['asn'] > 0 ? 'AS' . $test['asn'] : gp_t('geo_unknown')) ?></code></div><?php endif; ?>
		<?php if ($test['bot'] !== ''): ?><div><?= gp_e(gp_t('rules_test_bot')) ?>: <code class="gp-mono"><?= gp_e($test['bot']) ?></code></div><?php endif; ?>
		<?php if ($test['winner']): $w = $test['winner']; ?>
		<div><strong><?= gp_e(gp_t('rules_test_winner')) ?>:</strong> <bdi><?= gp_e($w['name']) ?></bdi> (<code class="gp-mono"><?= gp_e($w['id']) ?></code>)
			&rarr; <?= gp_e(gp_t('rules_act_' . $w['action'])) ?>,
			<?= gp_e(gp_t('rules_mode_' . $w['mode'])) ?></div>
		<div class="gp-help"><?= gp_e(gp_t($w['mode'] === 'monitor' ? 'rules_test_monitor' : 'rules_test_enforce')) ?></div>
		<?php else: ?>
		<div><?= gp_e(gp_t('rules_test_none')) ?></div>
		<?php endif; ?>
		<?php if (count($test['matches']) > 1 || $test['skipped']): ?>
		<div class="gp-help"><?= gp_e(gp_t('rules_test_also')) ?>:
			<?php foreach ($test['matches'] as $m): ?>
			<code class="gp-mono"><?= gp_e($m['id']) ?></code><?= in_array($m['id'], $test['skipped'], true) ? ' (' . gp_e(gp_t('rules_test_skipped')) . ')' : '' ?>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	</div>
</form>

</div>

<?php /* ------------------------------------------------------------ the editor */ ?>
<?php if ($form !== null): $is_new = ($form['id'] === '');
	$conds = array(
		'ua' => is_array($form['ua']) ? $form['ua'] : array('op' => 'include', 'type' => 'contains', 'values' => array()),
		'path' => is_array($form['path']) ? $form['path'] : array('op' => 'include', 'type' => 'prefix', 'values' => array()),
		'country' => is_array($form['country'] ?? null) ? $form['country'] : array('op' => 'include', 'type' => 'code', 'values' => array()),
		'asn' => is_array($form['asn'] ?? null) ? $form['asn'] : array('op' => 'include', 'type' => 'number', 'values' => array()),
	);
	$exp_date = ((int)$form['expires_at'] > 0) ? gmdate('Y-m-d', (int)$form['expires_at']) : '';
	$sel = function ($a, $b) { return $a === $b ? ' selected' : ''; };
	$chk = function ($a, $b) { return $a === $b ? ' checked' : ''; };
	$more_err = false;
	foreach (array('priority', 'expires_at', 'note', 'enabled', 'pow_bits', 'skip_verified_bots') as $mf) { if (isset($errors[$mf])) { $more_err = true; } }
	$any_cond = false;
	foreach ($conds as $c) { if (!empty($c['values'])) { $any_cond = true; } }
?>
<aside class="gp-rules-side" id="rule-editor" aria-label="<?= gp_e($rtitle) ?>">
<form method="post" action="index.php?r=rules<?= $is_new ? '' : '&amp;edit=' . gp_u($form['id']) ?>" class="gp-card gp-form gp-red card" novalidate data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="do" value="save">
	<input type="hidden" name="id" value="<?= gp_e($form['id']) ?>">
	<?php if ($form['id'] !== ''): ?><input type="hidden" name="base_updated_at" value="<?= gp_e((string)(int)(array_key_exists('base_updated_at', $form) && $form['base_updated_at'] !== null ? $form['base_updated_at'] : ($form['updated_at'] ?? 0))) ?>"><?php endif; ?>
	<?php if (!empty($ua_flow)): ?><input type="hidden" name="ua_token" value="1"><?php endif; ?>
	<div class="card-header"><h2 class="gp-card-title card-title" data-rules="editor-title"><span><?= gp_e($rtitle) ?><?php if (!$is_new): ?> <span class="gp-tech"><?= gp_e($form['id']) ?></span><?php endif; ?></span></h2></div>
	<div class="card-body">
	<?php if (!empty($ua_flow)): ?>
	<div class="gp-note alert alert-secondary" role="status" data-ua="intro"><?= gp_e(gp_t(!empty($ua_none) ? 'ua_intro_none' : 'ua_intro')) ?></div>
	<?php endif; ?>

	<?php if (isset($errors['_rule'])): ?><div class="gp-flash gp-flash-error alert alert-danger"><?= gp_e($err_text('_rule')) ?></div><?php endif; ?>
	<?php $fid = gp_fid(); ?>
	<?= gp_field($fid, gp_t('rules_f_name'), '<input id="' . gp_e($fid) . '" class="gp-input form-control" type="text" name="name" maxlength="80" dir="auto" value="' . gp_e($form['name']) . '">',
		array('tip' => 'rule_name', 'tech' => 'name', 'help' => gp_t('rules_h_name'), 'error' => $err_text('name'))) ?>
	<?php if ($any_cond): ?>
	<p class="gp-rsays" data-rules="says"><span class="gp-label form-label"><?= gp_e(gp_t('rules_ed_preview_sentence')) ?>:</span> <?= gp_rule_sentence($form) ?></p>
	<?php endif; ?>

	<fieldset class="gp-red-sec" data-rules="when">
		<legend class="gp-red-h"><?= gp_e(gp_t('rules_ed_when')) ?></legend>
		<p class="gp-help"><?= gp_e(gp_t('rules_ed_when_help')) ?></p>
		<?php foreach ($conds as $ck => $cv):
			$cerr = $err_text($ck);
			$empty = empty($cv['values']) && $cerr === '' && !($ck === 'ua' && !$any_cond);
			$vname = $ck . '_values';
			$ph = array('ua' => '', 'path' => '/wp-login.php', 'country' => 'IR, US', 'asn' => '13335, 15169')[$ck]; ?>
		<div class="gp-cond" data-cond="<?= gp_e($ck) ?>"<?= $empty ? ' data-cond-empty="1"' : '' ?>>
			<div class="gp-cond-head">
				<span class="gp-cond-field"><span class="gp-label form-label"><?= gp_e(gp_t('rules_ed_field')) ?>:</span> <b><?= gp_e(gp_t('rules_ed_f_' . $ck)) ?></b><?= gp_tip('rule_' . $ck, $ck) ?></span>
				<button type="button" class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-cond-remove hidden><?= gp_e(gp_t('rules_ed_remove')) ?></button>
			</div>
			<div class="gp-cond-row">
				<?php if ($ck === 'ua'): ?>
				<?php $gp_fid = gp_fid(); ob_start(); ?>
					<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="ua_type">
						<?php foreach (gv_rule_ua_types() as $t): ?>
						<option value="<?= gp_e($t) ?>"<?= $sel($cv['type'], $t) ?>><?= gp_e(gp_t('rules_ed_m_' . $t)) ?></option>
						<?php endforeach; ?>
					</select>
					<span class="gp-tech">ua_type</span>
				<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('rules_ed_match'), $gp_ctl) ?>
				<?php endif; ?>
				<?php $gp_fid = gp_fid(); ob_start(); ?>
					<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="<?= gp_e($ck) ?>_op">
						<option value="include"<?= $sel($cv['op'], 'include') ?>><?= gp_e($ck === 'path' ? gp_t('rules_ed_m_path') : ($ck === 'ua' ? gp_t('rules_op_include') : gp_t('rules_ed_m_include'))) ?></option>
						<option value="exclude"<?= $sel($cv['op'], 'exclude') ?>><?= gp_e($ck === 'path' ? gp_t('rules_ed_m_path_not') : ($ck === 'ua' ? gp_t('rules_op_exclude') : gp_t('rules_ed_m_exclude'))) ?></option>
					</select>
					<span class="gp-tech"><?= gp_e($ck) ?>_op</span>
				<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, $ck === 'ua' ? gp_t('rules_ed_op') : gp_t('rules_ed_match'), $gp_ctl) ?>
			</div>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<textarea id="<?= gp_e($gp_fid) ?>" class="gp-textarea gp-ltr form-control" name="<?= gp_e($vname) ?>" rows="<?= $ck === 'ua' ? 4 : 2 ?>" spellcheck="false"<?= $ph !== '' ? ' placeholder="' . gp_e($ph) . '"' : '' ?>><?= gp_e(implode("\n", $cv['values'])) ?></textarea>
				<span class="gp-help"><?= gp_e(gp_t(array('ua' => 'rules_h_ua_values', 'path' => 'rules_h_path_values', 'country' => 'rules_h_country', 'asn' => 'rules_h_asn')[$ck])) ?></span>
				<?php if ($ck === 'country' || $ck === 'asn'): ?><span class="gp-help"><strong><?= gp_e(gp_t('rules_h_geo_unknown')) ?></strong></span><?php endif; ?>
				<span class="gp-tech"><?= gp_e($vname) ?></span>
				<?php if ($cerr !== ''): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e($cerr) ?></span><?php endif; ?>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('rules_ed_values'), $gp_ctl) ?>
		</div>
		<?php endforeach; ?>
		<div class="gp-cond-add" data-cond-add hidden>
			<?php $gp_fid = gp_fid(); $gp_ctl = '<select id="' . gp_e($gp_fid) . '" class="gp-input form-select" data-cond-pick>';
			foreach ($conds as $ck => $cv) { $gp_ctl .= '<option value="' . gp_e($ck) . '">' . gp_e(gp_t('rules_ed_f_' . $ck)) . '</option>'; } ?>
			<?= gp_field($gp_fid, gp_t('rules_ed_add_which'), $gp_ctl . '</select>') ?>
			<button type="button" class="gp-btn gp-btn-ghost btn btn-outline-secondary" data-cond-add-btn><?= gp_e(gp_t('rules_ed_add')) ?></button>
		</div>
	</fieldset>

	<fieldset class="gp-red-sec" data-rules="then">
		<legend class="gp-red-h"><?= gp_e(gp_t('rules_ed_then')) ?></legend>
		<fieldset class="gp-choices">
			<legend class="gp-label form-label"><?= gp_e(gp_t('rules_ed_action')) ?><?= gp_tip('rule_action', 'action') ?></legend>
			<?php foreach (gv_rule_actions() as $a): if ($a === 'log' && $form['action'] !== 'log') { continue; } ?>
			<label class="gp-choice"><input type="radio" name="action" value="<?= gp_e($a) ?>"<?= $chk($form['action'], $a) ?>>
				<span class="gp-choice-t"><?= gp_e(gp_t('rules_ed_a_' . $a)) ?></span><span class="gp-choice-s"><?= gp_e(gp_t('rules_ed_a_' . $a . '_sub')) ?></span><span class="gp-tech"><?= gp_e($a) ?></span></label>
			<?php endforeach; ?>
			<?php if ($err_text('action') !== ''): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e($err_text('action')) ?></span><?php endif; ?>
		</fieldset>
		<fieldset class="gp-choices gp-choices-2">
			<legend class="gp-label form-label"><?= gp_e(gp_t('rules_ed_mode')) ?><?= gp_tip('rule_mode', 'mode') ?></legend>
			<?php foreach (array('monitor', 'enforce') as $m): ?>
			<label class="gp-choice"><input type="radio" name="mode" value="<?= gp_e($m) ?>"<?= $chk($form['mode'], $m) ?>>
				<span class="gp-choice-t"><?= gp_e(gp_t('rules_ed_m_' . $m)) ?></span><span class="gp-choice-s"><?= gp_e(gp_t('rules_ed_m_' . $m . '_sub')) ?></span><span class="gp-tech"><?= gp_e($m) ?></span></label>
			<?php endforeach; ?>
			<span class="gp-help"><?= gp_e(gp_t('rules_h_mode')) ?></span>
			<?php if ($err_text('mode') !== ''): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e($err_text('mode')) ?></span><?php endif; ?>
		</fieldset>
	</fieldset>

	<details class="gp-red-more"<?= $more_err ? ' open' : '' ?>>
		<summary><?= gp_e(gp_t('rules_ed_more')) ?></summary>
		<div class="gp-grid-2">
			<?php $f1 = gp_fid(); $f2 = gp_fid(); $f3 = gp_fid(); $f4 = gp_fid(); ?>
			<?= gp_field($f1, gp_t('rules_f_priority'), '<input id="' . gp_e($f1) . '" class="gp-input gp-ltr form-control" type="number" name="priority" min="1" max="100000" value="' . gp_e((string)$form['priority']) . '">',
				array('tip' => 'rule_priority', 'tech' => 'priority', 'help' => gp_t('rules_h_priority'), 'error' => $err_text('priority'))) ?>
			<?= gp_field($f2, gp_t('rules_f_expires'), '<input id="' . gp_e($f2) . '" class="gp-input gp-ltr form-control" type="date" name="expires_date" value="' . gp_e($exp_date) . '">',
				array('tip' => 'rule_expires', 'tech' => 'expires_at', 'help' => gp_t('rules_h_expires'), 'error' => $err_text('expires_at'))) ?>
			<?= gp_field($f3, gp_t('rules_f_pow'), '<input id="' . gp_e($f3) . '" class="gp-input gp-ltr form-control" type="number" name="pow_bits" min="0" max="22" value="' . gp_e((string)$form['pow_bits']) . '">',
				array('tip' => 'rule_pow', 'tech' => 'pow_bits', 'help' => gp_t('rules_h_pow'), 'error' => $err_text('pow_bits'))) ?>
			<?= gp_field($f4, gp_t('rules_f_note'), '<input id="' . gp_e($f4) . '" class="gp-input form-control" type="text" name="note" maxlength="300" dir="auto" value="' . gp_e($form['note']) . '">',
				array('tip' => 'rule_note', 'tech' => 'note')) ?>
			<div class="gp-field">
				<label class="gp-check"><input class="form-check-input" type="checkbox" name="skip_verified_bots" value="1"<?= $form['skip_verified_bots'] ? ' checked' : '' ?>>
					<span><?= gp_e(gp_t('rules_f_skip')) ?></span><?= gp_tip('rule_skip', 'skip_verified_bots') ?></label>
				<span class="gp-help"><?= gp_e(gp_t('rules_h_skip')) ?></span>
			</div>
			<div class="gp-field">
				<label class="gp-check"><input class="form-check-input" type="checkbox" name="enabled" value="1"<?= $form['enabled'] ? ' checked' : '' ?>>
					<span><?= gp_e(gp_t('rules_f_enabled')) ?></span><?= gp_tip('rule_enabled', 'enabled') ?></label>
			</div>
		</div>
	</details>

	<?php /* The warnings and the box that must be ticked stand right above Save, below the message that asks for them (the page scrolls to
	         that message). At the top of the form they were off screen, and "Save anyway" was refused again and again. */ ?>
	<?php if (!empty($warnings)): ?>
	<?= gp_msg('rule-editor') ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-rules="warnings">
		<strong><?= gp_e(gp_t('rules_warn_title')) ?></strong>
		<ul>
		<?php foreach ($warnings as $w): ?>
			<li><?= gp_e(gp_t('rwarn_' . $w[0])) ?><?= $w[1] !== '' ? ': ' . gp_e($w[1]) : '' ?></li>
		<?php endforeach; ?>
		</ul>
		<label class="gp-check"><input class="form-check-input" type="checkbox" name="ack" value="1">
			<span><?= gp_e(gp_t('rules_warn_ack')) ?></span></label>
	</div>
	<?php endif; ?>

	<?php if (!$can_edit): ?>
	<div class="gp-row-head"><p class="gp-readonly-note" data-readonly-note><?= gp_e(gp_t('readonly_note')) ?></p>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=rules"><?= gp_e(gp_t('close')) ?></a></div>
	<?php else: ?>
	<div class="gp-row-head">
		<button class="gp-btn gp-btn-primary btn btn-primary" type="submit"><?= gp_e(gp_t(!empty($warnings) ? 'rules_save_anyway' : 'save')) ?></button>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=rules"><?= gp_e(gp_t('cancel')) ?></a>
	</div>
	<?php endif; ?>
	<?= gp_msg('rule-editor') ?>

	<?php /* After Save in the form, so Enter in a field still saves (the first submit button is the default one) */ ?>
	<section class="gp-red-sec gp-rcatch" id="rule-catch" aria-label="<?= gp_e(gp_t('rules_catch')) ?>">
		<h3 class="gp-red-h"><?= gp_e(gp_t('rules_catch')) ?></h3>
	<?php if (!empty($ua_flow) && is_array($ua_preview ?? null)): $up = $ua_preview; ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="status" data-ua="preview">
		<strong><?= gp_e(gp_t('ua_preview')) ?></strong>: <span class="gp-mono gp-ltr"><?= gp_e($up['token']) ?></span>
		<dl class="gp-props">
			<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('ua_pv_24h')) ?></dt><dd class="gp-prop-val gp-mono" data-ua="n24"><?= gp_e(gp_num($up['requests24'])) ?></dd></div>
			<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('ua_pv_7d')) ?></dt><dd class="gp-prop-val gp-mono" data-ua="n7"><?= gp_e(gp_num($up['requests7'])) ?></dd></div>
			<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('ua_pv_ips')) ?></dt><dd class="gp-prop-val gp-mono"><?= gp_e(gp_num($up['ips7'])) ?></dd></div>
		</dl>
		<div class="gp-help"><?= gp_e(gp_t('ua_pv_top')) ?>:</div>
		<?php if (!$up['top']): ?><div class="gp-help"><?= gp_e(gp_t('ua_pv_none')) ?></div><?php else: ?>
		<ol class="gp-ua-top" data-ua="top"><?php foreach ($up['top'] as $t): ?>
			<li><span class="gp-mono gp-ltr gp-ident-ua"><?= gp_e($t[0] === '' ? '(empty)' : $t[0]) ?></span> <b><?= gp_e(gp_num($t[1])) ?></b><?= $t[2] ? ' <span class="gp-badge gp-badge-warn badge">' . gp_e(gp_t('ua_pv_browser')) . '</span>' : '' ?></li>
		<?php endforeach; ?></ol><?php endif; ?>
		<div class="gp-help"><?= gp_e(sprintf(gp_t($up['complete'] ? 'ua_pv_complete' : 'ua_pv_partial'), gp_num((int)round($up['scanned_bytes'] / 1048576)), $up['seconds'])) ?></div>
	</div>
	<?php elseif (!empty($ua_flow)): ?>
	<p class="gp-help"><?= gp_e(gp_t('ua_pv_help')) ?></p>
	<?php endif; ?>
	<?php if ($can_edit): // UX-10: ONE preview button; it previews what is in the form now, saved or not ?>
	<p class="gp-help"><button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="preview" data-rules="catch-button" formaction="index.php?r=rules<?= $is_new ? '' : '&amp;edit=' . gp_u($form['id']) ?>#rule-catch"><?= gp_e(gp_t('rules_catch_button')) ?></button> <?= gp_e(gp_t('rules_catch_help')) ?></p>
	<?php elseif (!is_array($impact ?? null) && !is_array($catch ?? null) && $draft !== null): ?>
	<p class="gp-help"><a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-rules="catch-button" href="index.php?<?= gp_e(preg_replace('/&?impact=1|#.*$/', '', (string)($_SERVER['QUERY_STRING'] ?? 'r=rules'))) ?>&amp;impact=1#rule-catch"><?= gp_e(gp_t('rules_catch_button')) ?></a> <?= gp_e(gp_t('rules_catch_help')) ?></p>
	<?php endif; ?>
	<?php if (is_array($catch ?? null)): $ca = $catch; ?>
	<div class="gp-rcatch-sum<?= $ca['browser_uas'] > 3 ? ' gp-rcatch-warn' : '' ?>" role="status" data-rules="catch">
		<dl class="gp-rcatch-nums">
			<div><dt><?= gp_e(gp_t('rules_catch_7d')) ?></dt><dd data-catch="n7"><?= gp_num($ca['requests7']) ?></dd><dd class="gp-help"><?= gp_num($ca['requests24']) ?> <?= gp_e(gp_t('rules_catch_24h')) ?></dd></div>
			<div><dt><?= gp_e(gp_t('rules_catch_ips')) ?></dt><dd data-catch="ips"><?= gp_num($ca['ips7']) ?></dd></div>
			<div><dt><?= gp_e(gp_t('rules_catch_browsers')) ?><?= gp_tip('rules_catch_browsers') ?></dt><dd data-catch="browsers"><?= gp_num($ca['browser_uas']) ?></dd></div>
		</dl>
		<?php if (!$ca['top']): ?><p class="gp-help"><?= gp_e(gp_t('rules_catch_none')) ?></p><?php else: ?>
		<div class="gp-label form-label"><?= gp_e(gp_t('rules_catch_top')) ?></div>
		<ol class="gp-ua-top" data-catch="top"><?php foreach ($ca['top'] as $t): ?>
			<li><span class="gp-mono gp-ltr gp-ident-ua"><?= gp_e($t[0] === '' ? gp_t('rules_s_empty') : $t[0]) ?></span> <b><?= gp_e(gp_num($t[1])) ?></b><?= $t[2] ? ' <span class="gp-badge gp-badge-warn badge">' . gp_e(gp_t('rules_catch_browser')) . '</span>' : '' ?></li>
		<?php endforeach; ?></ol><?php endif; ?>
		<?php if (!$ca['complete']): ?><p class="gp-help"><?= gp_e(gp_t('rules_catch_partial')) ?></p><?php endif; ?>
		<?php if ($ca['geo_none'] > 0): ?><p class="gp-help"><?= gp_e(sprintf(gp_t('rules_catch_geo'), gp_num($ca['geo_none']))) ?></p><?php endif; ?>
	</div>
	<?php endif; ?>
	<?php if (is_array($impact ?? null)): $im = $impact; $mt = $im['meta']; ?>
	<?php if (is_array($catch ?? null)): ?><details class="gp-rcatch-more"><summary><?= gp_e(gp_t('rules_impact')) ?></summary><?php endif; ?>
	<div class="gp-note<?= $im['danger'] ? ' gp-note-strong' : '' ?> alert alert-secondary" role="status"<?= $im['danger'] ? ' style="border-color:#c0392b"' : '' ?>>
		<strong><?= gp_e(gp_t('rules_impact')) ?></strong>
		<?php if ($im['danger']): ?>
		<div class="gp-text-bad" role="alert"><?= gp_e(gp_t('rules_impact_danger')) ?></div>
		<?php endif; ?>
		<div class="gp-help"><?= gp_e(gp_t('rules_impact_range')) ?>:
			<?= $mt['oldest'] > 0 ? gp_e(gp_num_raw(date('Y-m-d H:i', (int)$mt['oldest'])) . ' - ' . gp_num_raw(date('Y-m-d H:i', (int)$mt['newest']))) : '—' ?>
			(<?= gp_e(gp_num($im['scanned'])) ?> <?= gp_e(gp_t('rules_impact_rows')) ?>, <?= gp_e(gp_num($mt['files'])) ?> <?= gp_e(gp_t('rules_impact_files')) ?><?= $mt['capped'] ? ', ' . gp_e(gp_t('rules_impact_capped')) : '' ?>)</div>
		<?php if (!empty($im['geo'])): $gl = (int)$im['geo_logged']; $gk2 = (int)$im['geo_lookup']; $gn = (int)$im['geo_none']; ?>
		<div class="gp-help" role="status"><strong><?= gp_e(gp_t('rules_impact_geo')) ?>:</strong>
			<?php if ($im['scanned'] > 0 && $gl === 0 && $gk2 === 0): ?><?= gp_e(gp_t('rules_impact_geo_blind')) ?>
			<?php elseif ($gl === 0): ?><?= gp_e(gp_t('rules_impact_geo_nolog')) ?>
			<?php else: ?><?= gp_e(gp_t('rules_impact_geo_mixed')) ?><?php endif; ?>
			(<?= gp_e(gp_num($gl)) ?> <?= gp_e(gp_t('rules_impact_geo_logged')) ?>, <?= gp_e(gp_num($gk2)) ?> <?= gp_e(gp_t('rules_impact_geo_lookup')) ?>, <?= gp_e(gp_num($gn)) ?> <?= gp_e(gp_t('rules_impact_geo_none')) ?>)</div>
		<?php endif; ?>
		<dl class="gp-dl">
			<dt><?= gp_e(gp_t('rules_impact_requests')) ?></dt><dd class="gp-mono"><?= gp_e(gp_num($im['requests'])) ?></dd>
			<dt><?= gp_e(gp_t('rules_impact_ips')) ?></dt><dd class="gp-mono"><?= gp_e(gp_num($im['ips'])) ?></dd>
			<dt><?= gp_e(gp_t('rules_impact_devices')) ?></dt><dd class="gp-mono"><?= gp_e(gp_num($im['devices'])) ?></dd>
			<dt><?= gp_e(gp_t('rules_impact_tokened')) ?></dt><dd class="gp-mono"><?= gp_e(gp_num($im['tokened'])) ?></dd>
			<?php if (!empty($im['captcha'])): ?>
			<dt><strong><?= gp_e(gp_t('rules_impact_captcha')) ?></strong></dt><dd class="gp-mono" data-captcha-would="<?= gp_e((string)(int)$im['captcha_would']) ?>"><?= gp_e(gp_num($im['captcha_would'])) ?></dd>
			<?php endif; ?>
		</dl>
		<?php if ($im['paths']): ?>
		<div class="gp-help"><?= gp_e(gp_t('rules_impact_paths')) ?>:</div>
		<ul class="gp-mono gp-ltr">
			<?php foreach ($im['paths'] as $ip_path => $ip_n): ?><li><?= gp_e($ip_path) ?> &times; <?= gp_e(gp_num($ip_n)) ?></li><?php endforeach; ?>
		</ul>
		<?php elseif ($im['requests'] === 0 && !(!empty($im['geo']) && (int)$im['geo_logged'] === 0 && (int)$im['geo_lookup'] === 0)): ?><div class="gp-help"><?= gp_e(gp_t('rules_impact_none')) ?></div><?php endif; ?>
		<?php if (!empty($im['captcha'])): ?><div class="gp-help"><?= gp_e(gp_t('rules_impact_captcha_note')) ?></div><?php endif; ?>
		<div class="gp-help"><?= gp_e(gp_t('rules_impact_note')) ?></div>
	</div>
	<?php if (is_array($catch ?? null)): ?></details><?php endif; ?>
	<?php endif; ?>
	</section>
	</div>
</form>
</aside>
<script data-gp="rule-editor">
// "+ Add another condition": progressive enhancement. Without it every condition is shown and an empty one is ignored on save.
(function () {
	'use strict';
	var box = document.querySelector('[data-rules="when"]');
	if (!box) { return; }
	var add = box.querySelector('[data-cond-add]'), pick = box.querySelector('[data-cond-pick]');
	var conds = Array.prototype.slice.call(box.querySelectorAll('[data-cond]'));
	var sync = function () {
		var left = 0, shown = conds.filter(function (c) { return !c.hidden; }).length;
		Array.prototype.forEach.call(pick.options, function (o) {
			var c = box.querySelector('[data-cond="' + o.value + '"]');
			o.hidden = o.disabled = !c.hidden; if (c.hidden) { left++; }
		});
		var first = Array.prototype.filter.call(pick.options, function (o) { return !o.disabled; })[0];
		if (first) { pick.value = first.value; }
		add.hidden = left === 0;
		conds.forEach(function (c) { c.querySelector('[data-cond-remove]').hidden = shown < 2; });
	};
	conds.forEach(function (c) {
		if (c.hasAttribute('data-cond-empty')) { c.hidden = true; }
		c.querySelector('[data-cond-remove]').addEventListener('click', function () {
			c.querySelector('textarea').value = ''; c.hidden = true; sync(); add.querySelector('button').focus();
		});
	});
	add.querySelector('[data-cond-add-btn]').addEventListener('click', function () {
		var c = box.querySelector('[data-cond="' + pick.value + '"]');
		if (c) { c.hidden = false; sync(); c.querySelector('textarea').focus(); }
	});
	sync();
})();
</script>
<?php endif; ?>
</div>
