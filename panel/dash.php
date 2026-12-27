<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }
require_once __DIR__ . '/ready.php';

// Dashboard v2 helpers: plain functions that turn the snapshot's `dash` block (analyzer/snapshot.py) into inline SVG and small
// pieces of markup. Nothing here reads a log or a file: the numbers are already in the snapshot. Every string is in lang.php.

// The outcome classes, in stacking order (bottom to top), with their chart colour token and the lang key of their name.
// The same classes and colours as the Live and Logs pages.
function gp_dash_classes() {
	return array('a' => array('ok', 'dash_o_allowed'), 'c' => array('warn', 'dash_o_challenged'), 'p' => array('info', 'dash_o_captcha'),
		'b' => array('bad', 'dash_o_blocked'), 'r' => array('accent', 'dash_o_limited'), 'm' => array('neutral', 'dash_o_monitor'));
}

// The `dash` block of a snapshot, or array() when the snapshot is missing or older than this version of the analyzer.
function gp_dash_block($snap) {
	$d = (is_array($snap) && isset($snap['dash']) && is_array($snap['dash'])) ? $snap['dash'] : array();
	return (isset($d['v']) && (int)$d['v'] >= 1 && isset($d['hours']) && is_array($d['hours'])) ? $d : array();
}

// A rounded-up axis maximum with four equal, round steps: the step is 1, 2, 2.5, 3, 4, 5, 6, 8 or 10 x 10^k, the maximum is four steps
// (115 -> 120 in steps of 30, 7 -> 8 in steps of 2, 4300 -> 4400 in steps of 1100 is not offered, so 4800 in steps of 1200).
function gp_dash_nice_max($v) {
	$v = max(1.0, (float)$v);
	$p = pow(10, floor(log10($v / 4)));
	foreach (array(1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10) as $m) {
		$step = $m * $p;
		if ($step * 4 >= $v - 1e-9) { return max(4, (int)round($step * 4)); }
	}
	return (int)round(40 * $p);
}

// "1.2k" / "34" for an axis tick.
function gp_dash_short($n) {
	$n = (float)$n;
	if ($n >= 1000000) { return rtrim(rtrim(number_format($n / 1000000, 1, '.', ''), '0'), '.') . 'M'; }
	if ($n >= 1000) { return rtrim(rtrim(number_format($n / 1000, 1, '.', ''), '0'), '.') . 'k'; }
	return (string)(int)$n;
}

// The main chart: requests per hour, stacked by outcome, plus a line for distinct addresses. $buckets: list of
// array(t, n, a, c, p, b, r, m, ips). $days = true labels the X axis by day (the 7 d view). $uid keeps the SVG ids unique.
function gp_dash_main_chart(array $buckets, $days, $uid, $now = null) {
	if (!$buckets) { return ''; }
	$cl = gp_dash_classes();
	$now = $now === null ? time() : (int)$now;
	$W = 960; $H = 292; $L = 46; $R = 12; $T = 28; $B = 30;
	$pw = $W - $L - $R; $ph = $H - $T - $B;
	$n = count($buckets);
	// The last bucket is the hour in progress when it starts in the current hour: it is drawn lighter, labelled "now", and has no point on
	// the distinct-addresses line (a partial hour is not a collapse of traffic).
	$partial_i = ((int)$buckets[$n - 1]['t'] === intdiv($now, 3600) * 3600) ? $n - 1 : -1;
	$max = 1;
	foreach ($buckets as $b) { $max = max($max, (int)($b['n'] ?? 0), (int)($b['ips'] ?? 0)); }
	$top = gp_dash_nice_max($max);
	$slot = $pw / $n;
	$bw = max(1.0, $slot * ($days ? 0.8 : 0.7));
	$svg = '<svg class="gp-dchart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-labelledby="dch-t-' . gp_e($uid) . '">'
		. '<title id="dch-t-' . gp_e($uid) . '">' . gp_e(gp_t($days ? 'dash_main_7d' : 'dash_main_24h')) . '</title>'
		. '<defs><pattern id="dch-h-' . gp_e($uid) . '" width="5" height="5" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">'
		. '<rect width="5" height="5" style="fill:' . gp_chart_color('neutral') . ';fill-opacity:.35"/><line x1="0" y1="0" x2="0" y2="5" style="stroke:' . gp_chart_color('neutral') . ';stroke-width:2"/></pattern></defs>';
	// Y axis: three ticks and the unit.
	foreach (array(0, 0.25, 0.5, 0.75, 1) as $f) {
		$y = $T + $ph - $ph * $f;
		$svg .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y, 1) . '" y2="' . round($y, 1) . '" class="gp-dchart-grid"/>'
			. '<text x="' . ($L - 6) . '" y="' . round($y + 3.5, 1) . '" class="gp-dchart-tick" text-anchor="end">' . gp_e(gp_dash_short($top * $f)) . '</text>';
	}
	// The unit is the axis title, above the plot area (never on a gridline).
	$svg .= '<text x="2" y="12" class="gp-dchart-unit">' . gp_e(gp_t('dash_main_unit')) . '</text>';
	$line = array();
	$prev_day = '';
	foreach ($buckets as $i => $b) {
		$x = $L + $i * $slot + ($slot - $bw) / 2;
		$y = $T + $ph;
		$tip = date($days ? 'M j H:i' : 'H:i', (int)$b['t']) . ' - ' . gp_t('dash_k_requests') . ' ' . (int)($b['n'] ?? 0);
		foreach ($cl as $k => $def) {
			$v = (int)($b[$k] ?? 0);
			if ($v <= 0) { continue; }
			$h = $ph * $v / $top;
			$y -= $h;
			$fill = $k === 'm' ? 'url(#dch-h-' . gp_e($uid) . ')' : gp_chart_color($def[0]);
			$svg .= '<rect x="' . round($x, 2) . '" y="' . round($y, 2) . '" width="' . round($bw, 2) . '" height="' . round($h, 2) . '" style="fill:' . $fill . '"'
				. ($i === $partial_i ? ' class="gp-dchart-partial" fill-opacity="0.45"' : '') . '><title>'
				. gp_e($tip . ($i === $partial_i ? ' (' . gp_t('dash_chart_partial') . ')' : '') . ', ' . gp_t($def[1]) . ' ' . $v . ($i === $partial_i ? '' : ', ' . gp_t('dash_main_ips') . ' ' . (int)($b['ips'] ?? 0))) . '</title></rect>';
		}
		if ($i !== $partial_i) { $line[] = round($x + $bw / 2, 2) . ',' . round($T + $ph - $ph * (int)($b['ips'] ?? 0) / $top, 2); }
		// X labels: every 4th hour (24 h) or the first hour of each day (7 d); the hour in progress is labelled "now" instead.
		$lab = '';
		if ($days) { $d = date('M j', (int)$b['t']); if ($d !== $prev_day && date('G', (int)$b['t']) === '0' && $i < $n - 6) { $lab = $d; } if ($d !== $prev_day) { $prev_day = $d; } }
		elseif ($i % 4 === 0 && $i < $n - 2) { $lab = date('H:00', (int)$b['t']); }
		if ($i === $partial_i) { $lab = gp_t('dash_now'); }
		if ($lab !== '') { $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($H - 10) . '" class="gp-dchart-tick' . ($i === $partial_i ? ' gp-dchart-now' : '') . '" text-anchor="middle">' . gp_e($lab) . '</text>'; }
	}
	$svg .= (count($line) > 1 ? '<polyline points="' . implode(' ', $line) . '" class="gp-dchart-line"/>' : '') . '</svg>';
	return $svg;
}

