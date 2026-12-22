<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The Details panel of one Request log row (2026.11.54, ui-roadmap D5). It is no longer sent with the page: the Details button fetches it
// (?r=logs&row=<byte offset>&rid=<request id>&frag=1), and without JavaScript the same link opens it on a page of its own. The row is read
// again from the log by gp_logp_row(); the GET route and its permission are the Request log's own.
//
// In: $row (one log row with _out), $f (the row's day, for the quick actions' way back when $list_url is not known), $role,
// $list_url (the list the row was on, with its filter and position, or '').
// Everything below was written by the clients this system is fighting: every value goes through gp_e().
$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null;
$identity = (string)($row['dev'] ?? '') !== '' ? (string)$row['dev'] : (string)($row['ip'] ?? '');
?>
<section class="gp-log-sec gp-log-sec-wide" data-logs="detail-links">
	<h3 class="gp-log-sec-title"><?= gp_e(gp_t('logs_sec_links')) ?></h3>
	<div class="gp-quick-list">
		<?php if ($identity !== ''): ?>
		<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-logs="lookup" href="index.php?r=identity&amp;id=<?= gp_u($identity) ?>"><?= gp_e(gp_t('id_title')) ?></a>
		<?php endif; ?>
		<?php if (isset($row['ua']) && gp_acl_allows($role ?? '', 'rules', 'POST')): // UX-2: not for a role that may only read ?>
		<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-logs="quick-block" href="index.php?r=rules&amp;new=1&amp;qua=<?= gp_u($row['ua']) ?>"><?= gp_e(gp_t('rules_quick_block')) ?></a>
		<?php endif; ?>
	</div>
