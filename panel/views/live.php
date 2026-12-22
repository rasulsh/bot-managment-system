<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Traffic > Live (2026.12.23): the statistics, the stream, the watch list and the fixed window. The route stays r=live. The page is a shell: everything on screen comes from index.php?r=live&poll=1 (JSON), polled by the script at the
// bottom. EVERY value that reaches the screen is a log field written by a client (User-Agent, path, query): the script puts it in
// with textContent and never as markup, and links only to same-site addresses.
$GLOBALS['gp_flags_used'] = true;                  // the flags are drawn by the script: the layout adds flags.css
$f = isset($req['filter']) && is_array($req['filter']) ? $req['filter'] : array();
$flt = gp_log_filter_fields();
$mode = (isset($req['mode']) && $req['mode'] === 'window') ? 'window' : 'live';
$minutes = isset($req['minutes']) ? (int)$req['minutes'] : 5;
$tz = date('T') . ' (UTC' . date('P') . ')';
$show = isset($req['show']) && is_array($req['show']) ? $req['show'] : array();
$can_quick = gp_acl_allows($role ?? '', 'overrides', 'POST');
$labels = array();
foreach (array('logs_time', 'logs_act', 'logs_request', 'logs_ip', 'logs_device', 'logs_score', 'logs_status', 'logs_reason', 'logs_method', 'logs_path', 'logs_ua',
	'geo_cc', 'geo_asn', 'logs_sc', 'logs_esc', 'id_reputation', 'id_ml', 'id_clf', 'id_botv', 'logs_token', 'logs_query', 'logs_referer', 'logs_bytes', 'logs_duration', 'logs_rid',
	'live_cls_allowed', 'live_cls_challenged', 'live_cls_captcha', 'live_cls_blocked', 'live_cls_ratelimited', 'live_cls_monitor', 'live_cls_crawler',
	'live_stat_req', 'live_stat_rate', 'live_stat_ips', 'live_stat_devs', 'live_stat_none', 'live_chart_title', 'live_chart_now', 'live_chart_secs', 'live_quiet', 'live_quiet_window', 'live_top_ip', 'live_top_dev', 'live_top_ua',
	'live_top_path', 'live_top_cc', 'live_top_hint', 'live_empty', 'live_waiting', 'live_state_live', 'live_state_paused', 'live_state_hover', 'live_state_hidden', 'live_state_done',
	'live_state_err', 'live_err_window', 'live_err_session', 'live_drawer_title', 'live_close', 'logs_detail', 'live_identity', 'live_open_logs', 'live_fields', 'live_quick', 'live_pause', 'live_resume',
	'live_label_how', 'live_watch_add', 'live_unwatch', 'live_watched', 'live_watch_none', 'live_watch', 'rsn_monitor_word', 'yes', 'no',
	'live_top_qs', 'live_skip_hit', 'logs_rq', 'logs_rq_none', 'flt_active', 'flt_remove', 'flt_is', 'flt_is_not', 'flt_contains', 'flt_not_contains', 'flt_regex', 'flt_present', 'flt_clear_all', 'live_empty_n', 'live_capped', 'live_show') as $k) { $labels[$k] = gp_t($k); }
// The chip labels of the filter fields (the chips are drawn by the script from the form, like the request).
$chip_labels = array_map(function ($d) { return gp_t($d[0]); }, $flt) + gp_qfilter_labels();
foreach (gp_log_range_defs() as $rk => $rd) { $chip_labels[$rk] = gp_t($rd[0]); }
$cfg = array(
	'tzOffset' => (int)date('Z'), 'labels' => $labels, 'canQuick' => $can_quick, 'csrf' => $can_quick ? gp_csrf_token() : '',
	'quick' => array_map(function ($k, $spec) { return array('key' => $k, 'label' => gp_t($spec[2])); }, array_keys(gp_quick_specs()), array_values(gp_quick_specs())),
	'flags' => array('names' => gp_country_names()),
	'canLabel' => gp_acl_allows($role ?? '', 'identity', 'POST'),
	'chipLabels' => $chip_labels, 'chipKinds' => array_map(function ($d) { return $d[1]; }, $flt) + array_map(function ($d) { return 'range'; }, gp_log_range_defs()),
	'rangeOps' => array_map(function ($d) { return $d[1]; }, gp_log_range_defs()), 'capBytes' => gp_bytes(GP_LIVE_INITIAL_BYTES),
	'canUa' => gp_ua_actions_allowed($role ?? ''),
	'uaText' => array('title' => gp_t('ua_title'), 'block' => gp_t('ua_block'), 'challenge' => gp_t('ua_challenge')),
	'labelText' => array('bot' => gp_t('lbl_is_bot'), 'human' => gp_t('lbl_is_human'), 'none' => gp_t('lbl_is_none'), 'btnBot' => gp_t('lbl_btn_bot'), 'btnHuman' => gp_t('lbl_btn_human'), 'btnClear' => gp_t('lbl_btn_clear'), 'title' => gp_t('lbl_title'), 'tip' => gp_t('lbl_help')),
	'quickWho' => array('ip' => gp_t('ovr_q_ip'), 'dev' => gp_t('ovr_q_dev'), 'custom' => gp_t('ovr_q_custom')),
	'fieldNames' => array('act' => gp_field_name('act'), 'tok' => gp_field_name('tok'), 'ovr' => gp_field_name('ovr'), 'botv' => gp_field_name('botv'), 'sh' => gp_field_name('sh'),
		'hold' => gp_field_name('hold'), 'cap' => gp_field_name('cap'), 'tl' => gp_field_name('tl')),
	'actNames' => (function () { $o = array(); foreach (array('allow', 'challenge', '403', '429', 'exempt', 'allow_bot', 'allow_preview', 'allow_override', '404_hp', 'token_issued', 'nonce_bad', 'nonce_replay', 'pow_bad', 'mint_limited') as $a) { $o[$a] = gp_field_value('act', $a); } return $o; })(),
	'valueNames' => array('tok' => gp_field_options('tok'), 'botv' => gp_field_options('botv'), 'sh' => gp_field_options('sh'), 'hold' => gp_field_options('hold'), 'cap' => gp_field_options('cap'),
		'ovr' => array('allow' => gp_field_value('ovr', 'allow'), 'deny' => gp_field_value('ovr', 'deny'), 'challenge' => gp_field_value('ovr', 'challenge'), 'captcha' => gp_field_value('ovr', 'captcha'))),
);
?>
<?php $skip_ips = gp_log_skip_ips(); ?>
<?php // The way back to the list, and to the groups, with the filters of this view.
$list_q = gp_filter_qs($f); ?>
<noscript><div class="g-note g-warn" role="status"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('live_needs_js')) ?> <a href="<?= gp_e(gp_logs_qs($f)) ?>"><?= gp_e(gp_t('live_newest_list')) ?></a></span></div></noscript>
<div class="g-stack g-lv">
<?php
// The filter bar (Round 8 P3): the time range and the fields most used are quick; the rest, the class toggles and the two refresh
// settings are under "More filters" (a drawer on a phone). The page's script reads the form, draws the chips and polls.
ob_start(); ?>
		<fieldset class="gp-field gp-fieldset" data-fbar-key="mode">
			<legend class="gp-label form-label"><?= gp_e(gp_t('live_mode')) ?><?= gp_tip('live_mode') ?></legend>
			<div class="gp-live-radios">
			<label class="gp-check"><input class="form-check-input" type="radio" name="mode" value="live" <?= $mode === 'live' ? 'checked' : '' ?>> <?= gp_e(gp_t('live_mode_live')) ?></label>
			<label class="gp-check"><input class="form-check-input" type="radio" name="mode" value="window" <?= $mode === 'window' ? 'checked' : '' ?>> <?= gp_e(gp_t('live_mode_window')) ?></label>
			</div>
		</fieldset>
		<div class="gp-field" data-live-when="live">
			<label class="gp-label form-label" for="live-minutes"><?= gp_e(gp_t('live_last')) ?><?= gp_tip('live_last') ?></label>
			<select class="gp-input form-select" id="live-minutes" name="minutes">
				<?php foreach (array(1, 5, 15, 60) as $m): ?><option value="<?= $m ?>" <?= $m === $minutes ? 'selected' : '' ?>><?= gp_e(gp_plural($m, 'minute')) ?></option><?php endforeach; ?>
			</select>
		</div>
		<div class="gp-field" data-live-when="window" hidden>
			<label class="gp-label form-label" for="live-start"><?= gp_e(gp_t('live_start')) ?><?= gp_tip('live_window') ?></label>
			<input class="gp-input gp-ltr form-control" type="datetime-local" id="live-start" name="start" value="<?= gp_e(!empty($req['start']) ? date('Y-m-d\TH:i', (int)$req['start']) : '') ?>">
			<label class="gp-label form-label" for="live-end"><?= gp_e(gp_t('live_end')) ?></label>
			<input class="gp-input gp-ltr form-control" type="datetime-local" id="live-end" name="end" value="<?= gp_e(!empty($req['end']) ? date('Y-m-d\TH:i', (int)$req['end']) : '') ?>">
			<span class="gp-help"><?= gp_e(gp_t('live_tz')) ?>: <span class="gp-mono gp-ltr"><?= gp_e($tz) ?></span></span>
			<span class="gp-help" data-live="gz-note"><?= gp_e(gp_t('live_gz_note')) ?> <a href="index.php?r=logs"><?= gp_e(gp_t('logs_title')) ?></a></span>
		</div>
		<?php foreach (gp_log_filter_quick() as $k) { echo gp_log_filter_field_html($k, $f, 'lf'); } ?>
		<?= gp_qfilter_fields_html($f, 'lf', 'qp') ?>