// The legend of the main chart (more than one series, so it is always shown there).
function gp_dash_legend() {
	$h = '<ul class="gp-dlegend">';
	foreach (gp_dash_classes() as $k => $def) {
		$h .= '<li><span class="gp-dlegend-sw' . ($k === 'm' ? ' gp-dlegend-sw-hatch' : '') . '" style="background:' . gp_chart_color($def[0]) . '"></span>' . gp_e(gp_t($def[1])) . '</li>';
	}
	return $h . '<li><span class="gp-dlegend-line"></span>' . gp_e(gp_t('dash_main_ips')) . '</li>'
		. '<li><span class="gp-dlegend-sw gp-dlegend-sw-partial"></span>' . gp_e(gp_t('dash_chart_partial')) . '</li></ul>';
}

// A sparkline for a KPI tile: one line, no axes. $vals: numbers, oldest first.
function gp_dash_spark(array $vals, $color_token, $label) {
	$vals = array_values($vals);
	$n = count($vals);
	if ($n < 2) { return ''; }
	$W = 120; $H = 28;
	$max = max(1, max($vals));
	$pts = array();
	foreach ($vals as $i => $v) { $pts[] = round($i * $W / ($n - 1), 1) . ',' . round($H - 2 - ($H - 4) * $v / $max, 1); }
	return '<svg class="gp-dspark" viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" role="img" aria-label="' . gp_e($label . ': ' . (int)$vals[0] . ' - ' . (int)$vals[$n - 1]) . '">'
		. '<polyline points="' . implode(' ', $pts) . '" style="stroke:' . gp_chart_color($color_token) . '" class="gp-dspark-line"/></svg>';
}

// The outcome mix of one top-list row as a stacked bar: $rec = array(key, n, a, c, b, r, m). The words are in the title.
function gp_dash_mixbar(array $rec) {
	$n = max(1, (int)$rec[1]);
	$parts = array(array(2, 'a', 'ok', 'dash_o_allowed'), array(3, 'c', 'warn', 'dash_o_challenged'), array(4, 'b', 'bad', 'dash_o_blocked'), array(5, 'r', 'accent', 'dash_o_limited'), array(6, 'm', 'neutral', 'dash_o_monitor'));
	$h = '<span class="gp-mixbar" role="img" aria-label="' . gp_e(gp_t('dash_mix')) . '">';
	$title = array();
	foreach ($parts as $p) {
		$v = isset($rec[$p[0]]) ? (int)$rec[$p[0]] : 0;
		if ($v <= 0) { continue; }
		$h .= '<span style="width:' . number_format(100.0 * $v / $n, 2, '.', '') . '%;background:' . gp_chart_color($p[2]) . '"></span>';
		$title[] = gp_t($p[3]) . ' ' . $v;
	}
	return str_replace('role="img"', 'role="img" title="' . gp_e(implode(', ', $title)) . '"', $h . '</span>');
}

// "Ready to switch on?" from the readiness numbers of one rule or list and, from the search index, who it matched (panel/ready.php:
// gp_ready_of; null without the index, false while it is not known yet): array(code, lang key).
// allow = an ALLOW list blocks nothing, so there is no hint; a confirmed customer among what it matched = review, whatever else (2026.12.35); none = no hit in 7 d; more = too few hits to judge; review = something
// speaks for real people (a passed browser check, more than a few possible customers); ready = positive evidence of automation and
// nothing more for people;
// unknown = not known. A missing cookie alone is "unknown", never "safe": while the check is not shown, nobody has one (2026.12.23).
function gp_dash_ready_hint(array $r, $list_type = '', $ev = null) {
	if ($list_type === 'allow') { return array('allow', 'dash_rd_allow'); }
	if (is_array($ev) && (int)($ev['paid'] ?? 0) > 0) { return array('review', 'dash_rd_review'); }
	$d7 = (int)($r['d7'] ?? 0);
	if ($d7 <= 0) { return array('none', 'dash_rd_none'); }
	if ($d7 < GP_READY_MIN) { return array('more', 'dash_rd_more'); }
	if ((float)($r['tok'] ?? 0) >= GP_READY_TOKEN || (is_array($ev) && gp_ready_many_possible($ev))) { return array('review', 'dash_rd_review'); }
	if (!is_array($ev) || $ev['n'] < GP_READY_MIN || !empty($ev['paid_open'])) { return array('unknown', 'dash_rd_unknown'); }
	list($unsolved, $script, $flood) = gp_ready_automated($ev);
	return $unsolved || $script || $flood ? array('ready', 'dash_rd_is_ready') : array('unknown', 'dash_rd_unknown');
}

function gp_dash_ready_badge($code) {
	$cls = array('ready' => 'gp-badge-on', 'review' => 'gp-badge-bad', 'more' => 'gp-badge-warn', 'unknown' => 'gp-badge-warn', 'none' => 'gp-badge-off', 'allow' => 'gp-badge-info');
	return $cls[$code] ?? 'gp-badge-off';
}

// The Logs / Live link for a top-list kind and value (an address, a device, a User-Agent, a path, a country, an AS number).
function gp_dash_top_link($kind, $value) {
	$field = array('ips' => 'ip', 'devices' => 'dev', 'uas' => 'ua', 'paths' => 'path', 'countries' => 'cc', 'asns' => 'asn');
	return 'index.php?r=logs&amp;' . $field[$kind] . '=' . gp_u((string)$value);
}

// The Logs link of a KPI tile (the same filter the number counts).
function gp_dash_tile_link($key) {
	$map = array('requests' => 'index.php?r=logs', 'allowed' => 'index.php?r=logs&amp;act=allow,allow_bot,allow_preview,allow_override,exempt',
		'challenged' => 'index.php?r=logs&amp;act=challenge&amp;sh=0', 'blocked' => 'index.php?r=logs&amp;act=403&amp;sh=0',
		'limited' => 'index.php?r=logs&amp;act=429&amp;sh=0', 'would_act' => 'index.php?r=logs&amp;wa=yes');
	return $map[$key] ?? 'index.php?r=logs';
}

// The status strip numbers from the live inputs: alerts by level and jobs by health. Neutral jobs (first run not due yet, optional
// and not scheduled) are counted on their own: they are neither in the healthy nor in the total. Pure.
function gp_dash_strip_counts(array $alerts, array $jobs) {
	$o = array('critical' => 0, 'warning' => 0, 'jobs_ok' => 0, 'jobs_bad' => 0, 'jobs_neutral' => 0, 'jobs_total' => 0);
	foreach ($alerts as $a) { if (($a['level'] ?? '') === 'critical') { $o['critical']++; } else { $o['warning']++; } }
	foreach ($jobs as $h) {
		$c = gp_job_class($h);
		if ($c === 'neutral') { $o['jobs_neutral']++; continue; }
		$o['jobs_total']++;
		if ($c === 'ok') { $o['jobs_ok']++; } else { $o['jobs_bad']++; }
	}
	return $o;
}

// The state word to show for a job: its own state, or 'unscheduled' for a job that never ran and has no crontab entry (the crontab
// check says missing or disabled, or it is not one of the documented entries, like the optional report). Pure.
function gp_dash_job_state($job, array $h, array $cron) {
	$state = (string)($h['state'] ?? '');
	if ($state !== 'never' && $state !== 'pending') { return $state; }
	if (!isset(gp_cron_defaults()[$job]) && empty($h['required'])) { return 'unscheduled'; }
	if ($state === 'pending' || !is_array($cron['report'] ?? null)) { return $state; }
	foreach ((array)($cron['report']['jobs'] ?? array()) as $cj) {
		if (($cj['job'] ?? '') === $job && in_array($cj['state'] ?? '', array('missing', 'disabled'), true)) { return 'unscheduled'; }
	}
	return $state;
}