</section>
	<?php
	// Each section: title => list of log key => array(label, kind).
	// kinds: str (as is), int, float, bool, time, list, query. Only int and
	// float are formatted as numbers; ids such as rid stay strings even when
	// they happen to be digits. The raw log key is shown next to every label
	// so a value can be matched to the JSONL line (jq, grep) without guessing.
	$sections = array(
		array('logs_sec_request', 'gp-log-sec-wide', array(
			'ts'  => array(gp_t('logs_time'), 'time'),
			'm'   => array(gp_t('logs_method'), 'str'),
			'p'   => array(gp_t('logs_path'), 'str'),
			'q'   => array(gp_t('logs_query'), 'query'),
			'ua'  => array(gp_t('logs_ua'), 'str'),
			'ref' => array(gp_t('logs_referer'), 'str'),
			'sf'  => array(gp_t('logs_sec_fetch'), 'str'),
			'hc'  => array(gp_t('logs_headers'), 'int'),
			'nav' => array(gp_t('logs_nav'), 'bool'),
			'aj'  => array(gp_t('logs_ajax'), 'bool'),
			'uah' => array(gp_t('logs_uah'), 'str'),
		)),
		array('logs_sec_identity', '', array(
			'ip'   => array(gp_t('logs_ip'), 'str'),
			'dev'  => array(gp_t('logs_device'), 'str'),
			'tok'  => array(gp_field_name('tok'), 'fld:tok'),
			'bot'  => array(gp_t('logs_bot'), 'str'),
			'botv' => array(gp_field_name('botv'), 'fld:botv'),
			'hp'   => array(gp_t('id_honeypot'), 'bool'),
			'cc'   => array(gp_t('geo_cc'), 'str'),
			'asn'  => array(gp_t('geo_asn'), 'int'),
		)),
		array('logs_sec_score', '', array(
			'sc'  => array(gp_t('logs_sc'), 'int'),
			'esc' => array(gp_t('logs_esc'), 'int'),
			'rep' => array(gp_t('id_reputation'), 'int'),
			'ml'  => array(gp_t('id_ml'), 'int'),
			'clf' => array(gp_t('id_clf'), 'int'),
			'rs'  => array(gp_t('logs_reason'), 'list'),
			'act' => array(gp_field_name('act'), 'fld:act'),
			'sh'  => array(gp_field_name('sh'), 'fld:sh'),
			'hold' => array(gp_field_name('hold'), 'fld:hold'),
			'ovr' => array(gp_field_name('ovr'), 'fld:ovr'),
			'cap' => array(gp_field_name('cap'), 'fld:cap'),
			'tl'  => array(gp_field_name('tl'), 'fld:tl'),
		)),
		array('logs_sec_counters', '', array(
			'cd'  => array(gp_t('logs_c_cd'), 'int'),
			'cdh' => array(gp_t('logs_c_cdh'), 'int'),
			'cdd' => array(gp_t('logs_c_cdd'), 'int'),
			'ciu' => array(gp_t('logs_c_ciu'), 'int'),
			'ci'  => array(gp_t('logs_c_ci'), 'int'),
			'rd'  => array(gp_t('logs_c_rd'), 'bool'),
			'ms'  => array(gp_t('logs_c_ms'), 'float'),
			'v'   => array(gp_t('logs_c_v'), 'int'),
			'rid' => array(gp_t('logs_rid'), 'str'),
		)),
	);
	foreach ($sections as $sec):
		$present = array_intersect_key($sec[2], $row);
		if (!$present) { continue; } ?>
	<section class="gp-log-sec <?= $sec[1] ?>">
		<h3 class="gp-log-sec-title"><?= gp_e(gp_t($sec[0])) ?></h3>
		<dl class="gp-props">
		<?php foreach ($present as $key => $def):
			$value = $row[$key]; ?>
			<div class="gp-prop">
				<dt class="gp-prop-name"><?= gp_e($def[0]) ?>
					<code class="gp-prop-key" title="<?= gp_e(gp_t('logs_field_key')) ?>"><?= gp_e($key) ?></code></dt>
				<dd class="gp-prop-val">
				<?php switch ($def[1]):
					case 'bool': ?>
					<span class="gp-badge <?= ((int)$value) ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e(((int)$value) ? gp_t('yes') : gp_t('no')) ?></span>
					<?php break;
					case 'list':
						$items = is_array($value) ? array_values(array_filter($value, 'is_string')) : array();
						if (!$items) { echo '<span class="gp-prop-empty">—</span>'; }
						foreach ($items as $item): ?>
					<?= gp_reason_badge($item) ?>
						<?php endforeach;
						break;
					case 'query':
						echo gp_log_value(is_scalar($value) ? (string)$value : '');
						$pairs = is_scalar($value) ? gp_log_query_pairs((string)$value) : array();
						if ($pairs): ?>
					<table class="gp-params" aria-label="<?= gp_e(gp_t('logs_query_params')) ?>">
						<?php foreach ($pairs as $pair): ?>
						<tr><th scope="row"><?= gp_e($pair[0]) ?></th><td><?= gp_log_value($pair[1], 120) ?></td></tr>
						<?php endforeach; ?>
					</table>
						<?php endif;
						break;
					case 'time':  echo gp_log_value(date('Y-m-d H:i:s', (int)$value)); break;
					case 'int':   echo gp_log_value(gp_latin((int)$value)); break;
					case 'float': echo gp_log_value(gp_latin((float)$value, 2, true)); break;
					default:
						echo strncmp($def[1], 'fld:', 4) === 0 && is_scalar($value)
							? gp_log_value(gp_field_value_full(substr($def[1], 4), (string)$value))
							: gp_log_value(is_scalar($value) ? (string)$value : '');
				endswitch; ?>
				</dd>
			</div>
		<?php endforeach; ?>
		</dl>
	</section>
	<?php endforeach; ?>

	<?php // Back to the same list, and the message to the row itself (views/logs_rows.php draws it there: #msg-log-<row>).
		$qa_back = (($list_url ?? '') !== '' ? $list_url : gp_logs_qs($f)) . '#msg-log-' . (string)(int)($row['_id'] ?? $ix ?? $row['_s'] ?? 0); $qa_ip = gp_quick_actions_html((string)($row['ip'] ?? ''), $qa_back, $role ?? ''); $qa_dev = gp_quick_actions_html((string)($row['dev'] ?? ''), $qa_back, $role ?? '');
		$lb_ip = gp_label_actions_html((string)($row['ip'] ?? ''), $qa_back, $role ?? ''); $lb_dev = gp_label_actions_html((string)($row['dev'] ?? ''), $qa_back, $role ?? ''); ?>
	<?php if ($qa_ip !== '' || $qa_dev !== ''): ?>
	<section class="gp-log-sec gp-log-sec-wide">
		<h3 class="gp-log-sec-title"><?= gp_e(gp_t('ovr_quick_title')) ?></h3>
		<div class="gp-quick-list"><?= $qa_ip ?><?= $qa_dev ?></div>
	</section>
	<?php endif; ?>
	<?php $ua_btns = gp_ua_actions_html((string)($row['ua'] ?? ''), $role ?? ''); if ($ua_btns !== ''): ?>
	<section class="gp-log-sec gp-log-sec-wide" data-logs="ua-actions">
		<h3 class="gp-log-sec-title"><?= gp_e(gp_t('ua_title')) ?></h3>
		<div class="gp-quick-list"><?= $ua_btns ?></div>
	</section>
	<?php endif; ?>
	<?php if ($lb_ip !== '' || $lb_dev !== ''): ?>
	<section class="gp-log-sec gp-log-sec-wide" data-logs="label">
		<h3 class="gp-log-sec-title"><?= gp_e(gp_t('lbl_title')) ?></h3>
		<div class="gp-quick-list"><?= $lb_ip ?><?= $lb_dev ?></div>
	</section>
	<?php endif; ?>
	<section class="gp-log-sec">
		<h3 class="gp-log-sec-title"><?= gp_e(gp_t('logs_outcome')) ?></h3>
		<?php if ($out !== null): ?>
		<dl class="gp-props">
			<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('logs_status')) ?> <code class="gp-prop-key">st</code></dt>
				<dd class="gp-prop-val"><?= gp_log_value(isset($out['st']) ? gp_latin((int)$out['st']) : '') ?></dd></div>
			<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('logs_bytes')) ?> <code class="gp-prop-key">by</code></dt>
				<dd class="gp-prop-val"><?= gp_log_value(($out['by'] ?? null) === null ? '' : gp_latin((int)$out['by'])) ?></dd></div>
			<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('logs_duration')) ?> (ms) <code class="gp-prop-key">dur</code></dt>
				<dd class="gp-prop-val"><?= gp_log_value(($out['dur'] ?? null) === null ? '' : gp_latin((float)$out['dur'], 2, true)) ?></dd></div>
		</dl>
		<?php else: ?>
		<p class="gp-help"><?= gp_e(gp_t('logs_no_outcome')) ?></p>
		<?php endif; ?>
	</section>