<?php
$quick_h = ob_get_clean();
$more_h = '';
$more_n = 0;
foreach (array_diff(array_keys($flt), gp_log_filter_quick()) as $k) { $more_h .= gp_log_filter_field_html($k, $f, 'lf'); if ($k === 'method') { $more_h .= gp_qfilter_fields_html($f, 'lf', 'qs'); } if (isset($f[$k])) { $more_n++; } }
if (isset($f['qs'])) { $more_n++; }
foreach (array_keys(gp_log_range_defs()) as $k) { if (isset($f[$k])) { $more_n++; } }
$more_h .= gp_log_range_fields_html($f, 'lf');
if ($show) { $more_n++; }
ob_start(); ?>
		<fieldset class="gp-field gp-fieldset" data-fbar-key="show">
			<legend class="gp-label form-label"><?= gp_e(gp_t('live_show')) ?><?= gp_tip('live_show') ?></legend>
			<div class="gp-live-toggles">
				<?php foreach (gp_live_classes() as $c): ?>
				<label class="gp-check gp-live-toggle"><input type="checkbox" data-live-show="<?= gp_e($c) ?>" <?= in_array($c, $show, true) ? 'checked' : '' ?>> <span class="gp-live-dot gp-lc-<?= gp_e($c) ?>" aria-hidden="true"></span><?= gp_e(gp_t('live_cls_' . $c)) ?></label>
				<?php endforeach; ?>
			</div>
		</fieldset>
<?php
$more_h .= ob_get_clean();
$mctx_l = gp_monitor_ctx(); $hide_l = !isset($req['hide']) || !empty($req['hide']);
$n_active = count(array_intersect(array_keys($f), array_merge(array_keys($flt), array('qs', 'qp'), array_keys(gp_log_range_defs())))) + ($show ? 1 : 0);
// 2026.11.57: the controls are ONE slim bar by default (the active filters as chips, Filters (N), Pause / Resume and View settings); the
// filter form, More filters and the saved filters open under it with Filters (N), remembered per browser. Without JavaScript nothing
// is collapsed (the page needs the script anyway). The refresh, the rows kept, the exclusions, the watch list, the export and Clear
// screen are in View settings: they change what this browser shows, not the filter.
?>
<section class="g-card g-list gp-live-ctl" id="live-ctl" data-live="ctl" role="region" aria-label="<?= gp_e(gp_t('live_ctl_label')) ?>">
	<div class="g-tools gp-live-slim">
		<h1><?= gp_e(gp_t('tr_title')) ?></h1>
		<div class="g-seg" role="group" aria-label="<?= gp_e(gp_t('tr_view')) ?>">
			<a href="<?= gp_e(gp_logs_qs($f)) ?>"><?= gp_e(gp_t('tr_requests')) ?></a>
			<a href="index.php?r=logs&amp;view=groups"><?= gp_e(gp_t('tr_groups')) ?></a>
		</div>
		<a class="g-btn g-live" href="<?= gp_e(gp_logs_qs($f)) ?>" role="button" aria-pressed="true" data-tr="live"><i aria-hidden="true"></i><?= gp_e(gp_t('tr_live')) ?></a>
		<span class="gp-badge gp-badge-off" id="live-state" role="status" aria-live="polite"></span>
		<div class="g-tools-end gp-live-slim-end">
			<button class="g-btn" type="button" id="live-pause" aria-pressed="false"><?= gp_e(gp_t('live_pause')) ?></button>
			<button class="g-btn gp-live-ftoggle" type="button" id="live-ctl-toggle" aria-expanded="true" aria-controls="live-ctl-panel"><?= gp_icon('sliders-horizontal') ?><span class="g-btn-t"><?= gp_e(gp_t('fbar_filters')) ?></span> <span class="gp-badge <?= $n_active ? 'gp-badge-info' : 'gp-badge-off' ?>" id="live-fn"><?= gp_e(gp_num($n_active)) ?></span></button>
			<details class="gp-live-menu" id="live-menu">
				<summary class="g-btn"><?= gp_e(gp_t('live_settings')) ?></summary>
				<div class="gp-live-menu-panel" role="group" aria-label="<?= gp_e(gp_t('live_settings')) ?>">
					<div class="gp-field">
						<label class="gp-label" for="live-interval"><?= gp_e(gp_t('live_interval')) ?><?= gp_tip('live_interval') ?></label>
						<select class="gp-input" id="live-interval" name="interval_s" form="live-form">
							<?php foreach (array(2, 5, 10, 30, 0) as $iv): ?><option value="<?= $iv ?>" <?= $iv === 5 ? 'selected' : '' ?>><?= gp_e(gp_t('live_int_' . $iv)) ?></option><?php endforeach; ?>
						</select>
					</div>
					<div class="gp-field">
						<label class="gp-label" for="live-keep"><?= gp_e(gp_t('live_keep')) ?><?= gp_tip('live_keep') ?></label>
						<select class="gp-input" id="live-keep" name="keep" form="live-form">
							<?php foreach (array(200, 500, 1000) as $k): ?><option value="<?= $k ?>"><?= gp_num($k) ?></option><?php endforeach; ?>
						</select>
					</div>
					<?php if ($mctx_l['select']): ?>
					<div class="gp-field" data-live="exclusions">
						<label class="gp-check"><input type="checkbox" id="live-x-chk" <?= $hide_l ? 'checked' : '' ?>> <span><?= gp_e(gp_t('mon_live_hide')) ?></span></label>
						<span class="gp-help" data-live="hidden-chip" role="status"><span id="live-hidden-n">0</span> <?= gp_e(gp_t('mon_live_hidden')) ?> <a href="index.php?r=settings#set-monitor"><?= gp_e(gp_t('mon_settings')) ?></a></span>
					</div>
					<?php endif; ?>
					<div class="gp-live-menu-acts">
						<span class="gp-live-act-i"><button class="g-btn g-s" type="button" id="live-export"><?= gp_e(gp_t('live_export')) ?></button><?= gp_tip('live_export') ?></span>
						<span class="gp-live-act-i"><button class="g-btn g-s" type="button" id="live-clear"><?= gp_e(gp_t('live_clear')) ?></button><?= gp_tip('live_clear') ?></span>
					</div>
					<p class="gp-help"><?= gp_docs_link('14-REASON-CODES.md', '', 'logs_reason_docs') ?></p>
				</div>
			</details>
		</div>
	</div>
	<div class="g-chips"><ul class="gp-chips gp-live-chips" id="live-chips" aria-label="<?= gp_e(gp_t('flt_active')) ?>" hidden></ul></div>
	<div class="gp-live-watchbar" id="live-watchbar"><span class="gp-label"><?= gp_e(gp_t('live_watch')) ?><?= gp_tip('live_watch') ?></span> <span id="live-watchlist"></span></div>
	<?php if ($skip_ips): ?><div class="g-notes"><p class="g-note" data-live="skip-ips"><?= gp_e(sprintf(gp_t('logs_skip_ips'), gp_num(count($skip_ips)))) ?> <a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a></p></div><?php endif; ?>
	<div class="gp-live-ctl-panel" id="live-ctl-panel">