// The empty state of the Countries / ASNs tabs: one sentence that names the reason and links to where to fix it. Returns HTML.
// $geo = gp_geo_status() (or null), $cfg = the effective configuration.
function gp_dash_geo_empty_html($geo, $cfg) {
	$compiled = is_array($geo) && ((!empty($geo['country']['valid'])) || (!empty($geo['asn']['valid'])));
	$logging = !empty($cfg['geo']['log']);
	if (!$compiled) {
		return gp_e(gp_t('dash_geo_e_nodb_a')) . ' <a href="index.php?r=geo">' . gp_e(gp_t('dash_geo_e_nodb_link')) . '</a>' . gp_e(gp_t('dash_geo_e_nodb_b'));
	}
	if (!$logging) {
		return gp_e(gp_t('dash_geo_e_off_a')) . ' <a href="index.php?r=settings#set-geo">' . gp_e(gp_t('dash_geo_e_off_link')) . '</a>' . gp_e(gp_t('dash_geo_e_off_b'));
	}
	return gp_e(gp_t('dash_geo_e_wait'));
}

// Why the Response status card is empty, and how to fix it. Returns HTML.
function gp_dash_status_empty_html($cfg) {
	if (empty($cfg['capture_outcomes'])) {
		return gp_e(gp_t('dash_st_e_off_a')) . ' <a href="index.php?r=settings#set-holdout">' . gp_e(gp_t('dash_st_e_off_link')) . '</a>' . gp_e(gp_t('dash_st_e_off_b'));
	}
	return gp_e(gp_t('dash_st_e_wait'));
}

// Why the Holdout gap card is empty, and how to fix it. Returns HTML.
function gp_dash_holdout_empty_html($cfg) {
	if ((int)($cfg['holdout_pct'] ?? 0) <= 0) {
		return gp_e(gp_t('dash_ho_e_off_a')) . ' <a href="index.php?r=settings#set-holdout">' . gp_e(gp_t('dash_ho_e_off_link')) . '</a>' . gp_e(gp_t('dash_ho_e_off_b'));
	}
	return gp_e(gp_t('dash_ho_e_wait'));
}

// ============================================================================ 2026.11.46: the plain-language dashboard (Round 7, PR O2)
// The top of the dashboard: a summary sentence, four cards, "People and bots, per hour", the biggest bots, where requests come from and
// what needs attention. Every number comes from the same snapshot as before (the `kpi` and `dash` blocks): nothing here reads a log.
// 2026.12.01: one definition of a bot for the summary, the cards, the chart, the biggest bots and the networks (analyzer/wouldact.py
// traffic_kind, panel/monitor.php gp_traffic_kind): a request is a bot when it carries a signal (a rule or IP list in either mode, the score
// block, the rate limit, a failed check, ...). A request whose only "reason" is the guard's own browser check (no token yet, also outside the
// browser-check share) is UNVERIFIED: a separate, neutral number. The hourly buckets carry the split (u, bs, bp); a bucket written before
// 2026.12.01 has only the outcome classes and is read the old way (gp_dash_bucket_split).
//   people           = no signal and not waiting for the guard's own check
//   unverified       = no signal, only the guard's own browser check (served, in test mode, or outside the browser-check share)
//   bots let through = bots that were let through (would be stopped, or allowed: a verified crawler)
//   bots stopped     = bots that were blocked, rate limited or sent to a browser check or CAPTCHA

// The rows of the "Signal coverage" card (2026.12.04): array(name, percent, off) for rep, ml and clf. percent is the share of logged requests
// that carry the signal's verdict (snapshot coverage); off is true when the signal is switched off (signals.reputation / ml / clf), so the
// verdict is logged but not added to any score: the card says so next to it. Pure.
function gp_dash_coverage_rows(array $coverage, array $cfg) {
	$sig = isset($cfg['signals']) && is_array($cfg['signals']) ? $cfg['signals'] : array();
	$out = array();
	foreach (array('rep' => 'reputation', 'ml' => 'ml', 'clf' => 'clf') as $k => $name) {
		$out[] = array($k, (float)($coverage[$k] ?? 0), empty($sig[$name]));
	}
	return $out;
}

// One hourly bucket as array(people, unverified, bots let through, bots stopped). Pure.
function gp_dash_bucket_split(array $b) {
	$n = (int)($b['n'] ?? 0);
	if (isset($b['u'])) {
		$u = (int)$b['u']; $pass = (int)($b['bp'] ?? 0); $stop = (int)($b['bs'] ?? 0);
		return array(max(0, $n - $u - $pass - $stop), $u, $pass, $stop);
	}
	return array((int)($b['a'] ?? 0), 0, (int)($b['m'] ?? 0), (int)($b['b'] ?? 0) + (int)($b['r'] ?? 0) + (int)($b['c'] ?? 0) + (int)($b['p'] ?? 0));
}

// One "Where requests come from" entry (top_mix: [key, n, a, c, b, r, m, bots, unverified, bots stopped]) as array(people, unverified,
// bots stopped, bots let through): the same four parts, colours and words as the "People and bots, per hour" chart (2026.12.02). An entry
// of 2026.12.01 (9 fields) has no bots stopped: the stopped requests (c + b + r) less the unverified ones (a challenge is stopped), at most
// the bots. An entry written before 2026.12.01 has no bots / unverified: people = allowed, bots stopped = c + b + r, let through = m. Pure.
function gp_dash_net_split(array $rec) {
	$n = (int)($rec[1] ?? 0);
	$stopped = (int)($rec[3] ?? 0) + (int)($rec[4] ?? 0) + (int)($rec[5] ?? 0);
	if (count($rec) >= 9) {
		$bots = (int)$rec[7]; $u = (int)$rec[8];
		$stop = count($rec) >= 10 ? (int)$rec[9] : max(0, $stopped - $u);
		$stop = min(max(0, $stop), max(0, $bots));
		return array(max(0, $n - $bots - $u), $u, $stop, max(0, $bots - $stop));
	}
	$pp = (int)($rec[2] ?? 0);
	return array($pp, 0, $stopped, max(0, $n - $pp - $stopped));
}

// The legend of the "Where requests come from" bars: the swatches and words of the per-hour chart legend (gp_dash_people_legend). Pure.
function gp_dash_net_legend() {
	return str_replace('<ul class="gp-dlegend gp-pc-legend">', '<ul class="gp-dlegend gp-pc-legend gp-dnet-legend" data-dash="net-legend">', gp_dash_people_legend(false, false));
}

// The 24 h numbers of the four cards and the summary sentence, from the snapshot. Pure.
function gp_dash_overview(array $snap) {
	$kpi = isset($snap['kpi']) && is_array($snap['kpi']) ? $snap['kpi'] : array();
	$cur = isset($kpi['cur']) && is_array($kpi['cur']) ? $kpi['cur'] : array();
	$prev = isset($kpi['prev']) && is_array($kpi['prev']) ? $kpi['prev'] : array();
	$dash = gp_dash_block($snap);
	$o = array('has' => ($cur !== array()), 'requests' => (int)($cur['requests'] ?? 0), 'prev_requests' => isset($prev['requests']) ? (int)$prev['requests'] : null,
		'people' => 0, 'unverified' => 0, 'bots' => 0, 'bots_pass' => 0, 'bots_stop' => 0, 'would' => (int)($cur['would_act'] ?? 0),
		'blocked' => (int)($cur['blocked'] ?? 0), 'limited' => (int)($cur['limited'] ?? 0), 'failed' => 0, 'stopped' => 0);
	$hn = 0;
	foreach ((isset($dash['hours']) ? $dash['hours'] : array()) as $b) {
		$hn += (int)($b['n'] ?? 0);
		$sp = gp_dash_bucket_split($b);
		$o['people'] += $sp[0];
		$o['unverified'] += $sp[1];
		$o['bots_pass'] += $sp[2];
		$o['bots_stop'] += $sp[3];
	}
	$o['bots'] = $o['bots_pass'] + $o['bots_stop'];
	if (!$o['has'] && $hn > 0) { $o['has'] = true; $o['requests'] = $hn; }
	$fn = isset($dash['funnel']) && is_array($dash['funnel']) ? $dash['funnel'] : array();
	foreach (array('js', 'captcha') as $lv) { $o['failed'] += (int)($fn[$lv]['failed'] ?? 0); }
	$o['stopped'] = $o['blocked'] + $o['limited'] + $o['failed'];
	// The bot share is over the requests the chart counts (the same rows), so it never goes above 100 %.
	$o['bot_share'] = $hn > 0 ? $o['bots'] / $hn : 0.0;
	$o['unverified_share'] = $hn > 0 ? $o['unverified'] / $hn : 0.0;
	return $o;
}

// The solve rate of the check page, in VISITORS (2026.12.01): Solved / Served of the funnel (distinct devices, else addresses), the same number
// and unit as the funnel card. null when nobody was served the check page. (kpi.challenge_success is tokens / check pages served, in
// requests: a visitor who reloads the page before solving it counts many times, which is why it read 10 % next to the funnel's 61 %.) Pure.
function gp_dash_solve_rate($dash) {
	$f = (is_array($dash) && isset($dash['funnel']['js']) && is_array($dash['funnel']['js'])) ? $dash['funnel']['js'] : array();
	$served = (int)($f['served'] ?? 0);
	return $served > 0 ? 100.0 * (int)($f['solved'] ?? 0) / $served : null;
}

// "About 1 in 4 came from bots (66,173)." and friends. Pure.
function gp_dash_bot_phrase($requests, $bots, $share) {
	$requests = (int)$requests; $bots = (int)$bots; $share = (float)$share;
	if ($bots <= 0) { return gp_t('dash_sum_bots_none'); }
	if ($requests < 100) { return sprintf(gp_t($bots === 1 ? 'dash_sum_bots_n1' : 'dash_sum_bots_n'), gp_num($bots)); }
	if ($share < 0.01) { return sprintf(gp_t('dash_sum_bots_few'), gp_num($bots)); }
	if ($share <= 0.5) { return sprintf(gp_t('dash_sum_bots_1in'), gp_num(max(2, (int)round(1 / $share))), gp_num($bots)); }
	$tenths = (int)round($share * 10);
	if ($share < 0.95 && $tenths < 10) { return sprintf(gp_t('dash_sum_bots_in10'), gp_num($tenths), gp_num($bots)); }
	return sprintf(gp_t('dash_sum_bots_most'), gp_num($bots));
}

// The summary sentence: array(text, attention text). The attention part is separate so the page can link it to the attention section.
// $attention = null leaves it out (the Demo role does not see alerts). Pure.
function gp_dash_summary(array $ov, $attention = null) {
	$parts = array();
	if (empty($ov['has']) || (int)$ov['requests'] <= 0) {
		$parts[] = gp_t('dash_sum_none');
	} else {
		$n = (int)$ov['requests'];
		$parts[] = sprintf(gp_t($n === 1 ? 'dash_sum_req1' : 'dash_sum_req'), gp_num($n));
		$parts[] = gp_dash_bot_phrase($n, (int)$ov['bots'], (float)$ov['bot_share']);
		$u = (int)($ov['unverified'] ?? 0);
		if ($u > 0) { $parts[] = sprintf(gp_t($u === 1 ? 'dash_sum_unv1' : 'dash_sum_unv'), gp_num($u)); }
		$s = (int)$ov['stopped'];
		$parts[] = $s === 0 ? gp_t('dash_sum_stop_none') : sprintf(gp_t($s === 1 ? 'dash_sum_stop1' : 'dash_sum_stop'), gp_num($s));
	}
	$att = '';
	if ($attention !== null) {
		$a = (int)$attention;
		$att = $a === 0 ? gp_t('dash_sum_att_none') : sprintf(gp_t($a === 1 ? 'dash_sum_att1' : 'dash_sum_att'), gp_num($a));
	}
	return array(implode(' ', $parts), $att);
}

// The browser check card: array(state on|off|share, text). Pure.
function gp_dash_check_state(array $cfg, array $pm) {
	if (!empty($pm['forced']) || empty($cfg['enforce']['challenge'])) { return array('off', gp_t('dash_chk_off')); }
	if (($pm['share'] ?? null) !== null) { return array('share', gp_num((int)$pm['share']) . ' %'); }
	return array('on', gp_t('dash_chk_on'));
}

// ---------------------------------------------------------------------------- networks: names and kinds
// Names come from the GeoIP ASN database (geo/asn-names.json, written by the GeoIP build); kinds and short names from a small text file the
// operator can edit, geo/asn-kinds.txt ("AS number,kind,short name"). The file lives next to the GeoIP data, which updates never touch; when
// it is missing the panel writes the seed below once (best effort) and uses the seed meanwhile. A file from before 2026.12.36 gets the networks
// added then, once, at its end. Unknown networks show as "AS12345".

function gp_asn_kinds_seed() {
	return array(197207 => array('mobile', 'MCI'), 44244 => array('mobile', 'Irancell'), 57218 => array('mobile', 'Rightel'),
		58224 => array('home', 'Iran Telecom'), 24940 => array('datacentre', 'Hetzner'), 16276 => array('datacentre', 'OVH'),
		14061 => array('datacentre', 'DigitalOcean'), 16509 => array('datacentre', 'Amazon'), 8075 => array('datacentre', 'Microsoft'),
		396982 => array('datacentre', 'Google Cloud'), 202468 => array('datacentre', 'ArvanCloud')) + gp_asn_kinds_new();
}

// The large Iranian internet providers, added in 2026.12.36. Each AS number was checked on 2026-12-27 in the RIPE database (the holder is behind
// it), in RIPEstat (it announces addresses), and most of them in APNIC's estimate of users per network. A provider that also hosts servers
// (Asiatech, Respina) is "home": customers are behind it.
function gp_asn_kinds_new() {
	return array(
		34369 => array('mobile', 'Shatel Mobile'),       // AS-SHATELMOBILE, Aria Shatel PJSC
		31549 => array('home', 'Shatel'),                // RASANA, Aria Shatel PJSC
		42337 => array('home', 'Respina'),               // RESPINA-AS, Respina Networks & Beyond PJSC
		56548 => array('home', 'Negintel'),              // negintel-as, Negin Ertebatate Ava Company PJS
		206065 => array('home', 'Zi-Tel'),               // FDI (as-zitel), Tose'h Fanavari Ertebabat Pasargad Arian Co. PJS
		24631 => array('home', 'Fanap Telecom'),         // FANAPTELECOM-FCP, the same company
		201540 => array('home', 'Pishgaman South'),      // PJCO, Pishgaman Toseeh Fanavari Etelaat Va Ertebatat Jonoub
		49100 => array('home', 'Pishgaman'),             // IR-THR-PTE, Pishgaman Toseeh Ertebatat Company
		16322 => array('home', 'Pars Online'),           // PARSONLINE, Parsan Lin Co. PJS
		43754 => array('home', 'Asiatech'),              // ASIATECH, Asiatech Data Transmission company
		50810 => array('home', 'Mobinnet'),              // Mobinnet-AS, Mobin Net Communication Company
		39501 => array('home', 'Sabanet'),               // NGSAS-NedaGostarSaba, Parvaresh Dadeha Co.
	);
}