<?php
echo gp_fbar_html(array('route' => 'live', 'id' => 'live-form', 'form_attr' => 'autocomplete="off"', 'hidden' => $mctx_l['select'] ? array('x' => $hide_l ? '1' : '0') : array(),
	'hidden_ids' => array('x' => 'live-x'), 'quick' => $quick_h, 'more' => $more_h, 'more_open' => $more_n > 0, 'more_n' => $more_n, 'n' => $n_active, 'drawer' => false,
	'chips_html' => '', 'clear' => 'index.php?r=live', 'clear_label' => gp_t('flt_clear_filters'), 'apply' => gp_t('live_apply'), 'apply_id' => 'live-apply'));
echo gp_sf_panel_html($user ?? '', $role ?? '', 'live', http_build_query(gp_filter_qs($f)));
?>
	</div>
</section>

<div class="g-card gp-live-strip" id="live-strip" aria-label="<?= gp_e(gp_t('live_chart_title')) ?>">
	<div class="gp-live-stats" id="live-stats"></div>
	<div class="gp-live-chart" id="live-chart"></div>
</div>

<div class="gp-live-main">
	<details class="g-card gp-live-top" id="live-top" data-live="top">
		<summary><span class="gp-card-title"><?= gp_e(gp_t('live_top_title')) ?></span> <span class="gp-help"><?= gp_e(gp_t('live_top_hint')) ?></span></summary>
		<div id="live-toplists" class="gp-live-toplists"></div>
	</details>
	<div class="g-card gp-live-table">
		<div class="gp-live-row gp-live-head" aria-hidden="true">
			<span><?= gp_th_time('logs_time') ?></span><span><?= gp_e(gp_t('logs_act')) ?></span><span><?= gp_e(gp_t('logs_request')) ?></span><span><?= gp_e(gp_t('logs_rq')) ?></span><span><?= gp_e(gp_t('logs_ip')) ?></span>
			<span><?= gp_e(gp_t('logs_device')) ?></span><span><?= gp_e(gp_t('logs_reason')) ?></span><span><?= gp_e(gp_t('logs_score')) ?></span><span title="<?= gp_e(gp_t('logs_status')) ?>"><?= gp_e(gp_t('live_col_status')) ?></span>
		</div>
		<div id="live-rows" class="gp-live-rows" role="log" aria-live="off" aria-label="<?= gp_e(gp_t('live_title')) ?>"></div>
		<p class="g-note" id="live-capped" data-live="capped" hidden><?= gp_e(sprintf(gp_t('live_capped'), gp_bytes(GP_LIVE_INITIAL_BYTES))) ?> <a href="index.php?r=logs"><?= gp_e(gp_t('logs_title')) ?></a></p>
		<p class="gp-help gp-live-empty" id="live-empty" aria-live="polite"><?= gp_e(gp_t('live_waiting')) ?></p>
	</div>
</div>

<aside class="gp-drawer" id="live-drawer" role="dialog" aria-modal="false" aria-labelledby="live-drawer-title" hidden>
	<div class="gp-drawer-head">
		<h2 id="live-drawer-title"><?= gp_e(gp_t('live_drawer_title')) ?></h2>
		<button type="button" class="g-ib" id="live-drawer-close" aria-label="<?= gp_e(gp_t('live_close')) ?>"><?= gp_icon('x') ?></button>
	</div>
	<div id="live-drawer-body" class="gp-drawer-body"></div>
</aside>

</div>