function gp_asn_kinds_seed_text() {
	$t = "# Network kinds for the Overview page's \"Top networks\" card.\n# One network per line: AS number,kind,short name. Kinds: mobile, home, datacentre.\n";
	foreach (array_diff_key(gp_asn_kinds_seed(), gp_asn_kinds_new()) as $asn => $d) { $t .= $asn . ',' . $d[0] . ',' . $d[1] . "\n"; }
	return $t . gp_asn_kinds_add($t);
}

// What a kinds file lacks: the networks added in 2026.12.36 that it does not name, under a line that says they were added ('' when that line is
// there already). So it happens once: a line the owner changes or deletes afterwards stays as they left it. Pure.
function gp_asn_kinds_add($text) {
	$mark = '# Added by the update to 2026.12.36 (once: change or delete these lines as you like, but keep this one).';
	if (strpos($text, $mark) !== false) { return ''; }
	$t = $mark . "\n";
	foreach (array_diff_key(gp_asn_kinds_new(), gp_asn_kinds_parse($text)) as $asn => $d) { $t .= $asn . ',' . $d[0] . ',' . $d[1] . "\n"; }
	return ($text !== '' && !in_array(substr($text, -1), array("\n", "\r"), true) ? "\n" : '') . $t;
}

function gp_asn_kinds_path() { return gv_geo_dir() . '/asn-kinds.txt'; }

// The kind word as typed -> mobile | home | datacentre | '' (unknown). Pure.
function gp_asn_kind_norm($k) {
	$k = strtolower(preg_replace('/[\s_-]+/', '', (string)$k));
	if (in_array($k, array('mobile', 'cellular', 'cell'), true)) { return 'mobile'; }
	if (in_array($k, array('home', 'homeinternet', 'fixed', 'broadband', 'isp', 'residential'), true)) { return 'home'; }
	if (in_array($k, array('datacentre', 'datacenter', 'dc', 'hosting', 'cloud', 'server'), true)) { return 'datacentre'; }
	return '';
}

// "197207,mobile,MCI" lines -> array(asn => array(kind, short name)). Comments (#) and broken lines are skipped. Pure.
function gp_asn_kinds_parse($text) {
	$out = array();
	foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#') { continue; }
		$p = array_map('trim', explode(',', $line, 3));
		$asn = (int)preg_replace('/^AS/i', '', $p[0]);
		if ($asn <= 0 || $asn > 4294967295) { continue; }
		$name = isset($p[2]) ? substr(preg_replace('/[\x00-\x1F\x7F]/', '', $p[2]), 0, 40) : '';
		$out[$asn] = array(gp_asn_kind_norm($p[1] ?? ''), $name);
	}
	return $out;
}

function gp_asn_kinds($forget = false) {
	static $cache = null;
	if ($forget) { $cache = null; }
	if ($cache !== null) { return $cache; }
	$path = gp_asn_kinds_path();
	if (is_file($path)) {
		$t = @file_get_contents($path, false, null, 0, 262144);
		if ($t === false) { return $cache = gp_asn_kinds_seed(); }
		$add = gp_asn_kinds_add($t);
		if ($add !== '') {                                       // appended, never rewritten; when that is not possible they count all the same
			$fh = strlen($t) < 262144 && is_writable($path) ? @fopen($path, 'r+b') : false;
			if ($fh && flock($fh, LOCK_EX)) {
				$t = (string)stream_get_contents($fh);              // as it is now: another process may have been first
				$add = gp_asn_kinds_add($t);
				if ($add !== '') { fseek($fh, 0, SEEK_END); fwrite($fh, $add); fflush($fh); }
				flock($fh, LOCK_UN);
			}
			if ($fh) { fclose($fh); }
		}
		return $cache = gp_asn_kinds_parse($t . $add);
	}
	if (is_dir(dirname($path)) && is_writable(dirname($path))) { @file_put_contents($path, gp_asn_kinds_seed_text(), LOCK_EX); }
	return $cache = gp_asn_kinds_seed();
}

function gp_asn_names($forget = false) {
	static $cache = null;
	if ($forget) { $cache = null; }
	if ($cache !== null) { return $cache; }
	$f = gv_geo_dir() . '/asn-names.json';
	$t = is_file($f) ? @file_get_contents($f, false, null, 0, 16777216) : false;
	$j = is_string($t) ? json_decode($t, true) : null;
	return $cache = (is_array($j) && isset($j['names']) && is_array($j['names'])) ? $j['names'] : array();
}

// One network: array(label, kind, organisation). The short name from the kinds file wins, then the database's organisation, then "AS12345".
// Pure when $names and $kinds are given.
function gp_asn_info($asn, ?array $names = null, ?array $kinds = null) {
	$asn = (int)$asn;
	$names = $names === null ? gp_asn_names() : $names;
	$kinds = $kinds === null ? gp_asn_kinds() : $kinds;
	$org = isset($names[(string)$asn]) && is_string($names[(string)$asn]) ? $names[(string)$asn] : '';
	$k = isset($kinds[$asn]) ? $kinds[$asn] : array('', '');
	$label = $k[1] !== '' ? $k[1] : ($org !== '' ? $org : 'AS' . $asn);
	return array($label, $k[0], $org);
}

// ---------------------------------------------------------------------------- change markers on the chart
// From the change history (the audit trail): a rule or list switched to Active / Test mode, an update applied, settings saved, protection
// paused or resumed. One marker per kind per hour. Returns a list of array(ts, kind, label), oldest first. Pure.
function gp_dash_events(array $audit, $from, $to) {
	$out = array(); $seen = array();
	foreach ($audit as $e) {
		if (!is_array($e)) { continue; }
		$ts = (int)($e['ts'] ?? 0);
		if ($ts < (int)$from || $ts > (int)$to) { continue; }
		$ev = (string)($e['event'] ?? '');
		$old = $e['old'] ?? null; $new = $e['new'] ?? null;
		$kind = ''; $label = '';
		if (($ev === 'rule_update' || $ev === 'rule_create') && is_array($new) && isset($new['mode'])
			&& (!is_array($old) ? $new['mode'] === 'enforce' : (($old['mode'] ?? '') !== $new['mode']))) {
			$kind = 'rule';
			$label = sprintf(gp_t($new['mode'] === 'enforce' ? 'dash_ev_rule_on' : 'dash_ev_rule_test'), (string)($new['name'] ?? $e['key'] ?? ''));
		} elseif ($ev === 'iplist' && is_array($old) && is_array($new) && isset($old['mode'], $new['mode']) && $old['mode'] !== $new['mode']) {
			$kind = 'list';
			$label = sprintf(gp_t($new['mode'] === 'enforce' ? 'dash_ev_list_on' : 'dash_ev_list_test'), (string)($new['name'] ?? $e['key'] ?? ''));
		} elseif ($ev === 'update_apply') {
			$kind = 'update'; $label = gp_t('dash_ev_update');
		} elseif ($ev === 'config' || $ev === 'config_file' || $ev === 'config_reset') {
			$kind = 'settings'; $label = gp_t('dash_ev_settings');
		} elseif ($ev === 'killswitch') {
			$kind = 'kill'; $label = gp_t(!empty($new) ? 'dash_ev_paused' : 'dash_ev_resumed');
		}
		if ($kind === '') { continue; }
		$slot = $kind . ':' . intdiv($ts, 3600) . ($kind === 'rule' || $kind === 'list' ? ':' . $label : '');
		if (isset($seen[$slot])) { continue; }
		$seen[$slot] = true;
		$out[] = array($ts, $kind, $label);
	}
	usort($out, function ($a, $b) { return $a[0] <=> $b[0]; });
	return $out;
}

// Change markers grouped for drawing: events in the chart's range, by their x, merged while closer than GP_DASH_EVENT_MERGE to the first
// marker of their group. Returns a list of array('x' => x of the group (the middle of its first and last change), 'events' => list). Pure.
define('GP_DASH_EVENT_MERGE', 60);
function gp_dash_event_groups(array $events, $t0, $n, $left, $slot) {
	$groups = array();
	foreach ($events as $ev) {
		$i = intdiv((int)$ev[0] - (int)$t0, 3600);
		if ($i < 0 || $i >= $n) { continue; }
		$x = round($left + ($i + 0.5) * $slot, 1);
		$g = count($groups) - 1;
		if ($g >= 0 && $x - $groups[$g]['x0'] < GP_DASH_EVENT_MERGE) { $groups[$g]['events'][] = $ev; $groups[$g]['x1'] = $x; continue; }
		$groups[] = array('x0' => $x, 'x1' => $x, 'events' => array($ev));
	}
	$out = array();
	foreach ($groups as $g) { $out[] = array('x' => round(($g['x0'] + $g['x1']) / 2, 1), 'events' => $g['events']); }
	return $out;
}

// The short label drawn on the chart (the full one is in the list under it and in the marker's title).
function gp_dash_event_short($label, $max = 22) {
	$label = (string)$label;
	if (function_exists('mb_strlen') ? mb_strlen($label, 'UTF-8') <= $max : strlen($label) <= $max) { return $label; }
	return rtrim(function_exists('mb_substr') ? mb_substr($label, 0, $max - 1, 'UTF-8') : substr($label, 0, $max - 1)) . "\u{2026}";
}

// The Request log at one hour (the bar a click opens).
function gp_dash_hour_link($t) {
	return 'index.php?r=logs&amp;date=' . date('Ymd', (int)$t) . '&amp;t=' . date('H:00', (int)$t);
}

// "People and bots, per hour": stacked bars (people, bots let through, bots stopped), a dashed line for the same hour last week (24 h view
// only), event markers, and one link per hour to the Request log ($links false: no links, the Demo role). Each hour carries its numbers in
// data attributes for the tooltip (the inline script of gp_dash_chart_script) and in a <title> without the script. $lastweek: 24 totals or array().
function gp_dash_people_chart(array $buckets, array $lastweek, array $events, $days, $uid, $links = true, $now = null) {
	if (!$buckets) { return ''; }
	$now = $now === null ? time() : (int)$now;
	$W = 960; $H = 300; $L = 46; $R = 12; $T = 34; $B = 30;
	$pw = $W - $L - $R; $ph = $H - $T - $B;
	$n = count($buckets);
	$lw = (!$days && count($lastweek) === $n) ? array_values($lastweek) : array();
	$partial_i = ((int)$buckets[$n - 1]['t'] === intdiv($now, 3600) * 3600) ? $n - 1 : -1;
	$max = 1;
	foreach ($buckets as $b) { $max = max($max, (int)($b['n'] ?? 0)); }
	foreach ($lw as $v) { $max = max($max, (int)$v); }
	$top = gp_dash_nice_max($max);
	$slot = $pw / $n;
	$bw = max(1.0, $slot * ($days ? 0.8 : 0.66));
	$u = gp_e($uid);
	$svg = '<svg class="gp-dchart gp-pchart" viewBox="0 0 ' . $W . ' ' . $H . '" role="group" aria-labelledby="pch-t-' . $u . '" data-pchart="' . $u . '">'
		. '<title id="pch-t-' . $u . '">' . gp_e(gp_t($days ? 'dash_pc_title_7d' : 'dash_pc_title_24h')) . '</title>';
	foreach (array(0, 0.25, 0.5, 0.75, 1) as $f) {
		$y = $T + $ph - $ph * $f;
		$svg .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y, 1) . '" y2="' . round($y, 1) . '" class="gp-dchart-grid"/>'
			. '<text x="' . ($L - 6) . '" y="' . round($y + 3.5, 1) . '" class="gp-dchart-tick" text-anchor="end">' . gp_e(gp_dash_short($top * $f)) . '</text>';
	}
	$svg .= '<text x="2" y="12" class="gp-dchart-unit">' . gp_e(gp_t('dash_main_unit')) . '</text>';
	$prev_day = '';
	$line = array();
	$t0 = (int)$buckets[0]['t'];
	foreach ($buckets as $i => $b) {
		$x = $L + $i * $slot + ($slot - $bw) / 2;
		$t = (int)$b['t'];
		list($people, $unv, $pass, $stop) = gp_dash_bucket_split($b);
		$when = date($days ? 'D M j, H:00' : 'H:00', $t) . '–' . date('H:00', $t + 3600);
		$lwv = $lw ? (int)$lw[$i] : null;
		$title = $when . ($i === $partial_i ? ' (' . gp_t('dash_chart_partial') . ')' : '') . ': ' . gp_t('dash_pc_people') . ' ' . gp_num($people) . ', '
			. gp_t('dash_pc_unv') . ' ' . gp_num($unv) . ', ' . gp_t('dash_pc_pass') . ' ' . gp_num($pass) . ', ' . gp_t('dash_pc_stop') . ' ' . gp_num($stop)
			. ($lwv !== null ? ', ' . gp_t('dash_pc_lastweek') . ' ' . gp_num($lwv) : '');
		$attrs = ' class="gp-pc-hour' . ($i === $partial_i ? ' gp-pc-partial' : '') . '" data-when="' . gp_e($when) . '" data-people="' . $people . '" data-unv="' . $unv . '" data-pass="' . $pass . '" data-stop="' . $stop . '"'
			. ($lwv !== null ? ' data-lw="' . $lwv . '"' : '') . ($i === $partial_i ? ' data-partial="1"' : '');
		$svg .= $links ? '<a href="' . gp_dash_hour_link($t) . '"' . $attrs . ($days ? ' tabindex="-1"' : '') . ' aria-label="' . gp_e($title) . '">'
			// P5: without the links (the Demo role) each hour is still a named keyboard stop that shows its numbers (axe scrollable-region-focusable on the phone).
			: '<g' . $attrs . ' tabindex="' . ($days ? '-1' : '0') . '" role="img" aria-label="' . gp_e($title) . '">';
		$svg .= '<title>' . gp_e($title) . '</title>';
		// A transparent full-height target, so a thin or empty hour is still easy to hover, tap or click.
		$svg .= '<rect x="' . round($L + $i * $slot, 2) . '" y="' . $T . '" width="' . round($slot, 2) . '" height="' . $ph . '" class="gp-pc-hit"/>';
		$y = $T + $ph;
		foreach (array(array($people, 'people'), array($unv, 'unv'), array($pass, 'pass'), array($stop, 'stop')) as $seg) {
			if ($seg[0] <= 0) { continue; }
			$h = $ph * $seg[0] / $top;
			$y -= $h;
			$svg .= '<rect x="' . round($x, 2) . '" y="' . round($y, 2) . '" width="' . round($bw, 2) . '" height="' . round($h, 2) . '" class="gp-pc-' . $seg[1] . '"/>';
		}
		$svg .= $links ? '</a>' : '</g>';
		if ($lwv !== null) { $line[] = round($x + $bw / 2, 2) . ',' . round($T + $ph - $ph * $lwv / $top, 2); }
		$lab = '';
		if ($days) { $d = date('M j', $t); if ($d !== $prev_day && date('G', $t) === '0' && $i < $n - 6) { $lab = $d; } if ($d !== $prev_day) { $prev_day = $d; } }
		elseif ($i % 4 === 0 && $i < $n - 2) { $lab = date('H:00', $t); }
		if ($i === $partial_i) { $lab = gp_t('dash_now'); }
		if ($lab !== '') { $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($H - 10) . '" class="gp-dchart-tick' . ($i === $partial_i ? ' gp-dchart-now' : '') . '" text-anchor="middle">' . gp_e($lab) . '</text>'; }
	}
	if (count($line) > 1) { $svg .= '<polyline points="' . implode(' ', $line) . '" class="gp-pc-lastweek"/>'; }
	// Event markers: a dashed rule at the hour and a short label above the plot. Markers closer than GP_DASH_EVENT_MERGE (in chart units,
	// about pixels at full width) merge into one marker labelled "N changes" (2026.11.47); its tooltip lists every change. A label goes to
	// the first of two rows where it touches no other label (its width estimated from its length); with both rows taken the marker has no
	// label (the tooltip and the list under the chart still name it).
	$used = array(array(), array());
	foreach (gp_dash_event_groups($events, $t0, $n, $L, $slot) as $grp) {
		$x = $grp['x'];
		$cnt = count($grp['events']);
		$short = $cnt > 1 ? sprintf(gp_t('dash_ev_n'), gp_num($cnt)) : gp_dash_event_short($grp['events'][0][2]);
		$lines = array();
		foreach ($grp['events'] as $ev) { $lines[] = date($days ? 'D H:i' : 'H:i', (int)$ev[0]) . ' ' . $ev[2]; }
		$tw = 7.4 * (function_exists('mb_strlen') ? mb_strlen($short, 'UTF-8') : strlen($short)) + 10;
		$anchor = $x + $tw > $W ? 'end' : 'start';
		$span = $anchor === 'start' ? array($x, $x + $tw) : array($x - $tw, $x);
		$row = null;
		foreach (array(0, 1) as $r) {
			$free = true;
			foreach ($used[$r] as $u) { if ($span[0] < $u[1] + 6 && $span[1] > $u[0] - 6) { $free = false; break; } }
			if ($free) { $row = $r; break; }
		}
		if ($row !== null) { $used[$row][] = $span; }
		$ty = $row === 1 ? 32 : 22;
		$hx = $row === null ? array($x - 7, $x + 7) : array(min($span[0], $x - 7), max($span[1], $x + 7));
		$svg .= '<g class="gp-pc-event' . ($cnt > 1 ? ' gp-pc-event-multi' : '') . '" data-event="' . gp_e($cnt > 1 ? 'multi' : $grp['events'][0][1]) . '" data-count="' . $cnt . '">'
			. '<title>' . gp_e(implode("\n", $lines)) . '</title>'
			. '<line x1="' . $x . '" x2="' . $x . '" y1="' . ($ty + 2) . '" y2="' . ($T + $ph) . '" class="gp-pc-event-line"/>'
			. '<circle cx="' . $x . '" cy="' . ($ty + 2) . '" r="' . ($cnt > 1 ? 4 : 3) . '" class="gp-pc-event-dot"/>'
			. ($row === null ? '' : '<text x="' . ($anchor === 'start' ? $x + 5 : $x - 5) . '" y="' . $ty . '" class="gp-pc-event-text" text-anchor="' . $anchor . '">' . gp_e($short) . '</text>')
			// The hover / focus / tap target of the tooltip: the label band above the plot only, so the hour bars keep their own.
			. '<rect x="' . round($hx[0], 1) . '" y="' . ($ty - 12) . '" width="' . round($hx[1] - $hx[0], 1) . '" height="' . min(16, $T - ($ty - 12)) . '" class="gp-pc-ev-hit" tabindex="0" role="group"'
			. ' aria-label="' . gp_e($short . ': ' . implode('; ', $lines)) . '" data-label="' . gp_e($short) . '" data-lines="' . gp_e(implode("\n", $lines)) . '"/></g>';
	}
	return $svg . '</svg>';
}