<script type="application/json" id="live-cfg"><?= json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script>
(function () {
	'use strict';
	var cfg = JSON.parse(document.getElementById('live-cfg').textContent);
	var L = cfg.labels; L.flagCfg = cfg.flags;
	var $ = function (id) { return document.getElementById(id); };
	var form = $('live-form'), rowsEl = $('live-rows'), emptyEl = $('live-empty'), stateEl = $('live-state');
	var CLASSES = ['allowed', 'challenged', 'captcha', 'blocked', 'ratelimited', 'monitor'];
	var st = { cursor: null, rows: [], byRid: {}, reasons: {}, timer: null, busy: false, gen: 0, userPaused: false, hover: false, hidden: document.hidden, done: false, err: false, watch: [], labels: {}, selected: null, lastPoll: 0 };

	// A country: the local flag (lazy, decorative) and the code as text; the name is the title. No flag file for the code = the text alone.
	function ccNode(code, cls) {
		var c = String(code || '').toLowerCase(), box = el('span', (cls || '') + ' gp-cc'), names = (L.flagCfg && L.flagCfg.names) || {};
		box.title = names[c] || String(code).toUpperCase();
		if (/^[a-z]{2}$/.test(c) && names[c]) { var f = el('span', 'gp-flag gp-flag-' + c); f.setAttribute('aria-hidden', 'true'); box.appendChild(f); box.appendChild(document.createTextNode(' ')); }
		box.appendChild(el('span', 'gp-cc-code', String(code).toUpperCase()));
		return box;
	}
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined && text !== null) { e.textContent = String(text); } return e; }
	function svgEl(tag, attrs) { var e = document.createElementNS('http://www.w3.org/2000/svg', tag); for (var k in attrs) { e.setAttribute(k, attrs[k]); } return e; }
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function sdate(ts) { return new Date((ts + cfg.tzOffset) * 1000); }          // the SERVER's wall clock, whatever the browser's zone is
	function hhmmss(ts) { var d = sdate(ts); return pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds()); }
	function sameSite(h) { return typeof h === 'string' && /^index\.php\?r=[a-z]+/.test(h); }

	// A path or query as people read it: the same rules as gp_url_show() in panel/ui.php (valid UTF-8 %XX runs decoded one character at
	// a time; invalid bytes, controls and bidirectional / invisible marks keep their %XX form). Text only: it goes in with textContent.
	function showOk(cp) {
		if (cp < 0x20 || (cp >= 0x7F && cp <= 0x9F)) { return false; }
		var bad = [[0x061C, 0x061C], [0x180E, 0x180E], [0x200B, 0x200B], [0x200E, 0x200F], [0x2028, 0x202E], [0x2060, 0x206F], [0xFEFF, 0xFEFF], [0xFFF9, 0xFFFB]];
		for (var i = 0; i < bad.length; i++) { if (cp >= bad[i][0] && cp <= bad[i][1]) { return false; } }
		return true;
	}
	function urlShow(str) {
		str = String(str === undefined || str === null ? '' : str);
		if (str.indexOf('%') < 0) { return str; }
		return str.replace(/(?:%[0-9A-Fa-f]{2})+/g, function (raw) {
			var n = raw.length / 3, b = [], out = '', i = 0, k;
			for (k = 0; k < n; k++) { b.push(parseInt(raw.substr(k * 3 + 1, 2), 16)); }
			while (i < n) {
				var c = b[i], len = c < 0x80 ? 1 : (c & 0xE0) === 0xC0 ? 2 : (c & 0xF0) === 0xE0 ? 3 : (c & 0xF8) === 0xF0 ? 4 : 0, cp = -1;
				if (len === 1) { cp = c; }
				else if (len > 1 && i + len <= n) {
					cp = c & (0xFF >> (len + 1));
					for (k = 1; k < len; k++) { if ((b[i + k] & 0xC0) !== 0x80) { cp = -1; break; } cp = (cp << 6) | (b[i + k] & 0x3F); }
					if (cp >= 0 && (cp < [0, 0, 0x80, 0x800, 0x10000][len] || cp > 0x10FFFF || (cp >= 0xD800 && cp <= 0xDFFF))) { cp = -1; }
				}
				if (cp < 0) { out += raw.substr(i * 3, 3); i++; continue; }
				if (!showOk(cp)) { out += raw.substr(i * 3, len * 3); i += len; continue; }
				out += String.fromCodePoint(cp); i += len;
			}
			return out;
		});
	}
	// The Route / query column: gp_route_query() in panel/ui.php. [main, rest, full], decoded text.
	function routeQuery(path, query) {
		var q = String(query || ''); if (q === '') { return ['', '', '']; }
		var full = urlShow(q), p = String(path || '');
		if (p === '/' || p === '/index.php') {
			var parts = q.split('&');
			for (var i = 0; i < parts.length; i++) {
				var kv = parts[i], eq = kv.indexOf('='), name = urlShow(eq < 0 ? kv : kv.slice(0, eq));
				if ((name === 'route' || name === '_route_') && eq >= 0 && kv.slice(eq + 1) !== '') {
					var rest = parts.slice(0, i).concat(parts.slice(i + 1)).filter(function (x) { return x !== ''; }).join('&');
					return [urlShow(kv.slice(eq + 1)), urlShow(rest), full];
				}
			}
		}
		// 2026.12.01: a _route_ that only repeats the path (a friendly shop URL) is left out, as gp_route_query() does.
		var kept = [], same = false;
		q.split('&').forEach(function (kv) {
			var eq = kv.indexOf('=');
			if (eq >= 0 && urlShow(kv.slice(0, eq)) === '_route_' && urlShow(kv.slice(eq + 1)).replace(/^\/+|\/+$/g, '') === urlShow(p).replace(/^\/+|\/+$/g, '')) { same = true; return; }
			if (kv !== '') { kept.push(kv); }
		});
		if (same) { var left = urlShow(kept.join('&')); return left === '' ? ['', '', ''] : [left, '', left]; }
		return [full, '', full];
	}
	function rqNode(r) {
		var v = routeQuery(r.p, r.q);
		if (v[2] === '') { var none = el('span', 'gp-live-rq gp-log-none', '—'); none.setAttribute('aria-label', L.logs_rq_none); return none; }
		var b = el('button', 'gp-rq gp-live-rq gp-ltr'); b.type = 'button'; b.setAttribute('data-gp-wrap', ''); b.title = v[2]; b.setAttribute('aria-label', v[2]); b.setAttribute('aria-expanded', 'false');
		b.appendChild(el('span', 'gp-rq-main', v[0]));
		if (v[1] !== '') { b.appendChild(document.createTextNode(' ')); b.appendChild(el('span', 'gp-rq-rest', v[1])); }
		return b;
	}

	// ---- the watch list (kept in this browser only)
	try { st.watch = JSON.parse(localStorage.getItem('gp_live_watch') || '[]').filter(function (x) { return typeof x === 'string' && /^[A-Za-z0-9._:-]{1,128}$/.test(x); }).slice(0, 20); } catch (e) { st.watch = []; }
	function saveWatch() { try { localStorage.setItem('gp_live_watch', JSON.stringify(st.watch)); } catch (e) { /* private window: the list lives until the page closes */ } }
	function renderWatch() {
		var box = $('live-watchlist'); box.textContent = '';
		if (!st.watch.length) { box.appendChild(el('span', 'gp-help', L.live_watch_none)); return; }
		st.watch.forEach(function (w) {
			var b = el('button', 'gp-chip gp-chip-btn', w); b.type = 'button'; b.title = L.live_unwatch;
			b.appendChild(el('span', 'gp-chip-x', ' ×'));
			b.addEventListener('click', function () { st.watch = st.watch.filter(function (x) { return x !== w; }); saveWatch(); renderWatch(); markWatched(); });
			box.appendChild(b);
		});
	}
	function isWatched(r) { return st.watch.indexOf(r.ip) >= 0 || (r.dev && st.watch.indexOf(r.dev) >= 0); }
	function markWatched() { st.rows.forEach(function (r) { r.w = isWatched(r) ? 1 : 0; if (r._el) { r._el.classList.toggle('gp-live-watched', !!r.w); } }); }

	// ---- the request (form -> query string)
	function showList() { var o = []; Array.prototype.forEach.call(form.querySelectorAll('[data-live-show]'), function (c) { if (c.checked) { o.push(c.getAttribute('data-live-show')); } }); return o; }
	function mode() { var m = form.querySelector('input[name=mode]:checked'); return m ? m.value : 'live'; }
	function queryParams(withCursor) {
		var p = new URLSearchParams();
		var fd = new FormData(form);
		fd.forEach(function (v, k) { if (k === 'interval_s' || k === 'keep' || k === 'r' || v === '' || !opNeeded(k, v)) { return; } p.append(k, v); });
		var sh = showList(); if (sh.length) { p.set('show', sh.join(',')); }
		if (st.watch.length) { p.set('watch', st.watch.join(',')); }
		if (withCursor && st.cursor) { p.set('cursor', st.cursor); }
		return p;
	}
	// An operator (<key>_op) travels only with a value in its field, and not when it is the default (the first choice): clean URLs.
	function opNeeded(k, v) {
		if (!/_op$/.test(k)) { return true; }
		var val = form.elements[k.slice(0, -3)], sel = form.elements[k];
		if (!val || String(val.value).trim() === '') { return false; }
		return !(sel && sel.options && sel.options.length && sel.options[0].value === v);
	}
	// The removable chips of the active filters, drawn from the form (what the request carries).
	function renderChips() {
		var box = $('live-chips'); box.textContent = ''; var n = 0, clears = [];
		var words = { has: L.flt_contains, is: L.flt_is, not: L.flt_not_contains, re: L.flt_regex };
		Object.keys(cfg.chipLabels).forEach(function (k) {
			var inp = form.elements[k], sel = form.elements[k + '_op'], name = k === 'qp' ? form.elements.qpn : null;
			var v = inp ? String(inp.value).trim() : '', nm = name ? String(name.value).trim() : '';
			if (v === '' && nm === '') { return; }
			var op = sel ? sel.value : 'is', kind = cfg.chipKinds[k] || 'has', not = op === 'not';
			var word = k === 'qs' || k === 'qp' ? (v === '' ? L.flt_present : words[op] || L.flt_contains)
				: kind === 'range' ? cfg.rangeOps[k] : kind === 'has' ? (not ? L.flt_not_contains : L.flt_contains) : (not ? L.flt_is_not : L.flt_is);
			var li = el('li', 'gp-chip' + (not ? ' gp-chip-not' : '')); li.setAttribute('data-chip', k);
			li.appendChild(el('span', 'gp-chip-k', cfg.chipLabels[k])); li.appendChild(document.createTextNode(' '));
			if (nm !== '') { li.appendChild(el('span', 'gp-chip-v gp-ltr', nm)); li.appendChild(document.createTextNode(' ')); }
			li.appendChild(el('span', 'gp-chip-op', word)); li.appendChild(document.createTextNode(' ')); li.appendChild(el('span', 'gp-chip-v gp-ltr', v));
			var x = el('button', 'gp-chip-x', '×'); x.type = 'button'; x.setAttribute('aria-label', L.flt_remove + ': ' + cfg.chipLabels[k]);
			var clear = function () { if (inp) { inp.value = ''; } if (name) { name.value = ''; } if (sel) { sel.selectedIndex = 0; } };
			clears.push(clear);
			x.addEventListener('click', function () { clear(); restart(); });
			li.appendChild(x); box.appendChild(li); n++;
		});
		// The class toggles are a filter too: one chip for the classes picked.
		var sh = showList();
		if (sh.length) {
			var li2 = el('li', 'gp-chip'); li2.setAttribute('data-chip', 'show');
			li2.appendChild(el('span', 'gp-chip-k', L.live_show)); li2.appendChild(document.createTextNode(' '));
			li2.appendChild(el('span', 'gp-chip-v', sh.map(clsWord).join(', ')));
			var x2 = el('button', 'gp-chip-x', '×'); x2.type = 'button'; x2.setAttribute('aria-label', L.flt_remove + ': ' + (L.live_show));
			var clearShow = function () { Array.prototype.forEach.call(form.querySelectorAll('[data-live-show]'), function (c) { c.checked = false; }); };
			clears.push(clearShow);
			x2.addEventListener('click', function () { clearShow(); restart(); });
			li2.appendChild(x2); box.appendChild(li2); n++;
		}
		if (n) {
			var all = el('li', 'gp-chip-clear'), b = el('button', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', L.flt_clear_all); b.type = 'button'; b.setAttribute('data-fbar-clear', '1');
			b.addEventListener('click', function () { clears.forEach(function (f) { f(); }); restart(); });
			all.appendChild(b); box.appendChild(all);
		}
		box.hidden = n === 0;
		var cnt = $('live-fn');
		if (cnt) { cnt.textContent = String(n); cnt.className = 'gp-badge badge ' + (n ? 'gp-badge-info' : 'gp-badge-off'); }
	}
	function keep() { return parseInt($('live-keep').value, 10) || 200; }
	function interval() { return parseInt($('live-interval').value, 10) || 0; }

	// ---- state line and scheduling
	function setState() {
		var t = st.err ? L.live_state_err : st.done ? L.live_state_done : st.userPaused || interval() === 0 ? L.live_state_paused : st.hidden ? L.live_state_hidden : st.hover ? L.live_state_hover : L.live_state_live;
		stateEl.textContent = t;
		$('live-pause').textContent = st.userPaused ? L.live_resume : L.live_pause;
		$('live-pause').setAttribute('aria-pressed', st.userPaused ? 'true' : 'false');
	}
	function running() { return !st.userPaused && interval() > 0 && !st.hidden && !st.hover && !st.done; }
	function schedule(ms) {
		clearTimeout(st.timer); st.timer = null; setState();
		if (!running()) { return; }
		st.timer = setTimeout(poll, ms === undefined ? interval() * 1000 : ms);
	}

	// ---- one poll
	function poll(force) {
		if (st.busy || (force !== true && !running())) { return; }
		st.busy = true; var gen = st.gen;
		fetch('index.php?r=live&poll=1&' + queryParams(true).toString(), { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
			.then(function (r) {
				// A login page (a redirect, or any answer that is not JSON) or a refused role means the session is gone: polling again
				// would never succeed, so it stops and says so (FL-7). A server error or a dropped connection is retried.
				var ct = r.headers.get('content-type') || '';
				if (r.redirected || r.status === 401 || r.status === 403 || (r.ok && ct.indexOf('json') < 0)) { var e = new Error('session'); e.session = true; throw e; }
				if (!r.ok) { throw new Error('http'); }
				return r.json();
			})
			.then(function (d) { if (gen !== st.gen) { return; } st.err = false; handle(d); })
			.catch(function (e) {
				if (gen !== st.gen) { return; }
				st.err = true;
				if (e && e.session) { st.done = true; clearTimeout(st.timer); st.timer = null; setState(); stateEl.textContent = L.live_err_session; emptyEl.hidden = false; emptyEl.textContent = L.live_err_session; emptyEl.classList.add('gp-note-strong'); emptyEl.setAttribute('role', 'alert'); return; }
				schedule(Math.max(5000, interval() * 1000));
			})
			.then(function () { st.busy = false; });
	}
	function handle(d) {
		if (!d || !d.ok) { st.err = false; stateEl.textContent = L.live_err_window; st.done = true; return; }
		st.cursor = d.cursor; st.lastPoll = d.now; st.scanned = (st.scanned || 0) + (d.scanned || 0); st.answered = true;
		var cap = $('live-capped'); if (cap && d.first) { cap.hidden = !d.capped; }
		st.hid = (st.hid || 0) + (d.hidden || 0);
		for (var lk in (d.labels || {})) { st.labels[lk] = d.labels[lk]; }
		var hn = $('live-hidden-n'); if (hn) { hn.textContent = String(st.hid); }
		for (var k in (d.reasons || {})) { st.reasons[k] = d.reasons[k]; }
		var oc = d.outcomes || {};
		for (var rid in oc) { var row = st.byRid[rid]; if (row) { row.st = oc[rid].st; row.by = oc[rid].by; row.dur = oc[rid].dur; if (row._el) { fillStatus(row); } } }
		var added = 0;
		(d.rows || []).forEach(function (r) {
			if (r.rid && st.byRid[r.rid]) { return; }
			if (oc[r.rid] && r.st === undefined) { r.st = oc[r.rid].st; }
			r.w = (r.w || isWatched(r)) ? 1 : 0;
			st.rows.push(r); if (r.rid) { st.byRid[r.rid] = r; } added++;
			var e = makeRow(r, !d.first); r._el = e; rowsEl.insertBefore(e, rowsEl.firstChild);
		});
		var max = keep();
		while (st.rows.length > max) { var old = st.rows.shift(); if (old.rid) { delete st.byRid[old.rid]; } if (old._el && old._el.parentNode) { old._el.parentNode.removeChild(old._el); } }
		if (d.done) { st.done = true; }
		emptyEl.hidden = st.rows.length > 0;
		// Nothing to show: say why. The address is not logged at all, or rows were read and none matched (how many), or nothing has
		// been written in this view yet (FL-7).
		if (!st.rows.length) {
			emptyEl.textContent = d.skip_hit ? L.live_skip_hit : st.scanned > 0 ? L.live_empty_n.replace('%s', String(st.scanned)) : L.live_empty;
			emptyEl.classList.toggle('gp-note-strong', !!d.skip_hit);
		}
		stats(); tops();
		schedule(d.more ? 50 : undefined);
	}

	// ---- the rows
	function badgeFor(code) {
		var i = st.reasons[code] || { name: code, label: code, explain: '', class: 'gp-badge-off', monitor: 0, href: '' };
		var b = el('span', 'gp-badge badge gp-reason ' + String(i['class']).replace(/[^a-z-]/g, ''));
		b.title = i.explain || '';
		if (i.href && sameSite(i.href)) { var a = el('a', 'gp-reason-link', i.name); a.href = i.href; a.addEventListener('click', function (ev) { ev.stopPropagation(); }); b.appendChild(a); } else { b.appendChild(document.createTextNode(i.name)); }
		if (i.monitor) { b.appendChild(document.createTextNode(' ')); b.appendChild(el('span', 'gp-reason-mon', L.rsn_monitor_word)); }
		b.appendChild(document.createTextNode(' ')); b.appendChild(el('code', 'gp-reason-code gp-ltr', code));
		return b;
	}
	function fillStatus(r) {
		var c = r._el.querySelector('.gp-live-st'); c.textContent = '';
		if (r.st !== undefined && r.st !== null) { c.appendChild(el('span', 'gp-badge badge ' + (r.st >= 500 ? 'gp-badge-bad' : r.st >= 400 ? 'gp-badge-warn' : r.st >= 300 ? 'gp-badge-info' : 'gp-badge-on'), r.st)); } else { c.textContent = '—'; }
	}
	function clsWord(c) { return L['live_cls_' + c] || c; }
	function makeRow(r, fresh) {
		var e = el('div', 'gp-live-row gp-live-r-' + r.cls + (r.w ? ' gp-live-watched' : '') + (fresh ? ' gp-live-new' : ''));
		// RA-12 (2026.11.54): a real button opens the details (keyboard, screen readers); it is the time, and a click anywhere else on the
		// row does the same for the mouse (DIRECTION: the whole row opens the panel, no button per row).
		var ob = el('button', 'gp-live-open gp-live-time gp-ltr', hhmmss(r.ts));
		e.appendChild(ob);
		var act = el('span', 'gp-live-act');
		var ab = el('span', 'gp-badge badge gp-live-b-' + r.cls);
		ab.appendChild(document.createTextNode(clsWord(r.cls) + ' ')); ab.appendChild(el('code', 'gp-reason-code', r.act));
		act.appendChild(ab); if (r.w) { act.appendChild(el('span', 'gp-badge badge gp-badge-info', L.live_watched)); }
		e.appendChild(act);
		var req = el('span', 'gp-live-req gp-ltr'); req.appendChild(el('span', 'gp-log-method', r.m || '')); req.appendChild(document.createTextNode(' ')); var pv = urlShow(r.p || ''), pe = el('span', 'gp-live-path', pv); if (pv !== (r.p || '')) { pe.title = r.p; } req.appendChild(pe); e.appendChild(req);
		e.appendChild(rqNode(r));
		var ip = el('span', 'gp-live-ip gp-ltr', r.ip || ''); if (r.cc) { ip.appendChild(document.createTextNode(' ')); ip.appendChild(ccNode(r.cc, 'gp-badge badge gp-badge-off')); } e.appendChild(ip);
		var dv = el('span', 'gp-live-dev gp-mono gp-ltr', r.dev ? String(r.dev).slice(0, 10) + (String(r.dev).length > 10 ? '…' : '') : '—');
		if (r.dev) { dv.title = String(r.dev); }        // TB-8: the full device id on hover (and in the drawer)
		e.appendChild(dv);
		// One reason in the row, the one a test-mode rule gave when there is one; "+N" says how many more the details list.
		var rs = el('span', 'gp-live-rs'), codes = (r.rs || []).filter(function (c) { return typeof c === 'string'; });
		var lead = codes.filter(function (c) { return st.reasons[c] && st.reasons[c].monitor; })[0] || codes[0];
		codes.forEach(function (c) { var bg = badgeFor(c); if (c !== lead) { bg.classList.add('gp-reason-rest'); } rs.appendChild(bg); });
		if (codes.length > 1) { var mr = el('span', 'gp-live-more', '+' + (codes.length - 1)); mr.title = codes.join(', '); rs.appendChild(mr); }
		e.appendChild(rs);
		e.appendChild(el('span', 'gp-live-score gp-num gp-ltr', (r.esc !== undefined ? r.esc : r.sc) + ''));
		e.appendChild(el('span', 'gp-live-st gp-num gp-ltr'));
		// Text selection inside a row does not open it.
		ob.type = 'button'; ob.setAttribute('aria-haspopup', 'dialog'); ob.setAttribute('aria-label', L.logs_detail + ': ' + hhmmss(r.ts) + ' ' + (r.m || '') + ' ' + urlShow(r.p || '').slice(0, 60) + ' ' + (r.ip || ''));
		r._el = e; r._btn = ob; fillStatus(r);
		var open = function () { openDrawer(r); };
		ob.addEventListener('click', function (ev) { ev.stopPropagation(); open(); });
		e.addEventListener('click', function (ev) { if (ev.target.closest && ev.target.closest('a, button, input, select')) { return; } var sel = window.getSelection ? String(window.getSelection()) : ''; if (sel) { return; } open(); });
		return e;
	}

	// ---- the header strip: numbers and the per-second chart (inline SVG)
	function stats() {
		var n = st.rows.length, cnt = {}, ips = {}, devs = {}, lo = Infinity, hi = 0;
		CLASSES.forEach(function (c) { cnt[c] = 0; });
		st.rows.forEach(function (r) { cnt[r.cls] = (cnt[r.cls] || 0) + 1; ips[r.ip] = 1; if (r.dev) { devs[r.dev] = 1; } if (r.ts < lo) { lo = r.ts; } if (r.ts > hi) { hi = r.ts; } });
		var span = Math.max(1, mode() === 'window' ? (hi - lo) : Math.min(60, Math.max(1, (st.lastPoll || hi) - (lo === Infinity ? hi : lo))));
		var recent = 0, now = mode() === 'window' ? hi : (st.lastPoll || hi);
		st.rows.forEach(function (r) { if (r.ts > now - 60) { recent++; } });
		var rate = mode() === 'window' ? (n / span) : (recent / Math.min(60, Math.max(1, span)));
		var box = $('live-stats'); box.textContent = '';
		var add = function (label, val, cls) { var s = el('div', 'gp-live-stat' + (cls ? ' ' + cls : '')); s.appendChild(el('div', 'gp-live-stat-v gp-ltr', val)); s.appendChild(el('div', 'gp-live-stat-k', label)); box.appendChild(s); };
		add(L.live_stat_req, n);
		add(L.live_stat_rate, rate.toFixed(rate < 10 ? 1 : 0));
		CLASSES.forEach(function (c) { add(clsWord(c), cnt[c], 'gp-live-c-' + c); });
		add(L.live_stat_ips, Object.keys(ips).length); add(L.live_stat_devs, Object.keys(devs).length);
		chart(now, lo === Infinity ? now : lo, mode() === 'window');
	}
	function chart(now, lo, win) {
		var box = $('live-chart'); box.textContent = '';
		var bins = 60, t0 = win ? lo : now - 59, bw = win ? Math.max(1, ((now - lo) / bins)) : 1;
		var data = []; for (var i = 0; i < bins; i++) { data.push({ t: 0 }); }
		st.rows.forEach(function (r) { var i = Math.floor((r.ts - t0) / bw); if (i >= 0 && i < bins) { data[i].t++; data[i][r.cls] = (data[i][r.cls] || 0) + 1; } });
		// Nothing in the period: say so instead of an empty axis.
		if (!data.some(function (d) { return d.t > 0; })) { box.appendChild(el('p', 'gp-live-quiet', win ? L.live_quiet_window : L.live_quiet)); return; }
		var max = 1; data.forEach(function (d) { if (d.t > max) { max = d.t; } });
		var W = Math.max(300, box.clientWidth || 600), H = 48, pw = W / bins;
		var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + (H + 14), width: W, height: H + 14, role: 'img', 'class': 'gp-live-svg' });
		svg.setAttribute('aria-label', L.live_chart_title + ': max ' + max);
		var tt = svgEl('title', {}); tt.textContent = L.live_chart_title + ' (max ' + max + ')'; svg.appendChild(tt);
		data.forEach(function (d, i) {
			var y = H;
			CLASSES.forEach(function (c) { var v = d[c] || 0; if (!v) { return; } var h = Math.max(1, v / max * H); y -= h; svg.appendChild(svgEl('rect', { x: i * pw + 0.5, y: y, width: Math.max(1, pw - 1), height: h, 'class': 'gp-lb gp-lb-' + c })); });
		});
		svg.appendChild(svgEl('line', { x1: 0, y1: H + 0.5, x2: W, y2: H + 0.5, 'class': 'gp-lb-axis' }));
		var t1 = svgEl('text', { x: 2, y: H + 12, 'class': 'gp-lb-txt' }); t1.textContent = win ? hhmmss(lo) : '-60 ' + L.live_chart_secs; svg.appendChild(t1);
		var t2 = svgEl('text', { x: W - 2, y: H + 12, 'text-anchor': 'end', 'class': 'gp-lb-txt' }); t2.textContent = win ? hhmmss(now) : L.live_chart_now; svg.appendChild(t2);
		var t3 = svgEl('text', { x: W - 2, y: 9, 'text-anchor': 'end', 'class': 'gp-lb-txt' }); t3.textContent = max + ' / ' + (win ? Math.round(bw) + ' s' : '1 s'); svg.appendChild(t3);
		box.appendChild(svg);
		var lg = el('div', 'gp-live-legend');
		CLASSES.forEach(function (c) { var s = el('span', 'gp-live-legend-i'); s.appendChild(el('span', 'gp-live-dot gp-lc-' + c)); s.appendChild(document.createTextNode(clsWord(c))); lg.appendChild(s); });
		box.appendChild(lg);
	}

	// ---- "top right now": each entry adds a filter
	function tops() {
		var defs = [['ip', 'live_top_ip', 'ip'], ['dev', 'live_top_dev', 'dev'], ['ua', 'live_top_ua', 'ua'], ['path', 'live_top_path', 'p'], ['qs', 'live_top_qs', 'q'], ['cc', 'live_top_cc', 'cc']];
		var box = $('live-toplists'); box.textContent = '';
		defs.forEach(function (d) {
			var m = {}; st.rows.forEach(function (r) { var v = r[d[2]]; if (v !== undefined && v !== null && v !== '') { m[v] = (m[v] || 0) + 1; } });
			var arr = Object.keys(m).map(function (k) { return [k, m[k]]; }).sort(function (a, b) { return b[1] - a[1]; }).slice(0, 5);
			var sec = el('div', 'gp-live-top-sec'); sec.appendChild(el('div', 'gp-label form-label', L[d[1]]));
			arr.forEach(function (x) {
				var b = el('button', 'gp-live-top-i', ''); b.type = 'button';
				b.appendChild(d[0] === 'cc' ? ccNode(x[0], 'gp-live-top-v gp-mono gp-ltr') : el('span', 'gp-live-top-v gp-mono gp-ltr', String(x[0]).slice(0, 60))); b.appendChild(el('span', 'gp-live-top-n', x[1]));
				b.title = String(x[0]); b.addEventListener('click', function () { addFilter(d[0], x[0]); });
				sec.appendChild(b);
			});
			if (!arr.length) { sec.appendChild(el('span', 'gp-help', L.live_stat_none)); }
			box.appendChild(sec);
		});
	}
	function addFilter(key, value) {
		var input = form.elements[key]; if (!input) { return; }
		var opSel = form.elements[key + '_op']; if (opSel) { opSel.value = 'is'; }
		if (key === 'ua' || key === 'path' || key === 'qs') { input.value = value; }
		else { var have = input.value.split(',').map(function (s) { return s.trim(); }).filter(Boolean); if (have.indexOf(String(value)) < 0) { have.push(String(value)); } input.value = have.join(','); }
		var det = input.closest('details'); if (det) { det.open = true; }
		restart();
	}

	// ---- the details drawer, quick actions, watch
	var FIELD_ORDER = ['ts', 'rid', 'ip', 'dev', 'm', 'p', 'q', 'ua', 'act', 'sh', 'hold', 'ovr', 'tok', 'tl', 'sc', 'esc', 'rep', 'ml', 'clf', 'botv', 'bot', 'cc', 'asn', 'cap', 'ct', 'hs', 'hf', 'gate', 'nav', 'aj', 'hc', 'sf', 'al', 'ref', 'cd', 'cdh', 'cdd', 'ciu', 'ci', 'rd', 'hp', 'st', 'by', 'dur', 'ms', 'v', 'uah'];
	var NAMES = { ts: L.logs_time, ip: L.logs_ip, dev: L.logs_device, m: L.logs_method, p: L.logs_path, q: L.logs_query, ua: L.logs_ua, sc: L.logs_sc, esc: L.logs_esc, rep: L.id_reputation, ml: L.id_ml, clf: L.id_clf, cc: L.geo_cc, asn: L.geo_asn, ref: L.logs_referer, st: L.logs_status, by: L.logs_bytes, dur: L.logs_duration + ' (ms)', rid: L.logs_rid };
	function fieldName(k) { return cfg.fieldNames[k] || NAMES[k] || k; }
	function fieldValue(k, v) {
		if (k === 'ts') { var d = sdate(v); return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()) + ' ' + hhmmss(v); }
		if (k === 'act') { var a = cfg.actNames[v]; return a ? a + ' (' + v + ')' : String(v); }
		var vn = cfg.valueNames[k]; if (vn && vn[v] !== undefined) { return vn[v] + ' (' + v + ')'; }
		if (v === true) { return L.yes; } if (v === false) { return L.no; }
		return String(v);
	}
	function backUrl() { var q = 'index.php?r=live&' + queryParams(false).toString(); return q.length <= 590 ? q : 'index.php?r=live'; }
	// Operator labelling: the current label (from the poll) and the buttons; a form post to the Identity route, like the quick actions.
	function labelForm(identity, who) {
		var T = cfg.labelText, cur = st.labels[identity];
		var f = el('form', 'gp-quick gp-label-form'); f.method = 'post'; f.action = 'index.php?r=identity'; f.setAttribute('data-label-form', identity);
		[['csrf', cfg.csrf], ['identity', identity], ['back', backUrl()]].forEach(function (p) { var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i); });
		var w = el('span', 'gp-quick-who gp-ltr'); w.appendChild(el('b', '', who + ' ')); w.appendChild(el('span', 'gp-mono', identity)); f.appendChild(w); f.appendChild(document.createTextNode(' '));
		f.appendChild(el('span', 'gp-badge badge ' + (cur === 1 ? 'gp-badge-bad' : cur === 0 ? 'gp-badge-on' : 'gp-badge-off'), cur === 1 ? T.bot : cur === 0 ? T.human : T.none)); f.appendChild(document.createTextNode(' '));
		[[1, 'bot', T.btnBot], [0, 'human', T.btnHuman]].forEach(function (x) { if (cur !== x[0]) { var b = el('button', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', x[2]); b.type = 'submit'; b.name = 'label'; b.value = x[1]; f.appendChild(b); f.appendChild(document.createTextNode(' ')); } });
		if (cur === 0 || cur === 1) { var c = el('button', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', T.btnClear); c.type = 'submit'; c.name = 'label'; c.value = 'clear'; f.appendChild(c); }
		return f;
	}
	function quickForm(identity, who) {
		var f = el('form', 'gp-quick'); f.method = 'post'; f.action = 'index.php?r=overrides';
		[['csrf', cfg.csrf], ['identity', identity], ['from', 'quick'], ['back', backUrl()]].forEach(function (p) { var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i); });
		var w = el('span', 'gp-quick-who gp-ltr'); w.appendChild(el('b', '', who + ' ')); w.appendChild(el('span', 'gp-mono', identity)); f.appendChild(w);
		cfg.quick.forEach(function (q) { var b = el('button', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', q.label); b.type = 'submit'; b.name = 'quick'; b.value = q.key; f.appendChild(b); });
		var c = el('a', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', cfg.quickWho.custom); c.href = 'index.php?r=overrides&new=' + encodeURIComponent(identity) + '#override-add'; f.appendChild(c);
		return f;
	}
	function openDrawer(r) {
		st.selected = r; var body = $('live-drawer-body'); body.textContent = '';
		var head = el('div', 'gp-live-d-head'); head.appendChild(el('span', 'gp-badge badge gp-live-b-' + r.cls, clsWord(r.cls))); head.appendChild(el('code', 'gp-reason-code', r.act)); body.appendChild(head);
		if ((r.rs || []).length) { var rs = el('div', 'gp-live-d-rs'); r.rs.forEach(function (c) { if (typeof c === 'string') { rs.appendChild(badgeFor(c)); } }); body.appendChild(rs); }
		var ids = el('div', 'gp-live-d-links');
		[[r.dev, 'dev'], [r.ip, 'ip']].forEach(function (x) {
			if (!x[0]) { return; }
			var a = el('a', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', L.live_identity + ': ' + String(x[0]).slice(0, 24)); a.href = 'index.php?r=identity&id=' + encodeURIComponent(x[0]); ids.appendChild(a);
			var w = st.watch.indexOf(x[0]) >= 0, b = el('button', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', (w ? L.live_unwatch : L.live_watch_add) + ' ' + String(x[0]).slice(0, 16)); b.type = 'button';
			b.addEventListener('click', function () { if (w) { st.watch = st.watch.filter(function (y) { return y !== x[0]; }); } else if (st.watch.length < 20) { st.watch.push(x[0]); } saveWatch(); renderWatch(); markWatched(); openDrawer(r); });
			ids.appendChild(b);
		});
		var lg = el('a', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', L.live_open_logs); lg.href = 'index.php?r=logs' + (r.ip ? '&ip=' + encodeURIComponent(r.ip) : ''); ids.appendChild(lg);
		body.appendChild(ids);
		if (cfg.canUa && r.ua) {
			body.appendChild(el('h3', 'gp-log-sec-title', cfg.uaText.title));
			var uaw = el('div', 'gp-quick-list gp-ua-actions'); uaw.setAttribute('data-ua-actions', '1');
			['block', 'challenge'].forEach(function (k) { var a = el('a', 'gp-btn btn gp-btn-ghost btn-outline-secondary gp-btn-sm btn-sm', cfg.uaText[k]); a.href = 'index.php?r=rules&new=1&uaft=' + encodeURIComponent(String(r.ua).slice(0, 300)) + '&uact=' + k; a.setAttribute('data-ua-action', k); uaw.appendChild(a); uaw.appendChild(document.createTextNode(' ')); });
			body.appendChild(uaw);
		}
		if (cfg.canLabel) { body.appendChild(el('h3', 'gp-log-sec-title', cfg.labelText.title)); if (r.ip) { body.appendChild(labelForm(r.ip, cfg.quickWho.ip)); } if (r.dev) { body.appendChild(labelForm(r.dev, cfg.quickWho.dev)); } var how = el('details', 'g-more'); how.appendChild(el('summary', '', L.live_label_how)); how.appendChild(el('p', 'gp-help', cfg.labelText.tip)); body.appendChild(how); }
		if (cfg.canQuick) { body.appendChild(el('h3', 'gp-log-sec-title', L.live_quick)); if (r.ip) { body.appendChild(quickForm(r.ip, cfg.quickWho.ip)); } if (r.dev) { body.appendChild(quickForm(r.dev, cfg.quickWho.dev)); } }
		body.appendChild(el('h3', 'gp-log-sec-title', L.live_fields));
		var dl = el('dl', 'gp-props');
		var rqv = routeQuery(r.p, r.q);
		[[L.logs_request, urlShow(r.p || '')], [L.logs_rq, rqv[2]]].forEach(function (x) {
			if (x[1] === '' || (x[0] === L.logs_request && x[1] === String(r.p || ''))) { return; }
			var row0 = el('div', 'gp-prop'); row0.setAttribute('data-live', 'decoded'); row0.appendChild(el('dt', 'gp-prop-name', x[0])); row0.appendChild(el('dd', 'gp-prop-val gp-ltr', x[1])); dl.appendChild(row0);
		});
		var keys = FIELD_ORDER.filter(function (k) { return r[k] !== undefined && r[k] !== null && r[k] !== ''; });
		Object.keys(r).forEach(function (k) { if (k.charAt(0) !== '_' && ['rs', 'cls', 'crawler', 'w'].indexOf(k) < 0 && keys.indexOf(k) < 0 && r[k] !== null && r[k] !== '') { keys.push(k); } });
		keys.forEach(function (k) { var row = el('div', 'gp-prop'); var dt = el('dt', 'gp-prop-name', fieldName(k) + ' '); dt.appendChild(el('code', 'gp-prop-key', k)); row.appendChild(dt); row.appendChild(el('dd', 'gp-prop-val gp-ltr', fieldValue(k, r[k]))); dl.appendChild(row); });
		body.appendChild(dl);
		$('live-drawer').hidden = false; modal(true); $('live-drawer-close').focus();
	}
	// RA-13 (2026.11.54): when the drawer covers the whole screen (a phone) it is a modal dialog: the rest of the page is inert, so Tab
	// stays in it. On a wide screen it is a side panel and the page stays usable (aria-modal false).
	function modal(on) {
		var d = $('live-drawer');
		if (d.parentNode !== document.body) { document.body.appendChild(d); }
		var full = on && d.getBoundingClientRect().width >= (document.documentElement.clientWidth - 2);
		d.setAttribute('aria-modal', full ? 'true' : 'false');
		Array.prototype.forEach.call(document.body.children, function (c) {
			if (c === d || c.tagName === 'SCRIPT') { return; }
			if (full) { c.setAttribute('inert', ''); c.setAttribute('data-live-inert', '1'); }
			else if (c.hasAttribute('data-live-inert')) { c.removeAttribute('inert'); c.removeAttribute('data-live-inert'); }
		});
	}
	function closeDrawer() { $('live-drawer').hidden = true; modal(false); var back = st.selected && (st.selected._btn || st.selected._el); if (back && document.body.contains(back)) { back.focus(); } st.selected = null; }
	$('live-drawer-close').addEventListener('click', closeDrawer);
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('live-drawer').hidden) { closeDrawer(); } });

	// ---- CSV of the rows on screen (short codes, plus the reasons spelled out)
	function csvCell(v) { var s = v === undefined || v === null ? '' : (typeof v === 'object' ? JSON.stringify(v) : String(v)); if (s !== '' && '=+-@\t\r'.indexOf(s.charAt(0)) >= 0) { s = "'" + s; } return /[",\n\r]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; }
	function exportCsv() {
		var cols = ['ts', 'rid', 'ip', 'dev', 'm', 'p', 'q', 'act', 'sh', 'hold', 'ovr', 'tok', 'sc', 'esc', 'rs', 'rep', 'ml', 'clf', 'botv', 'cc', 'asn', 'st', 'by', 'dur'];
		var out = [cols.concat(['rs_names']).join(',')];
		st.rows.slice().reverse().forEach(function (r) { var line = cols.map(function (c) { return csvCell(c === 'rs' ? (r.rs || []).join(' ') : r[c]); }); line.push(csvCell((r.rs || []).map(function (c) { return (st.reasons[c] || {}).label || c; }).join(' | '))); out.push(line.join(',')); });
		var blob = new Blob(['﻿' + out.join('\r\n') + '\r\n'], { type: 'text/csv;charset=utf-8' });
		var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'guard-live.csv'; document.body.appendChild(a); a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); document.body.removeChild(a); }, 1000);
	}

	// ---- controls
	function whenModes() { var m = mode(); Array.prototype.forEach.call(form.querySelectorAll('[data-live-when]'), function (e) { e.hidden = e.getAttribute('data-live-when') !== m; }); }
	function reset() { st.gen++; st.hid = 0; st.scanned = 0; st.answered = false; emptyEl.textContent = L.live_waiting; emptyEl.removeAttribute('role'); emptyEl.classList.remove('gp-note-strong'); var hn0 = $('live-hidden-n'); if (hn0) { hn0.textContent = '0'; } st.cursor = null; st.rows = []; st.byRid = {}; st.done = false; st.err = false; st.busy = false; rowsEl.textContent = ''; emptyEl.hidden = false; closeDrawerQuiet(); stats(); tops(); }
	function closeDrawerQuiet() { $('live-drawer').hidden = true; modal(false); st.selected = null; }
	function url() { return 'index.php?r=live&' + queryParams(false).toString(); }
	function restart() { reset(); renderChips(); try { history.replaceState(null, '', url()); } catch (e) { /* no history API */ } clearTimeout(st.timer); st.timer = null; setState(); poll(true); }
	form.addEventListener('submit', function (e) { e.preventDefault(); if (mode() === 'window' && !(form.elements.start.value && form.elements.end.value)) { stateEl.textContent = L.live_err_window; return; } restart(); });
	var xchk = $('live-x-chk');
	if (xchk) { xchk.addEventListener('change', function () { $('live-x').value = xchk.checked ? '1' : '0'; restart(); }); }
	// The refresh interval and the number of rows kept are settings of this browser, not of the filter: they stay out of the URL and
	// are remembered here (FL-13).
	function saveSetting(k, v) { try { localStorage.setItem('gp_live_' + k, String(v)); } catch (e) { /* private window */ } }
	['interval_s', 'keep'].forEach(function (k) {
		var sel = form.elements[k], v = null;
		try { v = localStorage.getItem('gp_live_' + k); } catch (e) { v = null; }
		if (sel && v !== null && Array.prototype.some.call(sel.options, function (o) { return o.value === v; })) { sel.value = v; }
	});
	form.addEventListener('change', function (e) { if (e.target.name === 'mode') { whenModes(); } });
	// The refresh and the rows kept sit in View settings, outside the form element (form="live-form" keeps them in it for FormData).
	$('live-interval').addEventListener('change', function (e) { saveSetting('interval_s', e.target.value); schedule(); });
	$('live-keep').addEventListener('change', function (e) { saveSetting('keep', e.target.value); /* applied at the next row */ });
	$('live-pause').addEventListener('click', function () { st.userPaused = !st.userPaused; if (st.userPaused) { clearTimeout(st.timer); st.timer = null; setState(); } else { poll(); schedule(); } });
	// Clear screen: the table empties and keeps following from the current position (the cursor stays); the filters stay. Clear filters
	// (the link in the filter panel) and the chips' Clear all remove filters instead.
	function clearScreen() {
		st.rows.forEach(function (r) { r._el = null; }); st.rows = []; st.byRid = {}; rowsEl.textContent = ''; closeDrawerQuiet();
		emptyEl.hidden = false; emptyEl.textContent = L.live_waiting; emptyEl.removeAttribute('role'); emptyEl.classList.remove('gp-note-strong');
		stats(); tops();
	}
	$('live-clear').addEventListener('click', clearScreen);
	// Filters (N): opens / closes the filter panel; the choice is kept in this browser (closed by default).
	var ctlPanel = $('live-ctl-panel'), ctlBtn = $('live-ctl-toggle');
	function setCtl(open, save) {
		ctlPanel.hidden = !open; ctlBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
		$('live-ctl').classList.toggle('is-open', open);
		if (save) { try { localStorage.setItem('gp_live_ctl', open ? 'open' : 'closed'); } catch (e) { /* private window: not kept */ } }
	}
	var ctlSaved = null; try { ctlSaved = localStorage.getItem('gp_live_ctl'); } catch (e) { ctlSaved = null; }
	setCtl(ctlSaved === 'open', false);
	ctlBtn.addEventListener('click', function () { var open = ctlPanel.hidden; setCtl(open, true); if (open) { var first = ctlPanel.querySelector('input:not([type=hidden]), select'); if (first) { first.focus(); } } });
	// View settings: a menu; Esc or a click outside closes it.
	var menu = $('live-menu');
	document.addEventListener('click', function (e) { if (menu.open && !menu.contains(e.target)) { menu.open = false; } });
	menu.addEventListener('keydown', function (e) { if (e.key === 'Escape' && menu.open) { e.stopPropagation(); menu.open = false; menu.querySelector('summary').focus(); } });
	$('live-export').addEventListener('click', exportCsv);
	$('live-rows').addEventListener('mouseenter', function () { st.hover = true; clearTimeout(st.timer); st.timer = null; setState(); });
	$('live-rows').addEventListener('mouseleave', function () { st.hover = false; if (running()) { poll(); } setState(); });
	document.addEventListener('visibilitychange', function () { st.hidden = document.hidden; if (st.hidden) { clearTimeout(st.timer); st.timer = null; setState(); } else if (running()) { poll(); } else { setState(); } });

	// ---- start
	renderWatch(); renderChips(); whenModes(); stats(); tops(); setState();
	if (mode() === 'window' && !(form.elements.start.value && form.elements.end.value)) { stateEl.textContent = L.live_err_window; } else { poll(true); }
	window.gpLive = { state: st, poll: poll, restart: restart, urlShow: urlShow, routeQuery: routeQuery, clearScreen: clearScreen, setCtl: setCtl };
})();
</script>