function gp_dash_people_legend($with_lastweek, $with_events) {
	$h = '<ul class="gp-dlegend gp-pc-legend">'
		. '<li><span class="gp-dlegend-sw gp-pc-sw-people"></span>' . gp_e(gp_t('dash_pc_people')) . '</li>'
		. '<li><span class="gp-dlegend-sw gp-pc-sw-unv"></span>' . gp_e(gp_t('dash_pc_unv')) . '</li>'
		. '<li><span class="gp-dlegend-sw gp-pc-sw-pass"></span>' . gp_e(gp_t('dash_pc_pass')) . '</li>'
		. '<li><span class="gp-dlegend-sw gp-pc-sw-stop"></span>' . gp_e(gp_t('dash_pc_stop')) . '</li>';
	if ($with_lastweek) { $h .= '<li><span class="gp-pc-sw-lastweek"></span>' . gp_e(gp_t('dash_pc_lastweek')) . '</li>'; }
	if ($with_events) { $h .= '<li><span class="gp-pc-sw-event"></span>' . gp_e(gp_t('dash_pc_events')) . '</li>'; }
	return $h . '</ul>';
}

// ---------------------------------------------------------------------------- biggest bots
// The status of a bot family from its counts: array(code, css class, lang key). stopped / would / allowed, whichever is largest. Pure.
function gp_dash_family_status(array $f) {
	$a = (int)($f[2] ?? 0); $s = (int)($f[3] ?? 0); $m = (int)($f[4] ?? 0);
	if ($s >= $m && $s >= $a && $s > 0) { return array('stopped', 'gp-badge-bad', 'dash_fam_stopped'); }
	if ($m >= $a && $m > 0) { return array('would', 'gp-badge-warn', 'dash_fam_would'); }
	return array('allowed', 'gp-badge-off', 'dash_fam_allowed');
}

// The Request log of one bot family: the browser-name text it was grouped by (a rule value, a tool name, "Chrome/120").
function gp_dash_family_link(array $f) {
	$q = (string)($f[7] ?? '');
	return 'index.php?r=logs' . ($q !== '' ? '&amp;ua=' . gp_u($q) : '');
}

// The attention items: the open alerts in plain words, each with the buttons that fix it. array(alert, text, buttons) where a button is
// array('link', label, href) or array('post', label, route, fields, confirm). Buttons the role may not use are left out. Pure.
function gp_dash_attention(array $alerts, $role) {
	$out = array();
	foreach ($alerts as $al) {
		$id = (string)($al['id'] ?? '');
		$key = (string)($al['key'] ?? '');
		$plain = gp_t('att_' . $key);
		$text = $plain !== 'att_' . $key ? sprintf($plain, (string)($al['detail'] ?? '')) : gp_t($key) . (($al['detail'] ?? '') !== '' ? ' — ' . $al['detail'] : '');
		$btn = array();
		if (strncmp($id, 'feed_failing_', 13) === 0 && gp_acl_allows($role, 'iplists', 'POST')) {
			$fid = substr($id, 13);
			$btn[] = array('post', gp_t('att_retry'), 'iplists', array('do' => 'feed_update', 'id' => $fid), '');
			$name = (string)preg_replace('/ \(\d+x\)$/', '', (string)($al['detail'] ?? ''));      // the alert's detail is "name (3x)"
			$btn[] = array('post', gp_t('att_remove_list'), 'iplists', array('do' => 'feed_delete', 'id' => $fid), sprintf(gp_t('feed_delete_confirm'), $name !== '' ? $name : $fid));
		}
		if ($id === 'clf_ineligible' && gp_acl_allows($role, 'labels', 'GET')) { $btn[] = array('link', gp_t('att_mark_customers'), 'index.php?r=labels'); }
		$link = (string)($al['link'] ?? '');
		if ($link !== '' && gp_acl_allows($role, preg_split('/[&#]/', $link)[0], 'GET')) { $btn[] = array('link', gp_t('al_open'), 'index.php?r=' . $link); }
		$out[] = array($al, $text, $btn);
	}
	return $out;
}

// The chart tooltip: plain, about 2 KB, printed only by the dashboard views (the panel serves no .js files: assets/ is css and fonts only).
// Progressive enhancement: without it every hour still has its <title>, its link, and the numbers table under the chart.
// Mouse: hover shows the numbers, a click follows the link. Touch: the first tap shows the numbers (with a link), a second tap follows it.
// Keyboard: focus shows them; Esc hides them.
function gp_dash_chart_script() {
	return <<<'JS'
<script data-gp="dash-chart">
(function () {
	'use strict';
	var L = document.getElementById('gp-pc-words');
	if (!L) { return; }
	var W = JSON.parse(L.textContent || '{}');
	var touch = false, shown = null;
	var fmt = function (n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); };
	var tip = function (wrap) {
		var t = wrap.querySelector('.gp-pc-tip');
		if (!t) { t = document.createElement('div'); t.className = 'gp-pc-tip'; t.setAttribute('role', 'status'); t.hidden = true; wrap.appendChild(t); }
		return t;
	};
	var hide = function () { document.querySelectorAll('.gp-pc-tip').forEach(function (t) { t.hidden = true; }); if (shown) { shown.classList.remove('gp-pc-on'); } shown = null; };
	var show = function (h) {
		var wrap = h.closest('.gp-pchart-wrap'); if (!wrap) { return; }
		var t = tip(wrap), d = h.dataset, rows = [[W.people, d.people], [W.unv, d.unv || 0], [W.pass, d.pass], [W.stop, d.stop]];
		if (d.lw !== undefined) { rows.push([W.lastweek, d.lw]); }
		t.textContent = '';
		var b = document.createElement('b'); b.textContent = d.when + (d.partial ? ' (' + W.partial + ')' : ''); t.appendChild(b);
		var dl = document.createElement('dl');
		rows.forEach(function (r) { var dt = document.createElement('dt'); dt.textContent = r[0]; var dd = document.createElement('dd'); dd.textContent = fmt(r[1]); dl.appendChild(dt); dl.appendChild(dd); });
		t.appendChild(dl);
		var href = h.getAttribute('href');
		if (href) { var a = document.createElement('a'); a.href = href; a.textContent = W.open; t.appendChild(a); }
		t.hidden = false;
		var wr = wrap.getBoundingClientRect(), hr = h.getBoundingClientRect();
		var x = hr.left - wr.left + wrap.scrollLeft + hr.width / 2 - t.offsetWidth / 2;
		t.style.left = Math.max(wrap.scrollLeft, Math.min(x, wrap.scrollLeft + wr.width - t.offsetWidth)) + 'px';
		t.style.top = Math.max(0, hr.top - wr.top - t.offsetHeight + 24) + 'px';
		if (shown) { shown.classList.remove('gp-pc-on'); }
		shown = h; h.classList.add('gp-pc-on');
	};
	// Binds the charts on the page once each; again when a tab panel is drawn from its <template> (PF-3: the 7-day chart).
	var fresh = function (sel) { return Array.prototype.filter.call(document.querySelectorAll(sel), function (x) { if (x.hasAttribute('data-gp-bound')) { return false; } x.setAttribute('data-gp-bound', ''); return true; }); };
	var bindHours = function () { fresh('.gp-pc-hour').forEach(function (h) {
		h.addEventListener('pointerdown', function (e) { touch = e.pointerType !== 'mouse'; });
		h.addEventListener('mouseenter', function () { if (!touch) { show(h); } });
		h.addEventListener('focus', function () { show(h); });
		h.addEventListener('click', function (e) { if (touch && shown !== h) { e.preventDefault(); show(h); } });
	}); };
	// A change marker: its changes, one per line (a merged marker lists each one).
	var showEv = function (h) {
		var wrap = h.closest('.gp-pchart-wrap'); if (!wrap) { return; }
		var t = tip(wrap); t.textContent = '';
		var b = document.createElement('b'); b.textContent = h.getAttribute('data-label') || ''; t.appendChild(b);
		var ul = document.createElement('ul');
		(h.getAttribute('data-lines') || '').split('\n').forEach(function (l) { if (l) { var li = document.createElement('li'); li.textContent = l; ul.appendChild(li); } });
		t.appendChild(ul); t.hidden = false;
		var wr = wrap.getBoundingClientRect(), hr = h.getBoundingClientRect();
		var x = hr.left - wr.left + wrap.scrollLeft + hr.width / 2 - t.offsetWidth / 2;
		t.style.left = Math.max(wrap.scrollLeft, Math.min(x, wrap.scrollLeft + wr.width - t.offsetWidth)) + 'px';
		t.style.top = Math.max(0, hr.bottom - wr.top + 4) + 'px';
		if (shown) { shown.classList.remove('gp-pc-on'); }
		shown = h;
	};
	var bind = function () {
	bindHours();
	fresh('.gp-pc-ev-hit').forEach(function (h) {
		h.addEventListener('pointerdown', function (e) { touch = e.pointerType !== 'mouse'; });
		h.addEventListener('mouseenter', function () { if (!touch) { showEv(h); } });
		h.addEventListener('focus', function () { showEv(h); });
		h.addEventListener('click', function () { showEv(h); });
	});
	fresh('.gp-pchart-wrap').forEach(function (w) {
		w.scrollLeft = w.scrollWidth;          // a narrow screen scrolls the chart: start at the latest hours
		w.addEventListener('mouseleave', function () { if (!touch) { hide(); } });
	});
	};
	bind();
	document.addEventListener('gp-tabchange', function () { hide(); bind(); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });
	document.addEventListener('click', function (e) { if (shown && !e.target.closest('.gp-pc-hour') && !e.target.closest('.gp-pc-ev-hit') && !e.target.closest('.gp-pc-tip')) { hide(); } });
})();
</script>
JS;
}

// The words the tooltip uses, as JSON in a data block (the script itself has no strings).
function gp_dash_chart_words() {
	$w = array('people' => gp_t('dash_pc_people'), 'unv' => gp_t('dash_pc_unv'), 'pass' => gp_t('dash_pc_pass'), 'stop' => gp_t('dash_pc_stop'), 'lastweek' => gp_t('dash_pc_lastweek'),
		'partial' => gp_t('dash_chart_partial'), 'open' => gp_t('dash_pc_open'));
	return '<script type="application/json" id="gp-pc-words">' . json_encode($w, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
}
