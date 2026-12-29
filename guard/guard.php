<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }

// Request flow and decision logic.
// Superglobals are read in exactly one place (the facts step of gv_run).
// Everything below that point receives explicit parameters, so scoring,
// CIDR matching and client-IP resolution stay pure and unit-testable.

require_once __DIR__ . '/redis.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/challenge.php';
require_once __DIR__ . '/outcome.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/iplist.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/confirm.php';

// --------------------------------------------------------------------------
// Configuration
// --------------------------------------------------------------------------

// Staff bypass (2026.12.05). Bounds of staff.ttl, in seconds; the overlay whitelist repeats them.
if (!defined('GV_STAFF_TTL_MIN')) { define('GV_STAFF_TTL_MIN', 300); }
if (!defined('GV_STAFF_TTL_MAX')) { define('GV_STAFF_TTL_MAX', 604800); }

// Merge a loaded config over the shipped defaults so a partial or damaged
// config file can never produce a missing-key notice in the request path.
function gv_cfg_defaults(array $cfg) {
	$d = array(
		'secret'           => 'CHANGE_ME',
		'cookie_name'      => '_gv',
		'token_ttl'        => 604800,
		'nonce_ttl'        => 120,
		'hard_block_score' => 60,
		'honeypot_path'    => '/old-archive',
		// How long an honeypot hit marks a client that has no device id by its IPv4 address (seconds). An IPv4 address can be one of thousands behind
		// a carrier's NAT, so the mark is short; a client WITH a device id is marked by the device for 7 days, an IPv6 client by its /64.
		'honeypot_ip_ttl'  => 3600,
		'exempt_paths'     => array(),
		'exempt_params'    => array(),
		'known_bots'       => array(),
		'preview_bots'     => array(),
		// exempt_params only count on these exact paths: the front controller. On
		// any other path (an SEO URL) the parameter is something the client added.
		'exempt_params_paths' => array('/', '/index.php'),
		'cdn_ranges'       => array(),
		// Ranges written by an IP feed (panel: IP lists -> Feeds, destination "trusted CDN ranges"). Kept apart from cdn_ranges so a
		// feed never touches what the operator typed; the request path trusts the union of both.
		'cdn_ranges_feed'  => array(),
		'log_dir'          => dirname(__DIR__) . '/logs',
		// Where the panel keeps its runtime data (users.json, audit.jsonl, jobs-seen.json, the sign-in counters). '' = <install>/data/panel, a
		// directory that is not exposed by the symlink that publishes panel/. Set an absolute path to move it elsewhere (file only, never the panel).
		'panel_data_dir'   => '',
		// Log storage. log_skip_paths: path prefixes never written to the log
		// (the guard still decides for them). The rest is read by
		// scripts/guard-logrotate.sh (retention, total size cap) and by the
		// logger (min free space, 0 = off).
		'log_skip_paths'   => array(),
		// The admin panel's own page views are not traffic: its URL prefix (written by the panel into <log_dir>/.panel-path) is
		// left out of the log. log_sample.exempt: the share (0..1) of EXEMPT requests (payment callbacks, APIs) that is logged;
		// 1 = all, 0 = none. log_write_timeout_ms: how long one log append may wait for the file lock before the row is dropped
		// (counted in guard-errors.log); the request is never held longer.
		'log_skip_panel'   => true,
		// log_skip_ips: client addresses (IPv4 / IPv6, single or CIDR, at most 200) whose requests are decided as always but never written to the
		// log, e.g. the operator's own network. Compiled once into guard/logskip.cache.php; free while the list is empty.
		'log_skip_ips'     => array(),
		// log_skip_params: like exempt_params (same shape, same prefix match, same exempt_params_paths) but it only keeps the request out of the LOG:
		// the request is decided as always. e.g. 'route' => array('newcheckout/shipping/save') for a route behind /index.php. Default empty: no work per request.
		'log_skip_params'  => array(),
		// log_redact_params: query-string parameters whose VALUE is replaced by *** before the request is logged (reset tokens, gateway
		// references, e-mail addresses ...). Matched case-insensitively on the decoded name; name[...] counts as name.
		'log_redact_params' => array('token', 'key', 'password', 'pass', 'pwd', 'secret', 'code', 'authority', 'refid', 'resnum', 'trackingcode', 'email', 'mobile', 'phone'),
		'log_sample'       => array('exempt' => 1.0),
		'log_write_timeout_ms' => 50,
		'log_retention_days' => 60,
		'log_max_mb'       => 0,
		'log_min_free_mb'  => 200,
		// scripts/guard-logrotate.sh deletes archives for the free-disk floor ONLY when log_floor_delete is on, and never an
		// archive newer than log_floor_keep_days (the disk is shared with the whole server).
		'log_floor_delete' => false,
		'log_floor_keep_days' => 7,
		'ml_weight'        => 0.4,
		'clf_weight'       => 0.5,
		'holdout_pct'      => 0,
		'holdout_salt'     => 'CHANGE_ME_TOO',
		'capture_outcomes' => false,
		// Staff bypass (2026.12.05): ttl is how long the _gvs cookie set by guard/integrations/opencart-staff.php lasts. The secret is not
		// here: it lives in guard/staff.key.php (gv_staff_key_read), written by the panel and never shown by it.
		'staff'            => array('ttl' => 43200),
		'bot_suffixes'     => array(
			'googlebot'             => array('.googlebot.com', '.google.com'),
			'adsbot-google'         => array('.googlebot.com', '.google.com'),
			'mediapartners-google'  => array('.googlebot.com', '.google.com'),
			'google-inspectiontool' => array('.googlebot.com', '.google.com'),
			'storebot-google'       => array('.googlebot.com', '.google.com'),
			'googleother'           => array('.googlebot.com', '.google.com'),
			'bingbot'               => array('.search.msn.com'),
			'adidxbot'              => array('.search.msn.com'),
			'bingpreview'           => array('.search.msn.com'),
			'applebot'              => array('.applebot.apple.com'),
		),
		// Known bots verified by the network they crawl from instead of reverse DNS (2026.12.07): name => list of AS numbers. Meta's
		// crawlers publish no PTR names to check; they crawl from AS32934 only. Read in the request path from geo/asn.bin (gv_bot_asn_verdict).
		'bot_asns'         => array(
			'meta-webindexer'     => array(32934),
			'facebookexternalhit' => array(32934),
			'facebookcatalog'     => array(32934),
			'meta-externalads'    => array(32934),
		),
		// Known bots verified by the IP range list their operator publishes (2026.12.10): name => the list's URL. The list is downloaded
		// by an auto-updated list (panel/feeds.php, destination "bot") into lists/botrange-<hash>.txt and read here (gv_bot_range_verdict).
		// No list (never downloaded or pasted) or an unreadable one: fail closed (BOT_RANGES_MISSING). A list of any age keeps working.
		'bot_ranges'       => array(
			'claudebot'        => 'https://claude.com/crawling/bots.json',
			'claude-searchbot' => 'https://claude.com/crawling/bots.json',
			'claude-user'      => 'https://claude.com/crawling/bots.json',
			'gptbot'           => 'https://openai.com/gptbot.json',
			'oai-searchbot'    => 'https://openai.com/searchbot.json',
			'chatgpt-user'     => 'https://openai.com/chatgpt-user.json',
			'perplexitybot'    => 'https://www.perplexity.ai/perplexitybot.json',
			'perplexity-user'  => 'https://www.perplexity.ai/perplexity-user.json',
		),
	);
	foreach ($d as $k => $v) {
		if (!isset($cfg[$k])) { $cfg[$k] = $v; }
	}
	$enforce = array('block' => false, 'challenge' => false, 'ratelimit' => false);
	if (!isset($cfg['enforce']) || !is_array($cfg['enforce'])) { $cfg['enforce'] = array(); }
	$cfg['enforce'] = array_merge($enforce, $cfg['enforce']);
	// Phase 2 signals merge exactly like enforce, so a Phase 1 config file
	// without them keeps working and stays in shadow.
	$signals = array('reputation' => false, 'ml' => false, 'clf' => false);
	if (!isset($cfg['signals']) || !is_array($cfg['signals'])) { $cfg['signals'] = array(); }
	$cfg['signals'] = array_merge($signals, $cfg['signals']);
	$limits = array('window' => 300, 'device' => 150, 'ip_ua' => 400, 'ip' => 1200, 'bot' => 600,
		'mint' => 300, 'device_hour' => 400, 'device_day' => 1500, 'preview' => 20,
		'bot_unverified' => 300, 'v6_mint_prefix' => 64);
	if (!isset($cfg['limits']) || !is_array($cfg['limits'])) { $cfg['limits'] = array(); }
	$cfg['limits'] = array_merge($limits, $cfg['limits']);
	// Challenge hardening. pow_bits is the proof-of-work difficulty (0 disables it);
	// bind_ip ties a nonce to the IP it was issued to.
	// trust_headers restores the old rule where only a GET that asks for HTML
	// is challenged; see gv_is_gate.
	// observe_tokens: while the challenge is not served, give a token-less HTML page view an OBSERVE token (level o): a
	// device id and nothing else (guard/challenge.php). pct: the share (0-100) of visitors the guard's OWN challenge
	// (enforce.challenge and the headless escalation) is served to; the rest are logged as monitor-only (SH_CANARY).
	// Rules, IP lists and temporary overrides are never affected. Defaults: off and 100, the behaviour before both existed.
	// ignored_max / ignored_window (2026.12.04): more than ignored_max token-less page navigations from one address + User-Agent
	// within ignored_window seconds, none of them followed by a solved check, send that client to a CAPTCHA (CHAL_IGNORED; only
	// logged as SH_CHAL_IGNORED outside the challenge share or in monitor mode). 0 = off: no counter, no read, no reason.
	// app_status (2026.12.45): the HTTP status of the check page and the CAPTCHA page for a page view inside an Android app (gv_app_status):
	// 'test' = 200 for one half of these visitors and 503 for the other, '200', '503'. Everybody else always gets 503.
	$challenge = array('pow_bits' => 16, 'bind_ip' => true, 'trust_headers' => false,
		'gate_post' => false, 'test_key' => '', 'observe_tokens' => false, 'pct' => 100,
		'ignored_max' => 0, 'ignored_window' => 3600, 'app_status' => 'test');
	if (!isset($cfg['challenge']) || !is_array($cfg['challenge'])) { $cfg['challenge'] = array(); }
	$cfg['challenge'] = array_merge($challenge, $cfg['challenge']);
	if (!is_bool($cfg['challenge']['observe_tokens'])) { $cfg['challenge']['observe_tokens'] = (bool)filter_var($cfg['challenge']['observe_tokens'], FILTER_VALIDATE_BOOLEAN); }
	$cpct = $cfg['challenge']['pct'];
	$cfg['challenge']['pct'] = ((is_int($cpct) || (is_string($cpct) && ctype_digit($cpct))) && (int)$cpct >= 0 && (int)$cpct <= 100) ? (int)$cpct : 100;
	$cim = $cfg['challenge']['ignored_max'];
	$cfg['challenge']['ignored_max'] = ((is_int($cim) || (is_string($cim) && ctype_digit($cim))) && (int)$cim >= 0 && (int)$cim <= 100000) ? (int)$cim : 0;
	$ciw = $cfg['challenge']['ignored_window'];
	$cfg['challenge']['ignored_window'] = ((is_int($ciw) || (is_string($ciw) && ctype_digit($ciw))) && (int)$ciw >= 60 && (int)$ciw <= 86400) ? (int)$ciw : 3600;
	$cas = $cfg['challenge']['app_status'];
	$cfg['challenge']['app_status'] = (is_scalar($cas) && in_array((string)$cas, array('test', '200', '503'), true)) ? (string)$cas : 'test';
	$redis = array('host' => '127.0.0.1', 'port' => 6379, 'socket' => '',
		'username' => '', 'password' => '', 'db' => 0, 'prefix' => '',
		'timeout' => 0.05, 'breaker_ttl' => 5);
	if (!isset($cfg['redis']) || !is_array($cfg['redis'])) { $cfg['redis'] = array(); }
	$cfg['redis'] = array_merge($redis, $cfg['redis']);
	// The reading allowance (guard/allowance.php, 2026.12.42). mode: off | preview | on; the guard does something only when it is "on".
	// allowance.free_*: the free part at most, whatever was measured (0 = no cap; used by the panel's job). watcher_*: the whole allowance of a price watcher. pool: how many free parts the devices that are new today share at one address
	// where people's visits overlap. listing_sections: the first parts of the addresses that are lists of products.
	$allowance = array('mode' => 'preview', 'free_products' => 60, 'free_listings' => 0, 'buy1' => 60, 'buy2' => 50, 'buy3' => 40, 'watcher_products' => 10, 'watcher_listings' => 10, 'pool' => 5,
		'listing_sections' => array('category', 'categories', 'search', 'manufacturer', 'manufacturers', 'brand', 'brands', 'special', 'specials', 'offers', 'latest', 'tag'));
	if (!isset($cfg['allowance']) || !is_array($cfg['allowance'])) { $cfg['allowance'] = array(); }
	foreach ($allowance as $k => $v) {
		$cur = $cfg['allowance'][$k] ?? null;
		if (is_int($v)) { $ok = (is_int($cur) || (is_string($cur) && ctype_digit($cur))) && (int)$cur <= 10000 && (int)$cur >= 0; $cfg['allowance'][$k] = $ok ? (int)$cur : $v; }
		elseif (is_array($v)) { $cfg['allowance'][$k] = is_array($cur) ? array_values(array_map('strtolower', array_filter($cur, 'is_string'))) : $v; }
		else { $cfg['allowance'][$k] = in_array($cur, array('off', 'preview', 'on'), true) ? $cur : $v; }
	}
	$strings = array(
		'lang'     => 'en',
		'dir'      => 'ltr',
		'title'    => 'Please wait a moment...',
		'sub'      => 'We are checking your browser.',
		'noscript' => 'Please enable JavaScript and cookies to continue.',
		'failed'   => 'We could not verify your browser.',
		'retry'    => 'Try again',
		'nocookie' => 'Your browser is not keeping cookies. Please enable cookies for this site and try again.',
		// The image CAPTCHA page (guard/captcha.php).
		'cap_title' => 'Please confirm you are human',
		'cap_sub'  => 'Type the characters you see in the picture.',
		'cap_label' => 'Characters',
		'cap_submit' => 'Continue',
		'cap_new'  => 'New image',
		'cap_wrong' => 'That is not right. Please try again.',
		'cap_failed' => 'The check failed. Please get a new image.',
		'cap_expired' => 'The image has expired. Please get a new one.',
	);
	if (!isset($cfg['strings']) || !is_array($cfg['strings'])) { $cfg['strings'] = array(); }
	$cfg['strings'] = array_merge($strings, $cfg['strings']);
	// config.php is hand-edited and nothing validated it: a typo in a limit either
	// blocked everybody ('device' => 0) or silently switched counting off (a
	// window Redis rejects). A limit that is not a positive whole number falls
	// back to its default, and so does a lifetime.
	foreach ($limits as $k => $v) {
		$cur = isset($cfg['limits'][$k]) ? $cfg['limits'][$k] : $v;
		$cfg['limits'][$k] = ((is_int($cur) || (is_string($cur) && ctype_digit($cur))) && (int)$cur >= 1) ? (int)$cur : $v;
	}
	if (!in_array($cfg['limits']['v6_mint_prefix'], array(48, 56, 64), true)) { $cfg['limits']['v6_mint_prefix'] = 64; }
	foreach (array('token_ttl' => 604800, 'nonce_ttl' => 120, 'honeypot_ip_ttl' => 3600) as $k => $v) {
		$cur = isset($cfg[$k]) ? $cfg[$k] : $v;
		$cfg[$k] = ((is_int($cur) || (is_string($cur) && ctype_digit($cur))) && (int)$cur >= 1) ? (int)$cur : $v;
	}
	// Log storage numbers: retention at least one day, the two MiB limits at
	// least 0 (0 = off). Anything else falls back to the default.
	foreach (array('log_retention_days' => array(60, 1), 'log_max_mb' => array(0, 0), 'log_min_free_mb' => array(200, 0), 'log_floor_keep_days' => array(7, 1)) as $k => $d) {
		$cur = isset($cfg[$k]) ? $cfg[$k] : $d[0];
		$cfg[$k] = ((is_int($cur) || (is_string($cur) && ctype_digit($cur))) && (int)$cur >= $d[1]) ? (int)$cur : $d[0];
	}
	$cfg['log_skip_panel'] = (bool)filter_var($cfg['log_skip_panel'], FILTER_VALIDATE_BOOLEAN);
	$wt = $cfg['log_write_timeout_ms'];
	$cfg['log_write_timeout_ms'] = ((is_int($wt) || (is_string($wt) && ctype_digit($wt))) && (int)$wt <= 2000) ? (int)$wt : 50;
	$ls = (isset($cfg['log_sample']) && is_array($cfg['log_sample'])) ? $cfg['log_sample'] : array();
	$ex = isset($ls['exempt']) ? $ls['exempt'] : 1.0;
	$cfg['log_sample'] = array('exempt' => (is_numeric($ex) && (float)$ex >= 0.0 && (float)$ex <= 1.0) ? (float)$ex : 1.0);
	// GeoIP: 'log' writes the country (and ASN) of every request into the log row.
	// Off by default: the lookup then only runs when a rule needs it.
	if (!isset($cfg['geo']) || !is_array($cfg['geo'])) { $cfg['geo'] = array(); }
	$cfg['geo'] = array_merge(array('log' => false, 'upload_max_mb' => 32), $cfg['geo']);
	if (!is_int($cfg['geo']['upload_max_mb']) && !(is_string($cfg['geo']['upload_max_mb']) && ctype_digit($cfg['geo']['upload_max_mb']))) { $cfg['geo']['upload_max_mb'] = 32; }
	$cfg['geo']['upload_max_mb'] = max(1, min(2048, (int)$cfg['geo']['upload_max_mb']));
	// The image CAPTCHA and the headless signals (guard/captcha.php). 'auto' / 0 = take the value of the level.
	// escalate_score 0 = off. The w_* values are the weights of the headless signals.
	// score / score_mode (2026.12.11): a gated page navigation whose effective score reaches `score` gets the CAPTCHA instead of
	// what it would have been served (allow or the browser check); 0 = off. score_mode 'log' (the default) only logs SH_CAPT_SCORE,
	// 'enforce' serves the CAPTCHA (CAPT_SCORE). gv_score_captcha() has the whole rule.
	// (a literal: this runs on every request. gv_headless_weights_default() holds the same numbers; a test compares them.)
	$cap = array('level' => 2, 'length' => 0, 'charset' => 'auto', 'warp' => 'auto', 'noise' => 'auto', 'overlap' => 'auto',
		'time_limit' => 0, 'max_attempts' => 3, 'ip_budget' => 10, 'ip_window' => 900, 'require_pow' => true,
		'escalate_score' => 0, 'device_budget' => false, 'score' => 0, 'score_mode' => 'log',
		'w_webdriver' => 40, 'w_ua_headless' => 40, 'w_ua_mismatch' => 25, 'w_no_languages' => 15, 'w_no_chrome' => 20, 'w_no_plugins' => 10,
		'w_webgl_soft' => 15, 'w_screen_zero' => 20, 'w_notification' => 15, 'w_too_fast' => 20, 'w_no_input' => 20, 'w_ua_spoof' => 25);
	if (!isset($cfg['captcha']) || !is_array($cfg['captcha'])) { $cfg['captcha'] = array(); }
	$cfg['captcha'] = array_merge($cap, $cfg['captcha']);
	foreach (array('require_pow', 'device_budget') as $bk) { if (!is_bool($cfg['captcha'][$bk])) { $cfg['captcha'][$bk] = (bool)filter_var($cfg['captcha'][$bk], FILTER_VALIDATE_BOOLEAN); } }
	// A hand-edited config.php is validated like the overlay: a score that is not a whole number 0-100 is off, a mode other than
	// 'enforce' is 'log' (the safe side: nobody is shown a CAPTCHA by a typo).
	$csc = $cfg['captcha']['score'];
	$cfg['captcha']['score'] = ((is_int($csc) || (is_string($csc) && ctype_digit($csc))) && (int)$csc >= 0 && (int)$csc <= 100) ? (int)$csc : 0;
	$cfg['captcha']['score_mode'] = ($cfg['captcha']['score_mode'] === 'enforce') ? 'enforce' : 'log';
	// Strong mode (2026.12.29, guard/strong.php). Off unless the owner selects it: anything but exactly 'strong' is classic.
	$strong = array('mode' => 'classic', 'type' => 'shapes', 'pass_ttl' => 21600, 'pass_pages' => 100, 'reject_score' => 40,
		'reject_mode' => 'log', 'pow_bits' => 19, 'group_solves' => 30,
		'w_untrusted' => 30, 'w_no_pointer' => 20, 'w_fast_taps' => 20, 'w_too_quick' => 25, 'w_no_signals' => 20,
		// Several types at once (2026.12.39, guard/captypes.php): fallback_*: the short pass of a browser that says it cannot load a
		// service, and how many of them an address gets an hour; ext_pause: minutes a failing service is left alone; ext_calls: calls at a time.
		'fallback_ttl' => 900, 'fallback_pages' => 10, 'fallback_max' => 20, 'ext_pause' => 5, 'ext_calls' => 5);
	$cfg['captcha'] += $strong + array('default' => '', 'on_classic' => false, 'on_shapes' => false, 'on_text' => false, 'on_arcaptcha' => false, 'on_turnstile' => false, 'on_recaptcha' => false);
	if (!in_array($cfg['captcha']['default'], array('arcaptcha', 'turnstile', 'recaptcha'), true)) { $cfg['captcha']['default'] = ''; }
	foreach (array('on_classic', 'on_shapes', 'on_text', 'on_arcaptcha', 'on_turnstile', 'on_recaptcha') as $bk) { if (!is_bool($cfg['captcha'][$bk])) { $cfg['captcha'][$bk] = (bool)filter_var($cfg['captcha'][$bk], FILTER_VALIDATE_BOOLEAN); } }
	$cfg['captcha']['mode'] = ($cfg['captcha']['mode'] === 'strong') ? 'strong' : 'classic';
	$cfg['captcha']['type'] = ($cfg['captcha']['type'] === 'text') ? 'text' : 'shapes';
	$cfg['captcha']['reject_mode'] = ($cfg['captcha']['reject_mode'] === 'enforce') ? 'enforce' : 'log';
	foreach (array('pass_ttl' => array(300, 604800), 'pass_pages' => array(1, 100000), 'reject_score' => array(0, 200),
		'pow_bits' => array(0, 24), 'group_solves' => array(0, 100000), 'w_untrusted' => array(0, 100), 'w_no_pointer' => array(0, 100),
		'w_fast_taps' => array(0, 100), 'w_too_quick' => array(0, 100), 'w_no_signals' => array(0, 100),
		'fallback_ttl' => array(300, 21600), 'fallback_pages' => array(1, 1000), 'fallback_max' => array(1, 10000), 'ext_pause' => array(1, 120), 'ext_calls' => array(1, 100)) as $k => $r) {
		$v = $cfg['captcha'][$k];
		$cfg['captcha'][$k] = ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int)$v >= $r[0] && (int)$v <= $r[1]) ? (int)$v : $strong[$k];
	}
	$cfg['log_floor_delete'] = (bool)filter_var($cfg['log_floor_delete'], FILTER_VALIDATE_BOOLEAN);
	if (!is_array($cfg['staff'])) { $cfg['staff'] = array(); }
	$sttl = isset($cfg['staff']['ttl']) ? $cfg['staff']['ttl'] : 43200;
	$cfg['staff']['ttl'] = ((is_int($sttl) || (is_string($sttl) && ctype_digit($sttl))) && (int)$sttl >= GV_STAFF_TTL_MIN && (int)$sttl <= GV_STAFF_TTL_MAX) ? (int)$sttl : 43200;
	// 'false' and 'off' are non-empty strings: without this they read as ON.
	foreach (array('enforce', 'signals', 'geo') as $grp) {
		if (!isset($cfg[$grp]) || !is_array($cfg[$grp])) { continue; }
		foreach ($cfg[$grp] as $k => $v) {
			if ($grp === 'geo' && $k === 'upload_max_mb') { continue; }       // a number (MiB), not a switch
			if (!is_bool($v)) { $cfg[$grp][$k] = (bool)filter_var($v, FILTER_VALIDATE_BOOLEAN); }
		}
	}
	foreach (array('exempt_paths', 'exempt_params', 'exempt_params_paths', 'known_bots', 'preview_bots', 'cdn_ranges', 'cdn_ranges_feed', 'bot_suffixes', 'bot_asns', 'bot_ranges', 'log_skip_paths', 'log_skip_ips', 'log_skip_params', 'log_redact_params') as $k) {
		if (!is_array($cfg[$k])) { $cfg[$k] = array(); }
	}
	return $cfg;
}

// --------------------------------------------------------------------------
// Monitoring exclusions (the panel's Dashboard / Live / Logs, and the analyzer's snapshot). Not used on the request path.
// --------------------------------------------------------------------------

// The shipped values: the panel's own page views, the server's own addresses and the enforced allow lists are hidden; exempt traffic and
// verified crawlers are shown. allow_lists = [] means "every ENFORCED allow list"; a list of ids means exactly those lists (monitor or
// enforced). logs_default: Logs applies the exclusions unless the view switches them off (Live and the Dashboard always do).
function gv_monitor_defaults() {
	return array('hide_panel' => true, 'hide_exempt' => false, 'hide_allow' => true, 'allow_lists' => array(), 'hide_server' => true,
		'server_ips' => array(), 'hide_crawlers' => false, 'logs_default' => false);
}

// The effective block: the defaults under whatever the config / overlay set, every value coerced to its type.
function gv_monitor_cfg(array $cfg) {
	$m = gv_monitor_defaults();
	$set = (isset($cfg['monitor']) && is_array($cfg['monitor'])) ? $cfg['monitor'] : array();
	foreach ($m as $k => $def) {
		if (!array_key_exists($k, $set)) { continue; }
		if (is_bool($def)) { $m[$k] = (bool)filter_var($set[$k], FILTER_VALIDATE_BOOLEAN); }
		elseif (is_array($set[$k])) { $m[$k] = array_values(array_filter($set[$k], 'is_string')); }
	}
	return $m;
}

// The server's own addresses, for "hide the server's own requests": the address of this request, the network interfaces (when PHP can list
// them), the ones the panel saved (lists.json "own") and loopback. Canonical text, at most 64. Never throws.
function gv_server_addresses() {
	$out = array('127.0.0.1', '::1');
	foreach (array('SERVER_ADDR', 'LOCAL_ADDR') as $k) {
		if (!empty($_SERVER[$k]) && is_string($_SERVER[$k])) { $out[] = $_SERVER[$k]; }
	}
	try {
		if (function_exists('net_get_interfaces')) {
			foreach ((array)@net_get_interfaces() as $if) {
				foreach ((array)($if['unicast'] ?? array()) as $u) { if (!empty($u['address']) && is_string($u['address'])) { $out[] = $u['address']; } }
			}
		}
		$raw = function_exists('gv_iplist_meta_path') ? @file_get_contents(gv_iplist_meta_path(), false, null, 0, 1048576) : false;
		$d = is_string($raw) ? json_decode($raw, true) : null;
		foreach ((array)($d['own'] ?? array()) as $o) { if (is_string($o)) { $out[] = $o; } }
	} catch (\Throwable $e) {
	}
	$seen = array();
	foreach ($out as $ip) {
		$ip = trim((string)$ip);
		if (strpos($ip, '%') !== false) { $ip = substr($ip, 0, strpos($ip, '%')); }
		if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) { $seen[gv_ip_canon($ip)] = true; }
		if (count($seen) >= 64) { break; }
	}
	return array_keys($seen);
}

// --------------------------------------------------------------------------
// The panel's runtime data directory
// --------------------------------------------------------------------------
//
// users.json (password hashes), audit.jsonl and the other runtime files of the panel used to live inside panel/, which is the directory
// that is exposed to the web by a symlink or a copy under the docroot: one missing rule away from being downloadable. They now live in
// <install>/data/panel/ (config key panel_data_dir), which is outside whatever the web server is pointed at. See gv_panel_data_path().

// The directory, without a trailing slash. GV_PANEL_DATA (tests) wins over the config key, which wins over the default.
function gv_panel_data_dir() {
	$env = getenv('GV_PANEL_DATA');
	if (is_string($env) && $env !== '') { return rtrim($env, '/\\'); }
	$dir = '';
	try {
		$cfg = gv_cfg_load();
		$dir = isset($cfg['panel_data_dir']) && is_string($cfg['panel_data_dir']) ? trim($cfg['panel_data_dir']) : '';
	} catch (\Throwable $e) {
		$dir = '';
	}
	if ($dir !== '' && $dir[0] === '/' && strpos($dir, "\0") === false) { return rtrim($dir, '/\\'); }
	return dirname(__DIR__) . '/data/panel';
}

// Where the files lived before 2026.11.39: panel/ (GV_PANEL_OLD, for the self-test).
function gv_panel_old_dir() {
	$env = getenv('GV_PANEL_OLD');
	return (is_string($env) && $env !== '') ? rtrim($env, '/\\') : dirname(__DIR__) . '/panel';
}

// The files that moved (names inside panel/ and inside the data directory).
function gv_panel_data_files() {
	return array('users.json', 'users.json.lock', 'audit.jsonl', 'jobs-seen.json');
}

// Path of one runtime file. The first call of a request migrates (gv_panel_data_migrate): idempotent, never destructive. When the data
// directory cannot be created or written the OLD location is used (read AND write), so a panel on a read-only data path keeps working.
function gv_panel_data_path($name) {
	static $ready = null;
	$dir = gv_panel_data_dir();
	if ($ready === null || $ready['dir'] !== $dir) { $ready = array('dir' => $dir, 'ok' => gv_panel_data_migrate($dir)); }
	if ($ready['ok'] || is_file($dir . '/' . $name)) { return $dir . '/' . $name; }
	return gv_panel_old_dir() . '/' . $name;
}

// A deny-all .htaccess in $d (the two mechanisms of the file the repository used to ship in data/), unless one is already there.
function gv_panel_deny_file($d) {
	if (is_file($d . '/.htaccess') || !is_dir($d) || !is_writable($d)) { return; }
	@file_put_contents($d . '/.htaccess', "# Runtime data of the panel: never served.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n<IfModule mod_rewrite.c>\n\tRewriteEngine On\n\tRewriteRule ^ - [F,L]\n</IfModule>\n");
}

// Create the data directory (0700, with an .htaccess that denies everything for the day somebody points a web server at it) and copy
// the old files in, once. A file that already exists in the new place is NEVER overwritten. The old copies stay in panel/ so that a
// rollback to the release that read them there still finds them (they are as old as the migration: changes made afterwards are in
// the new files only); they are removed by the first run of a LATER release (gv_panel_data_cleanup). Returns true when the directory is
// usable.
function gv_panel_data_migrate($dir) {
	// data/ itself is NOT in the release ZIP (the 2026.11.38 updater refuses a ZIP with a file in a folder it does not know), so it is
	// created here, private, with its own deny rule, and so is the data directory under it. A custom panel_data_dir is the operator's.
	$parent = dirname($dir);
	$default = ($dir === dirname(__DIR__) . '/data/panel');
	if ($default && !is_dir($parent)) { @mkdir($parent, 0700, true); }
	if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
	if (!is_dir($dir) || !is_writable($dir)) { return false; }
	@chmod($dir, 0700);
	if ($default && is_dir($parent)) { @chmod($parent, 0700); gv_panel_deny_file($parent); }
	gv_panel_deny_file($dir);
	$old = gv_panel_old_dir();
	$marker = $dir . '/.migrated';
	foreach (gv_panel_data_files() as $name) {
		if (is_file($dir . '/' . $name) || !is_file($old . '/' . $name) || is_link($old . '/' . $name)) { continue; }
		$tmp = $dir . '/' . $name . '.mig' . getmypid();
		if (@copy($old . '/' . $name, $tmp)) {
			@chmod($tmp, 0600);
			// Never replace a file another request has already migrated AND written to since: link() fails when the target exists,
			// so a slow copy of the OLD data cannot overwrite a newer one. Where hard links are not available, rename after a last look.
			if (@link($tmp, $dir . '/' . $name)) { @unlink($tmp); }
			elseif (!is_file($dir . '/' . $name) && @rename($tmp, $dir . '/' . $name)) { /* moved */ }
			else { @unlink($tmp); }
		}
	}
	$ver = trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION'));
	if (!is_file($marker)) {
		// Which release made the copies; a later release deletes the old ones.
		@file_put_contents($marker, $ver . "\n");
	} else {
		gv_panel_data_cleanup($dir, $old, $ver, trim((string)@file_get_contents($marker)));
	}
	return true;
}

// The old copies left in panel/ are removed once the running version differs from the one that migrated: the rollback window is the
// release that made them, and by the next update they are stale, password hashes included.
function gv_panel_data_cleanup($dir, $old, $ver, $migrated_by) {
	if ($ver === '' || $migrated_by === '' || $ver === $migrated_by) { return; }
	foreach (gv_panel_data_files() as $name) {
		if (is_file($dir . '/' . $name) && is_file($old . '/' . $name) && !is_link($old . '/' . $name)) { @unlink($old . '/' . $name); }
	}
	@file_put_contents($dir . '/.migrated', $ver . "\n");
}

// --------------------------------------------------------------------------
// Config overlay (Phase 5)
//
// guard/config.local.json is a flat JSON object of dotted keys, written only by
// the admin panel. It lives here rather than in panel/ for two reasons: the
// panel is optional and deleting it must change nothing, and the validation
// applied when the panel WRITES a key has to be the same code that runs when
// the guard READS it - not a copy that can drift.
//
// secret, holdout_salt and the panel credentials are deliberately absent from
// the whitelist. There is no UI for them and no overlay path to them.
// --------------------------------------------------------------------------

// Overlay whitelist: dotted key => (type, min, max). An int may have a step after the max:
// (int, 48, 64, 8) takes 48, 56 and 64 only. Anything not listed here
// is discarded on read and refused on write. A list type has (type, the most
// entries); a map of lists (params, suffixes) has (type, the most names, the
// most values of one name). The panel's "Too many entries (max N)." reads N
// from here, and every shipped default stays at least 10 entries under it
// (panel self-test), so an operator can add to a default list and save it.
function gv_overlay_whitelist() {
	return array(
		'enforce.block'      => array('bool'),
		'enforce.challenge'  => array('bool'),
		'enforce.ratelimit'  => array('bool'),
		'signals.reputation' => array('bool'),
		'signals.ml'         => array('bool'),
		'signals.clf'        => array('bool'),
		'hard_block_score'   => array('int', 10, 200),
		'ml_weight'          => array('float', 0.0, 2.0),
		'clf_weight'         => array('float', 0.0, 2.0),
		'limits.window'      => array('int', 30, 3600),
		'limits.device'      => array('int', 1, 100000),
		'limits.ip_ua'       => array('int', 1, 100000),
		'limits.ip'          => array('int', 1, 100000),
		'limits.bot'         => array('int', 1, 100000),
		'limits.mint'        => array('int', 1, 100000),
		'limits.v6_mint_prefix' => array('int', 48, 64, 8),
		'limits.device_hour' => array('int', 1, 1000000),
		'limits.device_day'  => array('int', 1, 1000000),
		'limits.preview'     => array('int', 1, 100000),
		'limits.bot_unverified' => array('int', 1, 100000),
		'challenge.gate_post' => array('bool'),
		'challenge.pct'      => array('int', 0, 100),
		'challenge.ignored_max'    => array('int', 0, 100000),
		'challenge.ignored_window' => array('int', 60, 86400),
		'challenge.app_status' => array('enum', array('test', '200', '503')),
		'challenge.pow_bits' => array('int', 0, 22),
		'holdout_pct'        => array('int', 0, 5),
		'capture_outcomes'   => array('bool'),
		'exempt_paths'       => array('paths', 50),
		'exempt_params'      => array('params', 20, 50),
		'known_bots'         => array('bots', 64),
		'preview_bots'       => array('bots', 64),
		'honeypot_path'      => array('hppath'),
		'honeypot_ip_ttl'    => array('int', 60, 604800),
		// Staff bypass: lifetime of the _gvs cookie (guard/integrations/opencart-staff.php). The secret is never an overlay key (guard/staff.key.php).
		'staff.ttl'          => array('int', 300, 604800),
		// Tokens and the challenge.
		'token_ttl'          => array('int', 3600, 2592000),
		'nonce_ttl'          => array('int', 30, 900),
		'challenge.bind_ip'  => array('bool'),
		'challenge.observe_tokens' => array('bool'),
		// challenge.trust_headers is deliberately NOT here: it is a rollback
		// switch that lets any client skip the challenge by omitting an Accept
		// header, so it stays a deliberate edit of guard/config.php.
		// Where exempt_params count, which proxies may name the client, and the
		// reverse-DNS suffixes that verify each known bot (read by the analyzer).
		'exempt_params_paths' => array('exactpaths', 20),
		// Log storage.
		'log_skip_paths'     => array('paths', 50),
		'log_skip_panel'     => array('bool'),
		'log_skip_ips'       => array('ips', 200),
		'log_skip_params'    => array('params', 20, 50),
		'log_redact_params'  => array('names', 60),
		// What the panel's Dashboard, Live and Logs leave out of what they show (panel Settings -> Monitoring). Nothing here changes a
		// decision or a log row; the guard never reads it on a request (gv_monitor_cfg() is for the panel and the analyzer).
		'monitor.hide_panel'    => array('bool'),
		'monitor.hide_exempt'   => array('bool'),
		'monitor.hide_allow'    => array('bool'),
		'monitor.allow_lists'   => array('names', 60),
		'monitor.hide_server'   => array('bool'),
		'monitor.server_ips'    => array('ips', 200),
		'monitor.hide_crawlers' => array('bool'),
		'monitor.logs_default'  => array('bool'),
		'log_sample.exempt'  => array('float', 0.0, 1.0),
		'log_write_timeout_ms' => array('int', 0, 2000),
		'log_retention_days' => array('int', 1, 3650),
		'log_max_mb'         => array('int', 0, 10000000),
		'log_min_free_mb'    => array('int', 0, 1000000),
		'log_floor_delete'   => array('bool'),
		'log_floor_keep_days' => array('int', 1, 3650),
		'cdn_ranges'         => array('cidrs4', 100),
		'cdn_ranges_feed'    => array('cidrs4', 100),
		'bot_suffixes'       => array('suffixes', 64, 20),
		// GeoIP: put the country / ASN of every request into its log row.
		'geo.log'            => array('bool'),
		'geo.upload_max_mb'  => array('int', 1, 2048),
		// The image CAPTCHA (guard/captcha.php). A level 1-5 preset plus every value it sets, each overridable
		// ('auto' / 0 = from the level), the per-IP budget, escalation, and the weights of the headless signals.
		// Strong mode (guard/strong.php). Everything below captcha.mode applies only while it is 'strong'.
		'captcha.mode'       => array('enum', array('classic', 'strong')),
		'captcha.type'       => array('enum', array('shapes', 'text')),
		'captcha.pass_ttl'   => array('int', 300, 604800),
		'captcha.pass_pages' => array('int', 1, 100000),
		'captcha.reject_score' => array('int', 0, 200),
		'captcha.reject_mode' => array('enum', array('log', 'enforce')),
		'captcha.pow_bits'   => array('int', 0, 22),
		'captcha.group_solves' => array('int', 0, 100000),
		'captcha.w_untrusted' => array('int', 0, 100),
		'captcha.w_no_pointer' => array('int', 0, 100),
		'captcha.w_fast_taps' => array('int', 0, 100),
		'captcha.w_too_quick' => array('int', 0, 100),
		'captcha.w_no_signals' => array('int', 0, 100),
		'captcha.level'      => array('int', 1, 5),
		'captcha.length'     => array('int', 0, 8),
		'captcha.charset'    => array('enum', array('auto', 'digits', 'alnum')),
		'captcha.warp'       => array('enum', array('auto', 'low', 'medium', 'high')),
		'captcha.noise'      => array('enum', array('auto', 'few', 'medium', 'many')),
		'captcha.overlap'    => array('enum', array('auto', 'no', 'slight', 'yes')),
		'captcha.time_limit' => array('int', 0, 900),
		'captcha.max_attempts' => array('int', 1, 10),
		'captcha.ip_budget'  => array('int', 1, 1000),
		'captcha.ip_window'  => array('int', 60, 86400),
		'captcha.require_pow' => array('bool'),
		'captcha.escalate_score' => array('int', 0, 200),
		'captcha.device_budget' => array('bool'),
		'captcha.score'      => array('int', 0, 100),
		// The reading allowance (guard/allowance.php).
		'allowance.mode'     => array('enum', array('off', 'preview', 'on')),
		'allowance.free_products' => array('int', 0, 10000),
		'allowance.free_listings' => array('int', 0, 10000),
		'allowance.buy1'     => array('int', 0, 10000),
		'allowance.buy2'     => array('int', 0, 10000),
		'allowance.buy3'     => array('int', 0, 10000),
		'allowance.watcher_products' => array('int', 0, 10000),
		'allowance.watcher_listings' => array('int', 0, 10000),
		'allowance.pool'     => array('int', 1, 100),
		'allowance.listing_sections' => array('names', 40),
		// The first part of the shop's product and category addresses ('' = the built-in word). The panel's own keys until 2026.12.41.
		'panel.product_section'  => array('section', 40),
		'panel.category_section' => array('section', 40),
		'captcha.score_mode' => array('enum', array('log', 'enforce')),
		// Several types at once (guard/captypes.php). The keys of the outside services are not here: guard/captcha.keys.php.
		'captcha.default'    => array('enum', array('', 'arcaptcha', 'turnstile', 'recaptcha')),
		'captcha.on_classic' => array('bool'),
		'captcha.on_shapes'  => array('bool'),
		'captcha.on_text'    => array('bool'),
		'captcha.on_arcaptcha' => array('bool'),
		'captcha.on_turnstile' => array('bool'),
		'captcha.on_recaptcha' => array('bool'),
		'captcha.fallback_ttl' => array('int', 300, 21600),
		'captcha.fallback_pages' => array('int', 1, 1000),
		'captcha.fallback_max' => array('int', 1, 10000),
		'captcha.ext_pause'  => array('int', 1, 120),
		'captcha.ext_calls'  => array('int', 1, 100),
		'captcha.w_webdriver' => array('int', 0, 100),
		'captcha.w_ua_headless' => array('int', 0, 100),
		'captcha.w_ua_mismatch' => array('int', 0, 100),
		'captcha.w_no_languages' => array('int', 0, 100),
		'captcha.w_no_chrome' => array('int', 0, 100),
		'captcha.w_no_plugins' => array('int', 0, 100),
		'captcha.w_webgl_soft' => array('int', 0, 100),
		'captcha.w_screen_zero' => array('int', 0, 100),
		'captcha.w_notification' => array('int', 0, 100),
		'captcha.w_too_fast' => array('int', 0, 100),
		'captcha.w_no_input' => array('int', 0, 100),
		'captcha.w_ua_spoof' => array('int', 0, 100),
		// The visitor-facing challenge page. Rendered escaped by challenge.php.
		'strings.lang'       => array('lang'),
		'strings.dir'        => array('enum', array('ltr', 'rtl')),
		'strings.title'      => array('text', 200),
		'strings.sub'        => array('text', 300),
		'strings.noscript'   => array('text', 300),
		'strings.failed'     => array('text', 300),
		'strings.retry'      => array('text', 60),
		'strings.nocookie'   => array('text', 300),
		'strings.cap_title'  => array('text', 200),
		'strings.cap_sub'    => array('text', 300),
		'strings.cap_label'  => array('text', 60),
		'strings.cap_submit' => array('text', 60),
		'strings.cap_new'    => array('text', 60),
		'strings.cap_wrong'  => array('text', 300),
		'strings.cap_failed' => array('text', 300),
		'strings.cap_expired' => array('text', 300),
		// The strong-mode CAPTCHA page (guard/strong.php gv_strong_string_defaults).
		'strings.sc_dir'     => array('enum', array('ltr', 'rtl')),
		'strings.sc_title'   => array('text', 200),
		'strings.sc_sub'     => array('text', 300),
		'strings.sc_sub_text' => array('text', 300),
		'strings.sc_label'   => array('text', 60),
		'strings.sc_order'   => array('text', 60),
		'strings.sc_board'   => array('text', 60),
		'strings.sc_submit'  => array('text', 60),
		'strings.sc_undo'    => array('text', 60),
		'strings.sc_new'     => array('text', 60),
		'strings.sc_keys'    => array('text', 300),
		'strings.sc_wait'    => array('text', 100),
		'strings.sc_wrong'   => array('text', 300),
		'strings.sc_failed'  => array('text', 300),
		'strings.sc_expired' => array('text', 300),
		'strings.sc_nocookie' => array('text', 300),
		'strings.sc_help'    => array('text', 500),
		// The page of an outside service, and "try again later" (guard/captypes.php gv_ct_string_defaults).
		'strings.ex_sub'     => array('text', 300),
		'strings.ex_loading' => array('text', 100),
		'strings.ex_other'   => array('text', 100),
		'strings.ex_switch'  => array('text', 300),
		'strings.ex_later_title' => array('text', 200),
		'strings.ex_later'   => array('text', 500),
		'strings.ex_retry'   => array('text', 60),
		// The pages of the reading allowance (guard/allowance.php gv_al_string_defaults).
		'strings.al_title'   => array('text', 200),
		'strings.al_text'    => array('text', 500),
		'strings.al_contact' => array('text', 500),
		'strings.al_home'    => array('text', 60),
		'strings.al_wait_title' => array('text', 200),
		'strings.al_wait'    => array('text', 500),
		'strings.al_again'   => array('text', 60),
		// Analyzer operation. The guard never reads these; the analyzer picks
		// them up through scripts/config-dump.php (analyzer/config.py load()).
		'analyzer.window_days'      => array('int', 1, 60),
		'analyzer.session_gap_s'    => array('int', 60, 86400),
		'analyzer.rep_ttl'          => array('int', 3600, 7776000),
		'analyzer.ml_ttl'           => array('int', 3600, 2592000),
		'analyzer.botv_ttl'         => array('int', 3600, 2592000),
		'analyzer.botbad_ttl'       => array('int', 300, 86400),
		'analyzer.dns_canary'       => array('host'),
		'analyzer.ml_min_train'     => array('int', 10, 1000000),
		'analyzer.contamination'    => array('float', 0.001, 0.49),
		'analyzer.clf_min_positive' => array('int', 1, 100000),
		'analyzer.clf_target_precision' => array('float', 0.5, 1.0),
		'analyzer.clf_min_human_ids' => array('int', 1, 1000000),
		'analyzer.clf_min_bot_ids'  => array('int', 1, 100000),
		'analyzer.clf_max_identity_share' => array('float', 0.01, 1.0),
		'analyzer.path_listing'     => array('regexes', 20),
		'analyzer.path_detail'      => array('regexes', 20),
		'analyzer.purchase_routes'  => array('routes', 20),          // 2026.12.12: routes that prove a placed order (analyzer label 'purchased')
		'analyzer.main_country'     => array('enum', array_merge(array(''), str_split(  // 2026.12.32: the shop's main country, '' = automatic
			'ADAEAFAGAIALAMAOAQARASATAUAWAXAZBABBBDBEBFBGBHBIBJBLBMBNBOBQBRBSBTBVBWBYBZCACCCDCFCGCHCICKCLCMCNCOCRCUCVCWCXCYCZDEDJDKDMDODZECEEEGEHERESET'
			. 'FIFJFKFMFOFRGAGBGDGEGFGGGHGIGLGMGNGPGQGRGSGTGUGWGYHKHMHNHRHTHUIDIEILIMINIOIQIRISITJEJMJOJPKEKGKHKIKMKNKPKRKWKYKZLALBLCLILKLRLSLTLULVLY'
			. 'MAMCMDMEMFMGMHMKMLMMMNMOMPMQMRMSMTMUMVMWMXMYMZNANCNENFNGNINLNONPNRNUNZOMPAPEPFPGPHPKPLPMPNPRPSPTPWPYQARERORSRURWSASBSCSDSESGSHSISJSKSL'
			. 'SMSNSOSRSSSTSVSXSYSZTCTDTFTGTHTJTKTLTMTNTOTRTTTVTWTZUAUGUMUSUYUZVAVCVEVGVIVNVUWFWSXKYEYTZAZMZW', 2))),
		'analyzer.report_days'      => array('int', 1, 90),
		'analyzer.report_top_n'     => array('int', 1, 200),
		'analyzer.challenge_success_target' => array('float', 0.5, 1.0),
		'analyzer.snapshot_days'    => array('int', 1, 14),
		'analyzer.job_ttl'          => array('int', 3600, 604800),
		'analyzer.worker_max_jobs'  => array('int', 1, 50),
		// How often each background job is expected to run (minutes). The panel's job health
		// calls a job late after twice this. Defaults are the documented crontab.
		'analyzer.interval_verify' => array('int', 1, 1440),
		'analyzer.interval_worker' => array('int', 1, 1440),
		'analyzer.interval_snapshot' => array('int', 1, 1440),
		'analyzer.interval_nightly' => array('int', 60, 10080),
		'analyzer.interval_logrotate' => array('int', 60, 10080),
		'analyzer.interval_train' => array('int', 60, 43200),
		'analyzer.interval_train_clf' => array('int', 60, 43200),
		'analyzer.interval_geo' => array('int', 60, 129600),
		'analyzer.interval_feeds' => array('int', 60, 129600),
		'analyzer.interval_report' => array('int', 60, 129600),
	);
}

// One line of operator text: a string without control characters, bounded.
function gv_overlay_text_ok($value, $max) {
	if (!is_string($value)) { return 'not_string'; }
	if (strlen($value) > $max) { return 'too_long'; }
	if (!preg_match('//u', $value)) { return 'not_utf8'; }
	if (preg_match('/[\x00-\x1F\x7F]/', $value)) { return 'control_chars'; }
	return '';
}

// Validate one overlay value. Returns array(ok, value_or_error_code).
// Out-of-range values are REJECTED, never clamped: silently clamping a number
// the operator typed hides the mistake instead of reporting it.
function gv_overlay_validate($key, $value) {
	$rules = gv_overlay_whitelist();
	if (!isset($rules[$key])) { return array(false, 'unknown_key'); }
	$spec = $rules[$key];
	$type = $spec[0];

	if ($type === 'bool') {
		if (!is_bool($value)) { return array(false, 'not_bool'); }
		return array(true, $value);
	}
	if ($type === 'int') {
		if (is_bool($value) || !is_int($value)) { return array(false, 'not_int'); }
		if ($value < $spec[1] || $value > $spec[2]) { return array(false, 'out_of_range'); }
		if (isset($spec[3]) && ($value - $spec[1]) % $spec[3] !== 0) { return array(false, 'not_allowed'); }
		return array(true, $value);
	}
	if ($type === 'float') {
		if (is_bool($value) || (!is_int($value) && !is_float($value))) {
			return array(false, 'not_number');
		}
		$value = (float)$value;
		if (!is_finite($value)) { return array(false, 'not_number'); }
		if ($value < $spec[1] || $value > $spec[2]) { return array(false, 'out_of_range'); }
		return array(true, $value);
	}
	if ($type === 'paths') {
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $entry) {
			if (!is_string($entry) || $entry === '') { return array(false, 'not_string'); }
			if (strlen($entry) > 200) { return array(false, 'too_long'); }
			if (substr($entry, 0, 1) !== '/') { return array(false, 'must_start_slash'); }
			// "/" exempts the whole site: one click would switch the guard off.
			if (strlen($entry) < 3) { return array(false, 'too_broad'); }
			$out[] = $entry;
		}
		return array(true, $out);
	}
	if ($type === 'params') {
		if (!is_array($value)) { return array(false, 'not_map'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $name => $values) {
			if (!is_string($name) || $name === '' || strlen($name) > 100) {
				return array(false, 'bad_param_name');
			}
			if (!is_array($values) || gv_is_assoc($values)) { return array(false, 'not_list'); }
			if (count($values) > $spec[2]) { return array(false, 'too_many_values'); }
			$clean = array();
			foreach ($values as $entry) {
				if (!is_string($entry) || $entry === '') { return array(false, 'not_string'); }
				if (strlen($entry) > 200) { return array(false, 'too_long'); }
				$clean[] = $entry;
			}
			$out[$name] = $clean;
		}
		return array(true, $out);
	}
	if ($type === 'bots') {
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $entry) {
			if (!is_string($entry) || $entry === '') { return array(false, 'not_string'); }
			if (!preg_match('/^[a-z0-9._-]+$/', $entry)) { return array(false, 'bad_charset'); }
			// A short or generic fragment ("a", "mozilla") matches every browser.
			if (strlen($entry) < 6 || in_array($entry, array('mozilla', 'chrome', 'safari', 'firefox',
				'android', 'iphone', 'windows', 'applewebkit', 'gecko', 'mobile', 'linux'), true)) {
				return array(false, 'too_broad');
			}
			$out[] = $entry;
		}
		return array(true, $out);
	}
	if ($type === 'hppath') {
		if (!is_string($value) || $value === '') { return array(false, 'not_string'); }
		if (strlen($value) > 100) { return array(false, 'too_long'); }
		if (substr($value, 0, 1) !== '/') { return array(false, 'must_start_slash'); }
		if (strlen($value) < 4) { return array(false, 'too_broad'); }   // "/" would 404 the home page
		return array(true, $value);
	}
	if ($type === 'exactpaths') {
		// Exact paths, so "/" is allowed here (unlike exempt_paths prefixes).
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		foreach ($value as $entry) {
			if (!is_string($entry) || $entry === '') { return array(false, 'not_string'); }
			if (strlen($entry) > 200) { return array(false, 'too_long'); }
			if (substr($entry, 0, 1) !== '/') { return array(false, 'must_start_slash'); }
			if (preg_match('/[\s\x00-\x1F]/', $entry)) { return array(false, 'control_chars'); }
		}
		return array(true, array_values($value));
	}
	if ($type === 'section') {
		return is_string($value) && preg_match('/^[A-Za-z0-9_-]{0,' . (int)$spec[1] . '}$/D', $value) === 1 ? array(true, $value) : array(false, 'bad_section');
	}
	if ($type === 'names') {
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $entry) {
			$entry = is_string($entry) ? strtolower(trim($entry)) : '';
			if (!preg_match('/^[a-z0-9_.-]{1,40}$/', $entry)) { return array(false, 'bad_charset'); }
			$out[] = $entry;
		}
		return array(true, array_values(array_unique($out)));
	}
	if ($type === 'ips') {
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $entry) {
			$en = is_string($entry) ? gv_ip_entry_parse(trim($entry)) : null;
			if ($en === null) { return array(false, 'bad_ip'); }
			if ($en['p'] < ($en['v'] === 4 ? 8 : 16)) { return array(false, 'too_broad'); }
			$out[] = gv_ip_entry_text($en);
		}
		return array(true, array_values(array_unique($out)));
	}
	if ($type === 'cidrs4') {
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		foreach ($value as $entry) {
			if (!is_string($entry) || !preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})\/(\d{1,2})$/', $entry, $m)
				|| ip2long($m[1]) === false || (int)$m[2] > 32) {
				return array(false, 'bad_cidr');
			}
			// Trusting X-Forwarded-For from a /0../7 would let half the internet
			// choose its own address.
			if ((int)$m[2] < 8) { return array(false, 'too_broad'); }
		}
		return array(true, array_values($value));
	}
	if ($type === 'suffixes') {
		if (!is_array($value) || !gv_is_assoc($value)) { return array(false, 'not_map'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $name => $list) {
			if (!is_string($name) || !preg_match('/^[a-z0-9._-]{3,40}$/', $name)) { return array(false, 'bad_param_name'); }
			if (!is_array($list) || gv_is_assoc($list) || !$list) { return array(false, 'not_list'); }
			if (count($list) > $spec[2]) { return array(false, 'too_many_values'); }
			foreach ($list as $suffix) {
				// A suffix starts with a dot so "evilgooglebot.com" cannot match ".googlebot.com",
				// and has at least one more dot so it is never a bare top-level domain.
				if (!is_string($suffix) || !preg_match('/^\.[a-z0-9-]+(\.[a-z0-9-]+)+$/', $suffix)) {
					return array(false, 'bad_suffix');
				}
			}
			$out[$name] = array_values($list);
		}
		return array(true, $out);
	}
	if ($type === 'lang') {
		if (!is_string($value) || !preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $value)) { return array(false, 'bad_lang'); }
		return array(true, $value);
	}
	if ($type === 'enum') {
		if (!is_string($value) || !in_array($value, $spec[1], true)) { return array(false, 'not_allowed'); }
		return array(true, $value);
	}
	if ($type === 'text') {
		$err = gv_overlay_text_ok($value, $spec[1]);
		if ($err !== '') { return array(false, $err); }
		if (trim($value) === '') { return array(false, 'empty'); }
		return array(true, $value);
	}
	if ($type === 'host') {
		if (!is_string($value) || strlen($value) > 253
			|| !preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', $value)) {
			return array(false, 'bad_host');
		}
		return array(true, strtolower($value));
	}
	if ($type === 'routes') {
		// Route patterns the analyzer matches against a page view's ?route=, _route_ and path (analyzer/labels.py), '*' = one whole
		// segment. Stored as clean_routes() there normalises them: percent-decoded, without outer slashes, each once. Refused: an empty
		// segment, a '*' inside a segment, a pattern of '*' only (it would match every page of that depth), white space, a control
		// character, a '%' left after decoding (so a stored value decodes to itself) and ? # & = (a query, not a route).
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		$out = array();
		foreach ($value as $route) {
			$err = gv_overlay_text_ok($route, 200);
			if ($err !== '') { return array(false, $err); }
			$route = trim(rawurldecode(trim($route)), '/');
			if ($route === '' || !preg_match('//u', $route) || preg_match('/[\p{Cc}\p{Z}%?#&=]/u', $route)) { return array(false, 'bad_route'); }
			$segs = explode('/', $route);
			$literal = false;
			foreach ($segs as $seg) {
				if ($seg === '' || ($seg !== '*' && strpos($seg, '*') !== false)) { return array(false, 'bad_route'); }
				if ($seg !== '*') { $literal = true; }
			}
			if (!$literal) { return array(false, 'bad_route'); }
			if (!in_array($route, $out, true)) { $out[] = $route; }
		}
		return array(true, $out);
	}
	if ($type === 'regexes') {
		// Python reads these (re module). Only checked here for size and for
		// compiling as PCRE, which rejects the usual typos; the analyzer
		// additionally drops any pattern its own engine refuses.
		if (!is_array($value) || gv_is_assoc($value)) { return array(false, 'not_list'); }
		if (count($value) > $spec[1]) { return array(false, 'too_many'); }
		foreach ($value as $re) {
			$err = gv_overlay_text_ok($re, 200);
			if ($err !== '') { return array(false, $err); }
			if ($re === '' || @preg_match('#' . str_replace('#', '\\#', $re) . '#', '') === false) {
				return array(false, 'bad_regex');
			}
		}
		return array(true, array_values($value));
	}
	return array(false, 'unknown_type');
}

// Whether a CAPTCHA is configured at all: an enabled enforced rule with the action captcha, an escalation score above 0,
// or CAPTCHA instead of the device 429. Pure; not used on the request path (the panel and gv_config_risks).
function gv_captcha_configured(array $cfg, array $rules) {
	$c = isset($cfg['captcha']) && is_array($cfg['captcha']) ? $cfg['captcha'] : array();
	if (!empty($c['escalate_score']) || !empty($c['device_budget'])) { return true; }
	$now = time();
	foreach ($rules as $r) { if (gv_rule_live($r, $now) && $r['action'] === 'captcha' && $r['mode'] === 'enforce') { return true; } }
	return false;
}

// Settings that are valid but dangerous, for the panel (Dashboard, Settings) and scripts/config-audit.php; never called on the
// request path, and nothing is refused because of it. Pure. $rules: the access rules (a captcha rule makes captcha.level matter).
// Returns a list of array(code, level critical|warning|info, detail); the detail never holds a secret. A key that is not in $cfg raises
// nothing, so a part of a config can be asked on its own (Settings asks one field at a time).
function gv_config_risks(array $cfg, array $rules = array()) {
	$out = array();
	$add = function ($code, $level, array $what) use (&$out) {
		$out[] = array($code, $level, implode(', ', array_slice($what, 0, 5)) . (count($what) > 5 ? ' (+' . (count($what) - 5) . ')' : ''));
	};
	// A wide proxy range lets everybody inside it name its own client address (X-Forwarded-For). Only IPv4 entries count (gv_cidr_match).
	$wide = array();
	foreach (array('cdn_ranges', 'cdn_ranges_feed') as $k) {
		foreach ((array)($cfg[$k] ?? array()) as $cidr) {
			if (is_string($cidr) && preg_match('~^[\d.]+/(\d{1,2})\z~', $cidr, $m) && (int)$m[1] < 16) { $wide[] = $cidr; }
		}
	}
	if ($wide) { $add('cdn_wide', 'warning', $wide); }
	// Exemptions are prefixes: feed/ hands out the whole catalogue, and "p" covers product/ as well as payment/.
	$catalog = array(); $short = array();
	foreach ((array)($cfg['exempt_params'] ?? array()) as $name => $values) {
		foreach ((array)$values as $v) {
			if (!is_scalar($v) || (string)$v === '') { continue; }      // an empty value exempts nothing (gv_is_exempt)
			$v = (string)$v;
			if (strlen($v) < 4) { $short[] = $name . ': ' . $v; }
			if ($name !== 'route') { continue; }
			foreach (array('feed/', 'product/', 'category/', 'common/home', 'information/') as $page) {
				if (strncmp($v, $page, min(strlen($v), strlen($page))) === 0) { $catalog[] = 'route: ' . $v; break; }
			}
		}
	}
	foreach ((array)($cfg['exempt_paths'] ?? array()) as $p) {
		if (is_scalar($p) && (string)$p !== '' && strlen((string)$p) < 5) { $short[] = (string)$p; }
	}
	if ($catalog) { $add('exempt_catalog', 'critical', $catalog); }
	if ($short) { $add('exempt_short', 'warning', $short); }
	$ch = (array)($cfg['challenge'] ?? array());
	$en = (array)($cfg['enforce'] ?? array());
	$ca = (array)($cfg['captcha'] ?? array());
	if (!empty($ch['trust_headers'])) { $add('trust_headers_on', 'critical', array('challenge.trust_headers')); }
	if ((int)($cfg['holdout_pct'] ?? 0) > 0) { $add('holdout_on', 'warning', array('holdout_pct ' . (int)$cfg['holdout_pct'])); }
	if (is_string($cfg['secret'] ?? null) && $cfg['secret'] !== '' && $cfg['secret'] !== 'CHANGE_ME'
		&& empty($en['block']) && empty($en['challenge']) && empty($en['ratelimit'])) {
		$add('enforce_all_off', 'warning', array('enforce.block', 'enforce.challenge', 'enforce.ratelimit'));
	}
	// Besides what gv_captcha_configured() knows, the score CAPTCHA and the ignored check also serve one when enforced.
	$served = gv_captcha_configured($cfg, $rules) || (gv_score_captcha_on($cfg) && ($ca['score_mode'] ?? '') === 'enforce')
		|| (gv_ignored_on($cfg) && !empty($en['challenge']));
	if ($served && ($ca['mode'] ?? '') === 'classic' && (int)($ca['level'] ?? 4) < 4) { $add('captcha_weak', 'warning', array('captcha.level ' . (int)$ca['level'])); }
	if (!empty($en['challenge']) && empty($ch['gate_post'])) { $add('gate_post_off', 'info', array('challenge.gate_post')); }
	return $out;
}

// True when an array has any non-sequential key, i.e. it is a map not a list.
function gv_is_assoc(array $value) {
	$i = 0;
	foreach ($value as $k => $_v) {
		if ($k !== $i) { return true; }
		$i++;
	}
	return false;
}

// Read and validate the overlay. Returns a flat array of accepted dotted keys.
//
// Every failure path returns an empty array or drops the offending key alone.
// A missing, unreadable, malformed or non-object file is ignored in silence:
// the panel must never be able to take the guard down by writing a bad file,
// and a warning here could reach output on the allow path.
function gv_overlay_read($path) {
	try {
		if (!is_string($path) || $path === '' || !is_file($path)) { return array(); }
		$raw = @file_get_contents($path);
		if ($raw === false || $raw === '' || strlen($raw) > 262144) { return array(); }
		$data = json_decode($raw, true);
		if (!is_array($data) || !gv_is_assoc($data)) {
			// A JSON list, scalar or null is not an overlay object.
			if ($data !== array()) { return array(); }
			return array();
		}
		$out = array();
		foreach ($data as $key => $value) {
			if (!is_string($key)) { continue; }
			$check = gv_overlay_validate($key, $value);
			if ($check[0]) { $out[$key] = $check[1]; }   // one bad key, not the file
		}
		return $out;
	} catch (\Throwable $e) {
		return array();
	}
}

// Apply a validated flat overlay onto a config array, resolving dotted keys.
function gv_overlay_apply(array $cfg, array $flat) {
	foreach ($flat as $key => $value) {
		$parts = explode('.', $key);
		if (count($parts) === 1) {
			$cfg[$parts[0]] = $value;
		} elseif (count($parts) === 2) {
			if (!isset($cfg[$parts[0]]) || !is_array($cfg[$parts[0]])) {
				$cfg[$parts[0]] = array();
			}
			$cfg[$parts[0]][$parts[1]] = $value;
		}
	}
	return $cfg;
}

function gv_overlay_path() {
	// GV_OVERLAY lets the test harness keep the overlay out of the working tree, like GV_CONFIG.
	$env = getenv('GV_OVERLAY');
	if (is_string($env) && $env !== '') { return $env; }
	return __DIR__ . '/config.local.json';
}

// Load the active config: GV_CONFIG env override, else guard/config.php,
// then the panel's JSON overlay on top.
// Safety rule: an unconfigured secret forces monitor mode.
function gv_cfg_load() {
	$path = getenv('GV_CONFIG');
	if (!is_string($path) || $path === '' || !is_file($path)) {
		$path = __DIR__ . '/config.php';
	}
	$cfg = require $path;
	if (!is_array($cfg)) { $cfg = array(); }
	$cfg = gv_cfg_defaults($cfg);
	// Merge order: shipped defaults -> PHP config -> JSON overlay.
	$cfg = gv_overlay_apply($cfg, gv_overlay_read(gv_overlay_path()));
	// An empty secret is as unconfigured as the placeholder: anybody can compute
	// an HMAC with an empty key.
	if (!is_string($cfg['secret']) || $cfg['secret'] === '' || $cfg['secret'] === 'CHANGE_ME') {
		$cfg['secret'] = 'CHANGE_ME';
		$cfg['enforce']['block']     = false;
		$cfg['enforce']['challenge'] = false;
		$cfg['enforce']['ratelimit'] = false;
		$cfg['captcha']['score_mode'] = 'log';          // captcha.score: logged, never served, like the three switches above
		$cfg['captcha']['mode'] = 'classic';            // a strong-mode pass signed with a public key would be no pass
		if ($cfg['allowance']['mode'] === 'on') { $cfg['allowance']['mode'] = 'preview'; }
	}
	return $cfg;
}

// --------------------------------------------------------------------------
// Pure helpers
// --------------------------------------------------------------------------

// IPv4 CIDR membership. Invalid input returns false, never an exception.
function gv_cidr_match($ip, $cidr) {
	if (!is_string($ip) || !is_string($cidr)) { return false; }
	$pos = strpos($cidr, '/');
	if ($pos === false) {
		$net  = $cidr;
		$bits = 32;
	} else {
		$net  = substr($cidr, 0, $pos);
		$tail = substr($cidr, $pos + 1);
		if ($tail === '' || !ctype_digit($tail)) { return false; }
		$bits = (int)$tail;
	}
	if ($bits < 0 || $bits > 32) { return false; }
	if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { return false; }
	if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { return false; }
	if ($bits === 0) { return true; }
	$a = ip2long($ip);
	$b = ip2long($net);
	if ($a === false || $b === false) { return false; }
	$mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
	return (($a & $mask) === ($b & $mask));
}

// Resolve the client IP. X-Forwarded-For is trusted only when REMOTE_ADDR is
// inside a configured CDN range, and then only its LAST entry (the hop the CDN
// itself observed); earlier entries are client-controlled and forgeable.
// True when the TCP peer is inside one of the CDN / proxy ranges: the only peers whose forwarding headers (X-Forwarded-For,
// X-Forwarded-Proto) are believed.
function gv_peer_trusted(array $server, array $cdn_ranges) {
	$remote = isset($server['REMOTE_ADDR']) ? (string)$server['REMOTE_ADDR'] : '';
	if ($remote === '' || empty($cdn_ranges)) { return false; }
	foreach ($cdn_ranges as $cidr) {
		if (gv_cidr_match($remote, $cidr)) { return true; }
	}
	return false;
}

function gv_client_ip(array $server, array $cdn_ranges) {
	$remote = isset($server['REMOTE_ADDR']) ? (string)$server['REMOTE_ADDR'] : '';
	if (!gv_peer_trusted($server, $cdn_ranges)) { return $remote; }
	$xff = isset($server['HTTP_X_FORWARDED_FOR']) ? (string)$server['HTTP_X_FORWARDED_FOR'] : '';
	if ($xff === '') { return $remote; }
	$parts = explode(',', $xff);
	$last  = trim($parts[count($parts) - 1]);
	if ($last === '' || filter_var($last, FILTER_VALIDATE_IP) === false) { return $remote; }
	return $last;
}

// One spelling per address, so a counter, a verdict and an operator override
// all land on the same key: IPv6 in its canonical compressed lower-case form,
// and an IPv4-mapped IPv6 address (::ffff:1.2.3.4) as the IPv4 address it is.
// Anything that is not an address is returned unchanged.
function gv_ip_canon($ip) {
	$ip = (string)$ip;
	if ($ip === '' || strpos($ip, ':') === false) { return $ip; }
	$bin = @inet_pton($ip);
	if ($bin === false || strlen($bin) !== 16) { return $ip; }
	if (substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
		$v4 = @inet_ntop(substr($bin, 12));
		return is_string($v4) ? $v4 : $ip;
	}
	$out = @inet_ntop($bin);
	return is_string($out) ? $out : $ip;
}

// The network a rate counter is keyed by. An IPv4 address counts as itself. An
// IPv6 client is handed a /64 and can use a new address out of it for every
// request, so per-address counters never fill; all of a /64 shares one counter.
function gv_ip_net($ip) {
	$ip = (string)$ip;
	if (strpos($ip, ':') === false) { return $ip; }
	$bin = @inet_pton($ip);
	if ($bin === false || strlen($bin) !== 16) { return $ip; }
	$net = @inet_ntop(substr($bin, 0, 8) . "\0\0\0\0\0\0\0\0");
	return is_string($net) ? $net . '/64' : $ip;
}

// The network the token mint counter (mint:) and the per-IP CAPTCHA budget (cpi:) are keyed by, and nothing else: f['ipn'], or
// for an IPv6 client its wider /56 or /48 when limits.v6_mint_prefix says so (a subscriber with a routed /48 has 65,536 /64s).
function gv_mint_net(array $f, array $cfg) {
	$bits = $cfg['limits']['v6_mint_prefix'];
	if ($bits === 64 || strpos($f['ip'], ':') === false) { return $f['ipn']; }
	$bin = @inet_pton($f['ip']);
	if ($bin === false || strlen($bin) !== 16) { return $f['ipn']; }
	$net = @inet_ntop(str_pad(substr($bin, 0, intdiv($bits, 8)), 16, "\0"));
	return is_string($net) ? $net . '/' . $bits : $f['ipn'];
}

// Count request headers: getallheaders() when the SAPI provides it, else the
// HTTP_* entries of the server array.
function gv_header_count(array $server) {
	if (function_exists('getallheaders')) {
		$h = @getallheaders();
		if (is_array($h) && count($h) > 0) { return count($h); }
	}
	$n = 0;
	foreach ($server as $k => $v) {
		if (strncmp($k, 'HTTP_', 5) === 0) { $n++; }
	}
	return $n;
}

// The path of a request URI. parse_url() reads "//index.php/pay/callback" as the host "index.php" with the path "/pay/callback", and gives up on
// "/a:80": the guard then judged another path than the server opened, up to an exempt one (until 2026.12.39). A web server opens "//x" as "/x". Pure.
function gv_uri_path($uri) {
	if (strncmp((string)$uri, '/', 1) !== 0) { $path = parse_url((string)$uri, PHP_URL_PATH); return is_string($path) && $path !== '' ? $path : '/'; }
	return '/' . ltrim(preg_replace('/[\x00-\x1F\x7F]/', '_', substr($uri, 0, strcspn($uri, '?#'))), '/');
}

// Gather every fact the guard needs from the request. The only caller passes
// the superglobals; every other function takes this array.
function gv_facts(array $server, array $get, array $cookie, array $cfg) {
	$uri  = isset($server['REQUEST_URI']) ? (string)$server['REQUEST_URI'] : '/';
	$path = gv_uri_path($uri);
	$https = false;
	if (!empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off') { $https = true; }
	// X-Forwarded-Proto is believed only from a proxy / CDN the operator listed (cdn_ranges): any client can send it, and a Secure cookie
	// that a plain-HTTP browser then refuses to store is a challenge loop.
	$ranges = array_merge($cfg['cdn_ranges'], $cfg['cdn_ranges_feed']);
	if (isset($server['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$server['HTTP_X_FORWARDED_PROTO']) === 'https' && gv_peer_trusted($server, $ranges)) { $https = true; }
	$name = (string)$cfg['cookie_name'];
	$ip   = gv_ip_canon(gv_client_ip($server, $ranges));
	$cookies = gv_cookie_values($name, $cookie, isset($server['HTTP_COOKIE']) ? $server['HTTP_COOKIE'] : '');
	return array(
		'rid'     => gv_rid(),
		'ip'      => $ip,
		'ipn'     => gv_ip_net($ip),
		'method'  => isset($server['REQUEST_METHOD']) ? strtoupper((string)$server['REQUEST_METHOD']) : 'GET',
		'path'    => $path,
		'query'   => isset($server['QUERY_STRING']) ? (string)$server['QUERY_STRING'] : '',
		'params'  => $get,
		'ua'      => isset($server['HTTP_USER_AGENT']) ? (string)$server['HTTP_USER_AGENT'] : '',
		'accept'  => isset($server['HTTP_ACCEPT']) ? (string)$server['HTTP_ACCEPT'] : '',
		'al'      => isset($server['HTTP_ACCEPT_LANGUAGE']) ? (string)$server['HTTP_ACCEPT_LANGUAGE'] : '',
		'sf'      => isset($server['HTTP_SEC_FETCH_MODE']) ? (string)$server['HTTP_SEC_FETCH_MODE'] : '',
		'xrw'     => isset($server['HTTP_X_REQUESTED_WITH']) ? (string)$server['HTTP_X_REQUESTED_WITH'] : '',
		'app'     => isset($server['HTTP_X_REQUESTED_WITH']) ? gv_app_name($server['HTTP_X_REQUESTED_WITH']) : '',
		'xgv'     => isset($server['HTTP_X_GV']) ? (string)$server['HTTP_X_GV'] : '',
		'xgvp'    => isset($server['HTTP_X_GV_P']) ? (string)$server['HTTP_X_GV_P'] : '',
		'xga'     => isset($server['HTTP_X_GV_A']) ? (string)$server['HTTP_X_GV_A'] : '',
		'xgs'     => isset($server['HTTP_X_GV_S']) ? (string)$server['HTTP_X_GV_S'] : '',
		'referer' => isset($server['HTTP_REFERER']) ? (string)$server['HTTP_REFERER'] : '',
		'hc'      => gv_header_count($server),
		'https'   => $https,
		'cookie'  => $cookies ? $cookies[0] : '',
		'cookies' => $cookies,
		'testck'  => (isset($cookie[$name . 't']) && is_string($cookie[$name . 't'])) ? $cookie[$name . 't'] : '',
		'capck'   => (isset($cookie[$name . 'c']) && is_string($cookie[$name . 'c'])) ? $cookie[$name . 'c'] : '',
		'typeck'  => (isset($cookie[$name . 'p']) && is_string($cookie[$name . 'p'])) ? $cookie[$name . 'p'] : '',      // the solved CAPTCHA types (guard/captypes.php)
		'tickck'  => (isset($cookie[$name . 'f']) && is_string($cookie[$name . 'f'])) ? $cookie[$name . 'f'] : '',      // the ticket of a "does not load" claim
		'staffck' => (isset($cookie['_gvs']) && is_string($cookie['_gvs'])) ? $cookie['_gvs'] : '',   // staff bypass (2026.12.05)
	);
}

// Every value the client sent for the token cookie, PHP's own pick first.
//
// Two reasons this is not just $_COOKIE[$name]. `Cookie: _gv[]=x` makes PHP
// build an array, and casting that to string raised a warning any visitor could
// trigger. And when a browser holds two cookies of the same name (an old one
// from another path or domain next to the fresh one) PHP keeps only the first:
// if that is the stale one the visitor is challenged forever. So every
// candidate is collected and the caller accepts the first that verifies.
function gv_cookie_values($name, array $cookie, $raw) {
	$out = array();
	if (isset($cookie[$name]) && is_string($cookie[$name]) && $cookie[$name] !== '') {
		$out[] = $cookie[$name];
	}
	if (is_string($raw) && $raw !== '' && strlen($raw) <= 16384) {
		foreach (explode(';', $raw) as $pair) {
			$eq = strpos($pair, '=');
			if ($eq === false || trim(substr($pair, 0, $eq)) !== $name) { continue; }
			$v = urldecode(trim(substr($pair, $eq + 1)));
			if ($v !== '' && !in_array($v, $out, true)) { $out[] = $v; }
			if (count($out) >= 4) { break; }
		}
	}
	return $out;
}

// AJAX: X-Requested-With: XMLHttpRequest (any case), or a GET whose Accept does not ask for HTML. Any other X-Requested-With says nothing:
// the Android WebView puts the package name of its app there on every request, page views included (com.instagram.android), so the browser
// inside Instagram, Telegram or any other app is judged like any browser (2026.12.43; before, the header alone made it AJAX).
function gv_is_ajax(array $f) {
	if (strcasecmp(trim((string)$f['xrw']), 'XMLHttpRequest') === 0) { return true; }
	if ((string)$f['method'] === 'GET' && stripos((string)$f['accept'], 'text/html') === false) { return true; }
	return false;
}

// Navigation: a top-level HTML page load. Sec-Fetch-Mode: navigate strengthens
// the signal but its absence never negates it (old browsers do not send it).
function gv_is_nav(array $f) {
	if ((string)$f['method'] !== 'GET') { return false; }
	if (stripos((string)$f['accept'], 'text/html') === false) { return false; }
	if (gv_is_ajax($f)) { return false; }
	return true;
}

// Gate: a request that must carry a valid token. Every GET is one.
//
// gv_is_nav stays a DESCRIPTION of the request (it feeds the log, the score and
// the analyzer's features) but it reads Accept and X-Requested-With, which the
// client chooses. Deciding the challenge on it let any client through that did
// not ask for HTML - the default of curl and of every HTTP library. A real
// browser's XHR and fetch() carry the token cookie its page load obtained, so
// they are unaffected; server-to-server GETs (feeds, callbacks, cron URLs,
// monitors) must be listed in exempt_paths / exempt_params, as they always had
// to be. POST is never gated: the handshake itself is a POST, and payment
// callbacks and webhooks stay untouched.
//
// $trust_headers = true is the old behaviour (gate only what looks like a
// navigation). It exists as a rollback switch, not as a recommended setting.
//
// HEAD is gated like GET: it runs the application just the same. OPTIONS never
// is (a CORS preflight carries no cookies). Every other method (POST, PUT, ...)
// is gated too, because most applications render the same page for a POST as
// for a GET, which made POST the next way round the challenge. But a POST is
// also how a payment gateway calls back, so that half is only ENFORCED when
// challenge.gate_post is on (gv_gate_enforced); until then it is logged as a
// shadow challenge, which shows exactly which endpoints would be affected.
function gv_is_gate(array $f, $trust_headers = false) {
	$m = (string)$f['method'];
	if ($trust_headers) { return gv_is_nav($f); }
	return $m !== 'OPTIONS';
}

// Whether the page rules (challenge, score block) are enforced for this method.
function gv_gate_enforced(array $f, $gate_post) {
	$m = (string)$f['method'];
	if ($m === 'GET' || $m === 'HEAD') { return true; }
	return (bool)$gate_post;
}

// Major version claimed by a modern browser UA, or 0 when none is claimed.
function gv_ua_modern_major($ua) {
	$m = array();
	if (preg_match('#(?:Chrome|Firefox|Edg)/(\d+)#i', (string)$ua, $m)) { return (int)$m[1]; }
	return 0;
}

// Static request scoring. Returns array(score, reasons[]). Pure.
function gv_score(array $f, $hp_hist) {
	$score   = 0;
	$reasons = array();
	$ua      = isset($f['ua']) ? (string)$f['ua'] : '';
	if (trim($ua) === '') {
		$score += 40;
		$reasons[] = 'UA_EMPTY';
	}
	$lua = strtolower($ua);
	$sig = array(
		'python-requests', 'python-urllib', 'curl/', 'wget/', 'go-http-client',
		'scrapy', 'okhttp', 'libwww', 'httpclient', 'java/', 'node-fetch', 'axios/',
	);
	foreach ($sig as $s) {
		if ($lua !== '' && strpos($lua, $s) !== false) {
			$score += 30;
			$reasons[] = 'UA_SCRIPT';
			break;
		}
	}
	if (gv_is_nav($f) && (string)$f['al'] === '') {
		$score += 15;
		$reasons[] = 'NO_AL';
	}
	if (gv_ua_modern_major($ua) >= 80 && (string)$f['sf'] === '') {
		$score += 20;
		$reasons[] = 'NO_SF';
	}
	if ((int)$f['hc'] < 5) {
		$score += 15;
		$reasons[] = 'FEW_HDR';
	}
	if ($hp_hist) {
		$score += 40;
		$reasons[] = 'HP_HIST';
	}
	return array($score, $reasons);
}

// Exemption test: path prefix, or a configured query parameter whose value
// prefix-matches. Pure.
//
// Two ways a client could award itself an exemption are closed here:
//   * a path that only LOOKS like it is under an exempt prefix. The web server
//     resolves "/admin/../product/x" to "/product/x" before the application sees
//     it, so a path with a dot segment, an empty segment or an encoded slash or
//     dot is never exempt by prefix.
//   * exempt_params on an SEO URL. "?route=payment/x" appended to a product URL
//     is just a parameter the client typed. A parameter exemption only counts on
//     the front controller ($param_paths, by default "/" and "/index.php"),
//     where the parameter really selects what runs.
function gv_is_exempt(array $f, array $exempt_paths, array $exempt_params, $param_paths = null) {
	$path = (string)$f['path'];
	if (gv_path_has_prefix($path, $exempt_paths)) { return true; }
	if (is_array($param_paths) && !in_array($path, $param_paths, true)) { return false; }
	$params = isset($f['params']) && is_array($f['params']) ? $f['params'] : array();
	foreach ($exempt_params as $name => $prefixes) {
		if (!isset($params[$name]) || !is_string($params[$name])) { continue; }
		$value = $params[$name];
		foreach ((array)$prefixes as $pre) {
			$pre = (string)$pre;
			if ($pre !== '' && strncmp($value, $pre, strlen($pre)) === 0) { return true; }
		}
	}
	return false;
}

// log_skip_params: true when this request is to be left out of the log because one of its query parameters starts with a configured value
// (the matching of exempt_params, through the same function, on the same front-controller paths). Free while the list is empty. Pure.
function gv_log_params_skipped(array $f, array $cfg) {
	return !empty($cfg['log_skip_params']) && gv_is_exempt($f, array(), (array)$cfg['log_skip_params'], isset($cfg['exempt_params_paths']) ? $cfg['exempt_params_paths'] : null);
}

// log_sample.exempt: true when this exempt request is NOT to be logged. 1 logs every one, 0 none, in between a random share.
// $draw (0..1) is injectable for tests.
function gv_exempt_sampled_out($share, $draw = null) {
	if ($share >= 1.0) { return false; }
	if ($share <= 0.0) { return true; }
	$draw = $draw === null ? mt_rand() / mt_getrandmax() : (float)$draw;
	return $draw >= $share;
}

// One IPv4 / IPv6 address or CIDR, like an IP-list entry (panel gp_ipl_parse_entry): array('v' => 4|6, 's' => first, 'e' => last, 'p' => prefix)
// as packed binary strings, or null. Host bits are masked; an IPv4-mapped IPv6 address is the IPv4 address it carries.
function gv_ip_entry_parse($token) {
	if (!is_string($token) || $token === '' || strpbrk($token, "% \t") !== false) { return null; }
	$slash = strpos($token, '/');
	$addr = $slash === false ? $token : substr($token, 0, $slash);
	$tail = $slash === false ? null : substr($token, $slash + 1);
	if ($tail !== null && !preg_match('/^[0-9]{1,3}$/', $tail)) { return null; }
	if (filter_var($addr, FILTER_VALIDATE_IP) === false) { return null; }
	$bin = @inet_pton($addr);
	if ($bin === false) { return null; }
	$bits = strlen($bin) * 8;
	$prefix = $tail === null ? $bits : (int)$tail;
	if ($prefix > $bits) { return null; }
	if ($bits === 128 && strncmp($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) {
		if ($prefix < 96) { return null; }
		$bin = substr($bin, 12);
		$bits = 32;
		$prefix -= 96;
	}
	$s = '';
	$e = '';
	for ($i = 0; $i < strlen($bin); $i++) {
		$keep = max(0, min(8, $prefix - $i * 8));
		$mask = $keep === 0 ? 0 : ((0xFF << (8 - $keep)) & 0xFF);
		$b = ord($bin[$i]);
		$s .= chr($b & $mask);
		$e .= chr(($b & $mask) | (~$mask & 0xFF));
	}
	return array('v' => $bits === 32 ? 4 : 6, 's' => $s, 'e' => $e, 'p' => $prefix);
}

function gv_ip_entry_text(array $en) {
	$full = $en['v'] === 4 ? 32 : 128;
	return inet_ntop($en['s']) . ($en['p'] === $full ? '' : '/' . $en['p']);
}

// log_skip_ips compiled to sorted-free [first, last] pairs per family and cached in guard/logskip.cache.php (the list it was built from is stored
// with it, so a changed list recompiles once). GV_LOGSKIP_CACHE moves the file (tests).
function gv_ip_skip_compiled(array $list) {
	static $mem = null;
	if ($mem !== null && $mem['list'] === $list) { return $mem; }
	$file = getenv('GV_LOGSKIP_CACHE');
	if (!is_string($file) || $file === '') { $file = __DIR__ . '/logskip.cache.php'; }
	$c = is_file($file) ? @include $file : false;
	if (is_array($c) && isset($c['list']) && $c['list'] === $list) { return $mem = $c; }
	$c = array('list' => $list, 'v4' => array(), 'v6' => array());
	foreach ($list as $token) {
		$en = gv_ip_entry_parse(trim((string)$token));
		if ($en !== null) { $c[$en['v'] === 4 ? 'v4' : 'v6'][] = array($en['s'], $en['e']); }
	}
	$tmp = $file . '.tmp' . getmypid();
	if (@file_put_contents($tmp, "<?php\nif (!defined('GV_BOOT')) { exit; }\nreturn " . var_export($c, true) . ";\n", LOCK_EX) !== false) {
		if (!@rename($tmp, $file)) { @unlink($tmp); }
	}
	return $mem = $c;
}

// True when this client address is in log_skip_ips. Free while the list is empty.
function gv_ip_log_skipped($ip, array $list) {
	if (!$list) { return false; }
	$bin = @inet_pton((string)$ip);
	if ($bin === false) { return false; }
	if (strlen($bin) === 16 && strncmp($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) { $bin = substr($bin, 12); }
	$c = gv_ip_skip_compiled($list);
	foreach ($c[strlen($bin) === 4 ? 'v4' : 'v6'] as $r) {
		if ($bin >= $r[0] && $bin <= $r[1]) { return true; }
	}
	return false;
}

// The URL prefix the admin panel wrote into <log_dir>/.panel-path (panel/index.php), e.g. "/gv-admin/", or '' when there is none or it
// is not a plain directory prefix. One small file read per request, only while log_skip_panel is on.
function gv_panel_prefix($log_dir) {
	$v = @file_get_contents(rtrim((string)$log_dir, '/\\') . '/.panel-path', false, null, 0, 202);
	if (!is_string($v)) { return ''; }
	$v = trim($v);
	if (strlen($v) < 3 || strlen($v) > 200 || $v[0] !== '/' || substr($v, -1) !== '/' || !preg_match('#^/[A-Za-z0-9._~/-]+/$#', $v) || strpos($v, '..') !== false) { return ''; }
	return $v;
}

// Prefix match for exempt_paths and log_skip_paths. A path with a dot
// segment, an empty segment or an encoded slash, dot or backslash never
// matches (see gv_is_exempt): "/gv-admin/../product/x" is not under /gv-admin/.
function gv_path_has_prefix($path, array $prefixes) {
	$path = (string)$path;
	if (strpos($path, '/.') !== false || strpos($path, '//') !== false
		|| stripos($path, '%2f') !== false || stripos($path, '%2e') !== false
		|| stripos($path, '%5c') !== false || strpos($path, '\\') !== false) {
		return false;
	}
	foreach ($prefixes as $p) {
		$p = (string)$p;
		if ($p !== '' && strncmp($path, $p, strlen($p)) === 0) { return true; }
	}
	return false;
}

// Known-bot UA match. Returns the matched name or "". Pure.
function gv_match_bot($ua, array $known_bots) {
	$lua = strtolower((string)$ua);
	if ($lua === '') { return ''; }
	foreach ($known_bots as $b) {
		$b = strtolower((string)$b);
		if ($b !== '' && strpos($lua, $b) !== false) { return $b; }
	}
	return '';
}

// Whether a known_bots name is also a link-preview fetcher (config preview_bots, compared lowercase). Such a name (facebookexternalhit)
// is a crawler only when its network check passes; when the check refutes it, it is a link preview, never BOT_FAKE (2026.12.15). Pure.
function gv_bot_is_preview(array $cfg, $bot) {
	$bot = strtolower((string)$bot);
	if ($bot === '') { return false; }
	foreach ((isset($cfg['preview_bots']) && is_array($cfg['preview_bots'])) ? $cfg['preview_bots'] : array() as $p) {
		if (strtolower((string)$p) === $bot) { return true; }
	}
	return false;
}

// The AS numbers a known bot must crawl from (config bot_asns), as positive ints; an empty list means the bot is verified by reverse
// DNS (bot_suffixes) as before. A value that is not an AS number is dropped. Pure.
function gv_bot_asns(array $cfg, $bot) {
	$m = isset($cfg['bot_asns']) && is_array($cfg['bot_asns']) ? $cfg['bot_asns'] : array();
	$l = isset($m[$bot]) ? (array)$m[$bot] : array();
	$out = array();
	foreach ($l as $a) {
		if ((is_int($a) || (is_string($a) && ctype_digit($a))) && (int)$a > 0 && (int)$a <= 4294967295 && !in_array((int)$a, gv_shared_asns(), true)) { $out[] = (int)$a; }
	}
	return $out;
}

// ---- Known bots verified by their operator's published IP range list (2026.12.10)
//
// config bot_ranges: name => the URL of the list the operator publishes (OpenAI, Perplexity, Anthropic: JSON, prefixes[].ipv4Prefix).
// An auto-updated list with destination "bot" and the same URL downloads it (panel/feeds.php, the feeds cron job) and writes one file,
// lists/botrange-<first 16 hex of sha1(url)>.txt: a header line "#gv-botrange v1 v6=<n>" then one canonical IPv4 CIDR per line. The file
// is rewritten on every successful download, so its age is the age of the last good download.

// A list keeps working at any age: an operator's ranges change slowly, and a host that cannot reach the operator (a failed download, or a
// list pasted by hand) must not lose its verified crawlers. Older than this, the Health page and the list's row warn (panel/feeds.php).
define('GV_BOT_RANGES_WARN_AGE', 2592000);     // 30 days

// The range-list URL of a known bot (config bot_ranges), or ''. Only an https URL counts. Pure.
function gv_bot_range_url(array $cfg, $bot) {
	$m = isset($cfg['bot_ranges']) && is_array($cfg['bot_ranges']) ? $cfg['bot_ranges'] : array();
	$u = isset($m[$bot]) && is_string($m[$bot]) ? trim($m[$bot]) : '';
	return (strncasecmp($u, 'https://', 8) === 0 && strlen($u) <= 500) ? $u : '';
}

function gv_bot_range_file($url) {
	return gv_iplist_dir() . '/botrange-' . substr(sha1((string)$url), 0, 16) . '.txt';
}

// array(state, cidrs, v6 dropped, mtime) of a range file. state: ok (any age) | missing | invalid. Never throws.
function gv_bot_range_load($url, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$path = gv_bot_range_file($url);
	$mt = @filemtime($path);
	if ($mt === false) { return array('missing', array(), 0, 0); }
	$raw = @file_get_contents($path, false, null, 0, 262144);
	if (!is_string($raw) || strncmp($raw, '#gv-botrange v1', 15) !== 0) { return array('invalid', array(), 0, $mt); }
	$lines = explode("\n", $raw);
	$v6 = preg_match('/\bv6=(\d+)/', $lines[0], $m) ? (int)$m[1] : 0;
	$cidrs = array();
	foreach (array_slice($lines, 1) as $l) { $l = trim($l); if ($l !== '' && $l[0] !== '#') { $cidrs[] = $l; } }
	if (!$cidrs) { return array('invalid', array(), $v6, $mt); }
	return array('ok', $cidrs, $v6, $mt);
}

// In-band verdict of a known bot verified by its operator's range list: 'ok' when the address is inside the list, 'bad' when it is not,
// '' when it cannot tell (there is no list, or it is unreadable; an IPv6 client while the list had IPv6 ranges that the
// IPv4-only download dropped). '' must never pass: the caller fails closed. Never throws.
function gv_bot_range_verdict($ip, $url, $now = null) {
	$ip = (string)$ip;
	if ($url === '' || $ip === '') { return ''; }
	$l = gv_bot_range_load($url, $now);
	if ($l[0] !== 'ok') { return ''; }
	if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { return $l[2] > 0 ? '' : 'bad'; }
	foreach ($l[1] as $c) { if (gv_cidr_match($ip, $c)) { return 'ok'; } }
	return 'bad';
}

// AS numbers shared by many unrelated customers (public clouds and CDNs). Anyone can rent an address there, so such an AS proves nothing
// about who is crawling: gv_bot_asns() drops them, whatever the config says. AWS 16509 14618 8987, Azure 8075 8068 8069, Google Cloud
// 15169 396982 19527 36040 139070, Cloudflare 13335 209242, Oracle 31898, DigitalOcean 14061, Hetzner 24940, OVH 16276, Linode 63949,
// Alibaba 45102 37963, Tencent 132203, Fastly 54113, Akamai 20940 16625.
function gv_shared_asns() {
	return array(16509, 14618, 8987, 8075, 8068, 8069, 15169, 396982, 19527, 36040, 139070, 13335, 209242, 31898, 14061, 24940, 16276, 63949,
		45102, 37963, 132203, 54113, 20940, 16625);
}

// In-band verdict of a known bot verified by its network: 'ok' when the address is in one of $asns, 'bad' when the ASN database
// names another AS, '' when it cannot tell (no database, or the address is not in it). '' must never pass: the caller fails closed.
// $asn_of is gv_geo_asn (injectable for tests); it is called only when the database file exists.
function gv_bot_asn_verdict($ip, array $asns, $db_present, $asn_of = 'gv_geo_asn') {
	if (!$asns || !$db_present || (string)$ip === '') { return ''; }
	$a = (int)call_user_func($asn_of, (string)$ip, true);
	if ($a <= 0) { return ''; }
	return in_array($a, $asns, true) ? 'ok' : 'bad';
}

// Fixed-window counters, any number in ONE round trip. $items is a list of
// array(key, window); returns the matching list of counts (0 in degraded mode).
//
// Per counter the pipeline is SET key 0 EX window NX, INCR key, TTL key. The SET
// creates the key WITH its TTL, so a counter normally cannot exist without one.
// The one remaining race - the key expires between SET NX and INCR, so INCR
// re-creates it bare - is caught by the TTL reply (-1) and repaired with an
// EXPIRE. Counting is unchanged (first hit 1, then 2, 3, ...) and a failed read
// still folds to 0 (fail-open).
function gv_bump_many($conn, array $items, array $extra = array(), &$extra_out = null) {
	$counts = array_fill(0, count($items), 0);
	$extra_out = array_fill(0, count($extra), false);
	if (!gv_redis_alive($conn) || (!$items && !$extra)) { return $counts; }
	// $extra commands ride in the same write (and the same round trip) ahead of
	// the counters; their replies come back in $extra_out.
	$cmds = array_values($extra);
	$n0 = count($cmds);
	foreach ($items as $it) {
		foreach (gv_bump_cmds($it[0], $it[1]) as $c) { $cmds[] = $c; }
	}
	$r = gv_redis_pipeline($conn, $cmds);
	if ($r === false) { return $counts; }
	for ($i = 0; $i < $n0; $i++) { $extra_out[$i] = $r[$i]; }
	$repair = array();
	foreach ($items as $i => $it) {
		$res = gv_bump_result($r[$n0 + $i * 3 + 1], $r[$n0 + $i * 3 + 2]);
		$counts[$i] = $res[0];
		if ($res[1]) { $repair[] = array('EXPIRE', $it[0], (string)(int)$it[1]); }
	}
	if ($repair) { gv_redis_pipeline($conn, $repair); }
	return $counts;
}

// One counter. Returns the current count, or 0 in degraded mode.
function gv_bump($conn, $key, $window) {
	$n = gv_bump_many($conn, array(array($key, $window)));
	return $n[0];
}

// --------------------------------------------------------------------------
// Logging
// --------------------------------------------------------------------------

// The query string with the VALUE of every sensitive parameter replaced by ***: "token=abc&page=2" -> "token=***&page=2". A name is sensitive
// when it (decoded, lower-case, without a trailing [..]) is in $names. Order, spelling and everything else are kept, so the log stays
// readable and the caller's length cap still applies. Pure.
function gv_redact_query($query, array $names) {
	$query = (string)$query;
	if ($query === '' || !$names) { return $query; }
	$set = array_flip(array_map('strtolower', $names));
	$parts = explode('&', $query);
	foreach ($parts as $i => $part) {
		$eq = strpos($part, '=');
		$raw = $eq === false ? $part : substr($part, 0, $eq);
		$name = strtolower(rawurldecode(str_replace('+', ' ', $raw)));
		$br = strpos($name, '[');
		if ($br !== false) { $name = substr($name, 0, $br); }
		if (isset($set[$name]) && ($eq !== false)) { $parts[$i] = $raw . '=***'; }
	}
	return implode('&', $parts);
}

// Build the log row in the documented key order. Pure.
// The product_id an "add to basket" POST sends (OpenCart's checkout/cart/add, or an address ending in /cart/add or /basket/add; the panel's
// gp_cart_add() knows the same ones), '' for anything else. A number only; nothing else of the body is ever logged.
function gv_basket_product(array $f) {
	$id = $_POST['product_id'] ?? null;
	if (!is_string($id) || strlen($id) > 12 || !ctype_digit($id)) { return ''; }
	foreach (array('route', '_route_') as $k) {
		if (isset($f['params'][$k]) && is_string($f['params'][$k]) && preg_match('~(^|/)(cart|basket)[/.|]add$~i', trim($f['params'][$k], '/'))) { return $id; }
	}
	return preg_match('~/(cart|basket)/add(/|$)~i', rawurldecode((string)$f['path'])) ? $id : '';
}

function gv_log_row(array $f, array $st, $act, $sh, $t0) {
	$ua  = (string)$f['ua'];
	$ref = '';
	if ((string)$f['referer'] !== '') {
		$host = parse_url((string)$f['referer'], PHP_URL_HOST);
		if (is_string($host)) { $ref = gv_cut($host, 100); }
	}
	$row = array(
		'v'   => 5,
		'rid' => isset($f['rid']) ? (string)$f['rid'] : '',
		'ts'  => round(microtime(true), 3),
		'ip'  => (string)$f['ip'],
		'ua'  => gv_cut($ua, 512),
		'uah' => substr(md5($ua), 0, 12),
		'm'   => gv_cut((string)$f['method'], 16),
		'p'   => gv_cut((string)$f['path'], 200),
		'q'   => gv_cut(gv_redact_query($f['query'], isset($f['redact']) ? (array)$f['redact'] : gv_cfg_defaults(array())['log_redact_params']), 100),
		'aj'  => gv_is_ajax($f) ? 1 : 0,
		'nav' => gv_is_nav($f) ? 1 : 0,
		'gate' => (int)($st['gate'] ?? 0),
		'tok' => (string)$st['tok'],
		'dev' => (string)$st['dev'],
		'sf'  => gv_cut((string)$f['sf'], 32),
		'al'  => ((string)$f['al'] !== '') ? 1 : 0,
		'hc'  => (int)$f['hc'],
		'sc'  => (int)$st['sc'],
		'esc' => (int)$st['esc'],
		'rs'  => array_values($st['rs']),
		'cd'  => (int)$st['cd'],
		'cdh' => (int)($st['cdh'] ?? 0),
		'cdd' => (int)($st['cdd'] ?? 0),
		'ciu' => (int)$st['ciu'],
		'ci'  => (int)$st['ci'],
		'rd'  => (int)$st['rd'],
		'hp'  => (int)$st['hp'],
		'bot' => (string)$st['bot'],
		'ref' => $ref,
		'botv' => (string)$st['botv'],
		'rep' => (int)$st['rep'],
		'ml'  => (int)$st['ml'],
		'clf' => (int)$st['clf'],
		'hold' => (int)$st['hold'],
		'ovr' => (string)$st['ovr'],
		'act' => (string)$act,
		'sh'  => (int)$sh,
		'ms'  => round((microtime(true) - $t0) * 1000, 2),
	);
	// GeoIP result, only on a request where a lookup ran: cc is '' for an unknown
	// country, asn is 0 for an unknown AS. A row without the key was not looked up.
	if (isset($f['cc'])) { $row['cc'] = (string)$f['cc']; }
	if (isset($f['asn'])) { $row['asn'] = (int)$f['asn']; }
	// CAPTCHA and headless signals, short keys, only when they apply: cap = show | ok | wrong | fail | exp | inv | esc,
	// ct = seconds a solved CAPTCHA took, tl = 'c' for a request that carried a CAPTCHA-level token, hs = the headless
	// score and hf = the letters of the signals that fired (never a raw value).
	if (!empty($st['cap'])) { $row['cap'] = (string)$st['cap']; }
	// cty = the CAPTCHA type of a CAPTCHA row (the one asked for), cfb = f | b when the built-in puzzle took its place (the service does not work |
	// the browser said so) and s | t, the puzzle, tt = the solved types this request holds (guard/captypes.php gv_ct_log_codes).
	if (!empty($st['cap']) && !empty($st['cty'])) { $row['cty'] = (string)$st['cty']; }
	if (!empty($st['cap']) && !empty($st['cfb'])) { $row['cfb'] = (string)$st['cfb']; }
	if (isset($st['ct'])) { $row['ct'] = (int)$st['ct']; }
	if (!empty($st['tt'])) { $row['tt'] = (string)$st['tt']; }
	if (!empty($st['cta'])) { $row['cta'] = (string)$st['cta']; }          // the type a temporary decision asks this client for
	if (!empty($st['tl'])) { $row['tl'] = (string)$st['tl']; }
	// ot = 1: this response set an observe token (challenge.observe_tokens). The row itself still has the token state the request
	// CAME with (tok m or b); the visitor's next requests carry tok o and the new device id.
	if (!empty($st['ot'])) { $row['ot'] = 1; }
	if (isset($st['hs'])) { $row['hs'] = (int)$st['hs']; $row['hf'] = (string)($st['hf'] ?? ''); }
	// bp = the product number a request puts in the basket (2026.12.42): an alert can then say how many DIFFERENT products a visitor added.
	if ($f['method'] === 'POST' && ($bp = gv_basket_product($f)) !== '') { $row['bp'] = $bp; }
	// app = the package name an Android app sent (2026.12.45), information only: nothing decides on it. hst = the status its check page was sent with.
	if (!empty($f['app'])) { $row['app'] = (string)$f['app']; }
	if (!empty($st['hst'])) { $row['hst'] = (int)$st['hst']; }
	return $row;
}

// What an EXEMPT row records about the visitor (2026.12.09): tok and dev of the request's token or observe cookie
// (gv_tok_from_cookies, the HMAC check of step 4; no Redis) and the reason STAFF when it carries a valid staff cookie. Log only:
// the request stays exempt whatever this finds, and nothing is scored, counted or limited. Pure apart from the clock.
function gv_exempt_log_state(array $st, array $f, array $cfg, $staff) {
	list($tok, $dev) = gv_tok_from_cookies($f['cookies'], $cfg['secret'], $cfg['token_ttl'], gv_observe_on($cfg));
	$st['tok'] = $tok;
	$st['dev'] = $dev;
	if ($staff) { $st['rs'][] = 'STAFF'; }
	return $st;
}

// Emit the single log line for this request.
function gv_emit(array $f, array $st, $act, $sh, $t0, $log_dir) {
	gv_confirm_context(array('f' => $f, 'st' => $st, 'log' => $log_dir));     // for gv_confirm_customer(); read by nothing else
	gv_log(gv_log_row($f, $st, $act, $sh, $t0), $log_dir);
}

// Arm outcome capture. Called immediately before every gv_run() path that
// RETURNS, and before none that exits.
//
// The distinction is the whole point: a return means the host application is
// about to run and produce a response nobody has recorded yet. An exit means
// the guard produced the response itself, and gv_log_row already recorded what
// it was in act - a second line describing our own 403 would be noise.
function gv_arm_outcome(array $cfg, array $f, $log_dir) {
	if (empty($cfg['capture_outcomes']) || defined('GV_DRY_RUN')) { return; }
	gv_capture_outcome(isset($f['rid']) ? $f['rid'] : '', $log_dir);
}

// Last Redis step of a request: record degraded mode (rd=1) when the
// connection was never opened or died on the way (fail-fast closes it), then
// release it. Call it BEFORE the log line, which reads $st['rd'].
//
// A Redis that answers but refuses to count (see gv_bump_result) is degraded
// too: rd=1 on the row, and one line in guard-errors.log.
function gv_finish($conn, array &$st, $close = true) {
	if (!gv_redis_alive($conn)) { $st['rd'] = 1; }
	$c = gv_redis_ctx();
	if (!empty($c['cmd_err'])) {
		$st['rd'] = 1;
		gv_errlog('redis_cmd_error', 'Redis refused a counter write (read-only, out of memory or loading?)');
		gv_redis_ctx(array('cmd_err' => false));
	}
	if ($close) { gv_redis_close($conn); }
}

// The ignored-check counter of this address + User-Agent (challenge.ignored_max): token-less page navigations since the last
// token this ip + UA was issued. Same identity as the escalation flag (gv_cesc_key): the address network and the User-Agent.
function gv_ignored_key(array $f) {
	return gv_key('chi:' . md5($f['ipn'] . '|' . substr(md5((string)$f['ua']), 0, 12)));
}

// Whether the ignored-check counter is on (challenge.ignored_max > 0). Pure.
function gv_ignored_on(array $cfg) {
	return isset($cfg['challenge']['ignored_max']) && (int)$cfg['challenge']['ignored_max'] > 0;
}

// Default per-request state, filled in as the flow progresses.
// botv/rep/ml/clf carry the offline verdicts: '' means no bot verdict was read,
// 0 is a neutral reputation, and -1 means no level was available.
// hold marks a request in the measured-but-never-enforced slice; ovr records an
// operator override.
function gv_state_new() {
	return array(
		'tok' => 'm', 'dev' => '', 'sc' => 0, 'rs' => array(), 'gate' => 0,
		'cd'  => 0, 'cdh' => 0, 'cdd' => 0, 'ciu' => 0, 'ci' => 0, 'rd' => 0, 'hp' => 0, 'bot' => '',
		'botv' => '', 'rep' => 0, 'ml' => -1, 'clf' => -1, 'esc' => 0,
		'hold' => 0, 'ovr' => '',
	);
}

// --------------------------------------------------------------------------
// Phase 2 verdicts
// --------------------------------------------------------------------------

// Fold the two bot verdict reads into 'bad', 'ok' or '' (no verdict). Pure.
// A bad verdict wins.
//
// The === '1' comparison is load-bearing: a read returns the string on a hit,
// null on a miss and FALSE on a command error or read timeout. Comparing
// against null treated a stalled Redis as a bad verdict, which stamped
// BOT_FAKE (+35) on a real crawler that will never solve a challenge. A read
// that failed is no signal at all.
function gv_bot_verdict_from($botbad, $botok) {
	if ($botbad === '1') { return 'bad'; }
	if ($botok === '1') { return 'ok'; }
	return '';
}

// Read the offline bot verification verdict for an address (one round trip).
function gv_bot_verdict($conn, $ip) {
	if (!gv_redis_alive($conn)) { return ''; }
	$r = gv_redis_pipeline($conn, array(
		array('GET', gv_key('botbad:' . $ip)),
		array('GET', gv_key('botok:' . $ip)),
	));
	if ($r === false) { return ''; }
	return gv_bot_verdict_from($r[0], $r[1]);
}

// --------------------------------------------------------------------------
// Phase 3 holdout
// --------------------------------------------------------------------------

// Deterministic holdout membership. Identity is the device id when the client
// has one, else its address. Returns false whenever holdout is disabled.
//
// Determinism is the whole point: an identity that flickered in and out of the
// holdout between requests would give useless measurements and an erratic
// experience. The 5% ceiling is deliberate - this is a measurement sample, not
// a bypass, and every request inside it is traffic nobody is protected from.
// The & 0x7FFFFFFF is not decoration: crc32 returns a signed int, and on a
// 32-bit PHP build roughly half of all identities hash negative, where the
// modulo is also negative and the comparison is always true. That would put
// half the traffic in the holdout instead of the configured few percent -
// exactly the bypass the clamp exists to prevent. Masking the sign bit costs
// one bit of a CRC and keeps the distribution uniform on every build.
function gv_is_holdout($ident, $salt, $pct) {
	$pct = (int)$pct;
	if ($pct <= 0 || (string)$ident === '') { return false; }
	if ($pct > 5) { $pct = 5; }
	return ((crc32((string)$salt . '|' . (string)$ident) & 0x7FFFFFFF) % 10000) < ($pct * 100);
}

// Fold the offline verdicts into the static score. Pure.
//
// Shadow-first: each signal is only ADDED when its toggle is on. With every
// toggle off the effective score equals the static score exactly, so the
// verdicts are visible in the logs long before they can change an outcome.
// BOT_FAKE is deliberately not gated here - it is already part of the static
// score, because an impersonator is a hard signal, not a shadow one.
//
// Round half away from zero, to an int, the same on every PHP version.
//
// PHP's own round() is not: up to 8.3 it pre-rounds to the precision a double
// holds (0.7 * 85 = 59.49999999999999 becomes 60), and 8.4 removed that step (it
// gives 59). The guard and the analyzer's replay must agree to the point, because
// a score one short of hard_block_score is the difference between a block and a
// pass. So the noise is removed explicitly, by taking the decimal text of the
// value at 12 places, and only then is it rounded. analyzer/decision.py php_round()
// does exactly the same, and scripts/panel and analyzer selftests compare the two.
function gv_round_int($x) {
	$v = (float)sprintf('%.12F', (float)$x);
	return (int)($v >= 0 ? floor($v + 0.5) : ceil($v - 0.5));
}

// The signature stays plain values on purpose: this function is mirrored in
// analyzer/decision.py and parity-tested case by case against it.
function gv_effective_score($sc, $rep, $ml, $clf, array $cfg) {
	$esc = (int)$sc;
	if (!empty($cfg['signals']['reputation']) && (int)$rep !== 0) {
		$esc += (int)$rep;
	}
	if (!empty($cfg['signals']['ml']) && (int)$ml >= 0) {
		$esc += gv_round_int((int)$ml * (float)$cfg['ml_weight']);
	}
	if (!empty($cfg['signals']['clf']) && (int)$clf >= 0) {
		$esc += gv_round_int((int)$clf * (float)$cfg['clf_weight']);
	}
	return $esc;
}

// Fold the override reads into 'allow', 'deny' or ''. Pure.
//
// Allow wins over deny: the operator's most specific intent is assumed to be
// the rescue, and a permissive override is the five-second fix when a real
// customer is stuck. Every comparison uses === '1' so a failed read is no signal.
//
// Both allow-by-device and allow-by-ip are honoured: a stuck customer who never
// completed the handshake has only an IP (no device id), and allow-by-ip is the
// documented rescue for that case. The per-device allow is checked first so a
// device allow still overrides an IP deny for the same client, and the IP allow
// is checked before the IP deny so allow-wins holds for IP identities too.
// A key that was not read (no device id) is passed as null.
//
// Temporary challenge (chal:<identity>, value '1' = the proof-of-work challenge, 'c' = the CAPTCHA): below allow and deny,
// 'c:<code>' = a CAPTCHA of one type, gv_ct_override_type; an older release does not know it and asks nothing),
// above nothing. Precedence, strictest restriction last: allow > deny > captcha > challenge. A device key and an IP key
// count the same; when both are set the CAPTCHA wins.
function gv_override_from($allow_dev, $allow_ip, $deny_dev, $deny_ip, $chal_dev = null, $chal_ip = null) {
	if ($allow_dev === '1') { return 'allow'; }
	if ($allow_ip  === '1') { return 'allow'; }
	if ($deny_dev  === '1') { return 'deny'; }
	if ($deny_ip   === '1') { return 'deny'; }
	if ($chal_dev === 'c' || $chal_ip === 'c' || (is_string($chal_dev) && strncmp($chal_dev, 'c:', 2) === 0) || (is_string($chal_ip) && strncmp($chal_ip, 'c:', 2) === 0)) { return 'captcha'; }
	if ($chal_dev === '1' || $chal_ip === '1') { return 'challenge'; }
	return '';
}

// What a temporary challenge / CAPTCHA override asks of this request: array(intended, served) like gv_rule_act. It is an operator
// action like an ENFORCED RULE, so it does not depend on enforce.challenge (that switch is the guard's own challenge; an override
// exists to challenge ONE client while the rest is in monitor mode). The client is challenged until it holds a valid token (a
// CAPTCHA override: a CAPTCHA-level token); only gated requests are asked, a CAPTCHA only for a page request when it can be drawn.
// A deny override acts like a challenge override: it needs no enforce switch (it is an explicit operator action).
function gv_override_act($ovr, $tok, $gate, $page, $level, $nav, $cap_ok) {
	if ($ovr !== 'challenge' && $ovr !== 'captcha') { return array('', ''); }
	return gv_rule_act(array('mode' => 'enforce', 'action' => $ovr), $tok, $gate, $page, $level, $nav, $cap_ok);
}

// Read an operator override (one round trip). Returns 'allow', 'deny' or ''.
function gv_override($conn, $ip, $dev) {
	if (!gv_redis_alive($conn)) { return ''; }
	$cmds = array(
		'allow_dev' => ($dev !== '') ? array('GET', gv_key('allow:' . $dev)) : null,
		'allow_ip'  => ($ip  !== '') ? array('GET', gv_key('allow:' . $ip))  : null,
		'deny_dev'  => ($dev !== '') ? array('GET', gv_key('deny:' . $dev))  : null,
		'deny_ip'   => array('GET', gv_key('deny:' . $ip)),
		'chal_dev'  => ($dev !== '') ? array('GET', gv_key('chal:' . $dev))  : null,
		'chal_ip'   => ($ip  !== '') ? array('GET', gv_key('chal:' . $ip))   : null,
	);
	$send = array_values(array_filter($cmds));
	$r = gv_redis_pipeline($conn, $send);
	if ($r === false) { return ''; }
	$v = array();
	$i = 0;
	foreach ($cmds as $label => $cmd) { $v[$label] = ($cmd === null) ? null : $r[$i++]; }
	return gv_override_from($v['allow_dev'], $v['allow_ip'], $v['deny_dev'], $v['deny_ip'], $v['chal_dev'], $v['chal_ip']);
}

// The Phase 1 decision, unchanged except that it now judges the effective
// score and honours a deny override. First match wins. Pure.
//
// $nav is "this request is subject to the page rules". gv_run passes the gate
// (gv_is_gate), which no longer depends on client-chosen headers; replay passes
// the logged gate. The parameter keeps its name because analyzer/decision.py
// mirrors this function argument for argument.
function gv_decide($esc, $over, $nav, $tok, $hard_block_score, $ovr) {
	if ($ovr === 'deny') { return '403'; }
	if ((int)$esc >= (int)$hard_block_score && $nav) { return '403'; }
	if ($over) { return '429'; }
	// Only gated requests reach this rule, so a POST is never challenged:
	// payment callbacks and webhooks stay untouched.
	if ($nav && $tok !== 'v') { return 'challenge'; }
	return 'allow';
}

// The action this request is actually SERVED, given which rules are switched on.
//
// gv_decide names the first rule that matches. That alone is not enough to act
// on: when the matching rule is switched off (or held out), the request used to
// be allowed outright, so the rules below it never ran. With rate limiting still
// in shadow, a token-less client that went over a limit was no longer
// challenged for the rest of the window; with blocking in shadow, the
// worst-scoring clients skipped the challenge a clean one got. So the rules that
// are off are masked out and the decision is taken again: what comes back is the
// highest-priority rule that both matches and is enforced, or 'allow'.
//
// $page says whether the page rules (score block, challenge) are enforced for
// this request's method (gv_gate_enforced). $share_in says whether this visitor is
// inside the challenge share (challenge.pct, gv_share_in): outside it the guard's own
// challenge is masked like a switched-off one, so a lower rule that is enforced (none
// is lower today) or 'allow' comes back. Pure; mirrored by analyzer/decision.py served().
function gv_served($esc, $over, $gate, $tok, $hard_block_score, $ovr, array $enforce, $hold, $page, $share_in = true) {
	$block = !empty($enforce['block']);
	$a = gv_decide(
		($block && $page && (int)$hold !== 1) ? $esc : -1,   // a score nobody enforces
		$over && !empty($enforce['ratelimit']),
		$gate && $page,
		$tok, max(0, (int)$hard_block_score),
		$ovr);                                                 // an operator deny is an explicit action: it needs no enforce switch
	if ($a === 'challenge' && (empty($enforce['challenge']) || (int)$hold === 1 || !$share_in)) { return 'allow'; }
	return $a;
}

// Whether a request that cannot be shown a CAPTCHA page (not an HTML navigation) is refused for one that applies to it ($why: an enforced
// captcha rule, a CAPTCHA override, an escalation or ignored checks). $strong: the refusal applies to this request: captcha.mode = strong, a
// type that is named, or in classic mode the full address of a product or listing page. Pure.
// analyzer/decision.py captcha_needed() is the same.
function gv_captcha_needed($strong, $gate, $method, $nav, $tl, $why, $cap_ok) {
	return $strong && $gate && $tl !== 'c' && ($method === 'GET' || $method === 'HEAD') && !$nav && $why && $cap_ok;
}

// What that does to the decision: the refusal takes the place of an allow or a browser check and is logged as a challenge
// (reason CAPT_NEEDED); a 403 or a 429 stays what it is. Pure. analyzer/decision.py captcha_needed_served() is the same.
function gv_captcha_needed_served($served, $needed) {
	return ($needed && ($served === 'allow' || $served === 'challenge')) ? 'challenge' : $served;
}

// Whether more than the present CAPTCHA setting may be in use: an outside service as the default, or another type switched on. Pure.
function gv_ct_wanted(array $cfg) {
	$c = $cfg['captcha'];
	if ($c['default'] !== '' || $c['on_arcaptcha'] || $c['on_turnstile'] || $c['on_recaptcha']) { return true; }
	$own = $c['mode'] === 'strong' ? $c['type'] : 'classic';
	return ($c['on_classic'] && $own !== 'classic') || ($c['on_shapes'] && $own !== 'shapes') || ($c['on_text'] && $own !== 'text');
}

// Whether the CAPTCHA of the configured mode can be drawn here (GD). Strong mode: guard/strong.php must be loaded.
function gv_cap_drawable(array $cfg) {
	return ($cfg['captcha']['mode'] === 'strong') ? gv_strong_available($cfg) : gv_captcha_available();
}

// Whether the score CAPTCHA is on (captcha.score > 0). Pure.
function gv_score_captcha_on(array $cfg) {
	return isset($cfg['captcha']['score']) && (int)$cfg['captcha']['score'] > 0;
}

// The score CAPTCHA (captcha.score, 2026.12.11): what it does with one request, given what the guard is about to SERVE.
//   'CAPT_SCORE'    the CAPTCHA is served instead (captcha.score_mode 'enforce');
//   'SH_CAPT_SCORE' it would be, and is only logged (score_mode 'log', or the holdout, which is never enforced against);
//   ''              it does not apply.
// It applies when the threshold is on ($threshold > 0) and the effective score reaches it, to a gated page navigation ($nav: gated,
// page rules enforced for the method, a GET that asks for HTML, not XHR / fetch()) that is about to be served allow or the browser check,
// holds no CAPTCHA-level token ($tl !== 'c'), can be shown the image ($cap_ok), and is not a known crawler still holding its pass
// ($crawler: a verified one, or one not refuted yet, that only got here over its rate budget or for an enforced rule). A 403 or 429
// that is served stays what it is; so does a CAPTCHA served for another reason. Exempt paths, allow lists, STAFF, an operator allow and
// a crawler or preview pass never get this far. The challenge share (challenge.pct) and enforce.challenge do not apply: score_mode is
// the switch. Pure; mirrored by analyzer/decision.py score_captcha().
function gv_score_captcha($esc, $served, $nav, $tl, $cap_ok, $hold, $crawler, $threshold, $mode) {
	if ((int)$threshold <= 0 || !$nav || $tl === 'c' || !$cap_ok || $crawler) { return ''; }
	if ($served !== 'allow' && $served !== 'challenge') { return ''; }
	if ((int)$esc < (int)$threshold) { return ''; }
	return ($mode === 'enforce' && (int)$hold !== 1) ? 'CAPT_SCORE' : 'SH_CAPT_SCORE';
}

// Observe tokens are on: the setting, and a real secret (a token signed with the public default could be forged, so none is
// issued and none is believed while the secret is unconfigured).
function gv_observe_on(array $cfg) {
	return !empty($cfg['challenge']['observe_tokens']) && $cfg['secret'] !== 'CHANGE_ME';
}

// A static file by its extension: the observe token is never set on one (a page view is what identifies a browser).
// The web server normally serves these without PHP; this is for the ones that reach it (a missing image, a router). Pure.
function gv_is_static_path($path) {
	return (bool)preg_match('#\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|tiff?|woff2?|ttf|otf|eot|mp[34]|webm|ogg|wav|pdf|zip|gz|rar|7z|xml|txt|json|webmanifest|csv)$#i', (string)$path);
}

// Whether this request gets an observe token (challenge.observe_tokens). Called only on the path where the guard has decided to
// let the request through without serving anything although it would have challenged it (monitor mode, the share, the
// holdout). Only a GET page view of a browser that holds no token: Accept asks for HTML, no XHR / fetch (X-Requested-With: XMLHttpRequest, or a
// Sec-Fetch-Mode other than navigate), not a static file, not the holdout (its identity must stay the address), not a client that
// claims a known crawler or a link-preview fetcher (unless the claim was refuted). Exempt paths, verified crawlers, preview passes,
// overrides and the honeypot returned long before this point. Never with the secret unconfigured: a token signed with the public
// default could be forged. Pure.
function gv_observe_eligible(array $cfg, array $f, array $st) {
	if (!gv_observe_on($cfg)) { return false; }
	if ($st['tok'] === 'v' || $st['tok'] === 'o' || (int)$st['hold'] === 1) { return false; }
	if ((string)$f['method'] !== 'GET' || !gv_is_nav($f)) { return false; }
	$sf = strtolower((string)$f['sf']);
	if ($sf !== '' && $sf !== 'navigate') { return false; }
	if (gv_is_static_path($f['path'])) { return false; }
	if ((string)$st['bot'] !== '' && (string)$st['botv'] !== 'bad') { return false; }
	if (gv_match_bot($f['ua'], $cfg['preview_bots']) !== '') { return false; }
	return true;
}

// Set the observe token. The response that carries it must not be stored by a shared cache and replayed to other visitors
// (they would all get this device id): LiteSpeed's page cache is told not to cache it (X-LiteSpeed-Cache-Control: no-cache) and
// browsers / proxies get Cache-Control: private, no-cache="Set-Cookie". The application runs after this and may set its own cache
// headers, so a header callback checks them once more just before they are sent and keeps them private. Only this one response
// is touched: a visitor that already holds a token never gets here. docs/02-ARCHITECTURE.md, "Observe tokens and page caches".
function gv_observe_issue(array $cfg, array $f, $token) {
	if (headers_sent()) { return false; }
	gv_set_token_cookie($cfg, $token, $f['https']);
	header('Cache-Control: private, no-cache="Set-Cookie"');
	header('X-LiteSpeed-Cache-Control: no-cache');
	header_register_callback('gv_observe_cache_guard');
	return true;
}

// Header callback for the response that sets an observe token: a Cache-Control the application set afterwards that would let a
// shared cache store the page (public, s-maxage, or no private / no-store at all) is replaced, and the LiteSpeed page cache is
// told again not to cache. Everything else the application sent is left as it is.
function gv_observe_cache_guard() {
	if (headers_sent()) { return; }
	$cc = null;
	$lscc = null;
	foreach (headers_list() as $h) {
		$p = strpos($h, ':');
		if ($p === false) { continue; }
		$name = strtolower(trim(substr($h, 0, $p)));
		if ($name === 'cache-control') { $cc = strtolower(trim(substr($h, $p + 1))); }
		if ($name === 'x-litespeed-cache-control') { $lscc = strtolower(trim(substr($h, $p + 1))); }
	}
	if ($cc === null || strpos($cc, 'public') !== false || strpos($cc, 's-maxage') !== false
		|| (strpos($cc, 'private') === false && strpos($cc, 'no-store') === false)) {
		header('Cache-Control: private, no-cache="Set-Cookie"');
	}
	if ($lscc === null || strpos($lscc, 'no-cache') === false) { header('X-LiteSpeed-Cache-Control: no-cache'); }
}

// --------------------------------------------------------------------------
// Responses
// --------------------------------------------------------------------------

function gv_send_403() {
	if (!headers_sent()) {
		http_response_code(403);
		header('X-LiteSpeed-Cache-Control: no-cache');
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
	}
	echo "403 Forbidden\n";
}

function gv_send_429() {
	if (!headers_sent()) {
		http_response_code(429);
		header('X-LiteSpeed-Cache-Control: no-cache');
		header('Retry-After: 60');
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
	}
	echo "429 Too Many Requests\n";
}

function gv_send_404() {
	if (!headers_sent()) {
		http_response_code(404);
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
	}
	echo "<!doctype html>\n<html><head><meta charset=\"utf-8\"><title>404 Not Found</title></head>"
		. "<body><h1>404 Not Found</h1></body></html>\n";
}

// --------------------------------------------------------------------------
// Staff bypass (2026.12.05)
// --------------------------------------------------------------------------
// A shop operator signed in to the OpenCart admin carries the cookie _gvs = <user id>|<expiry>|<HMAC-SHA256>, set by
// guard/integrations/opencart-staff.php (gv_staff_mark). While it is valid the guard treats the request like an enforced allow list:
// no rules, score, counters, browser check or CAPTCHA, logged as act allow_override with the reason STAFF. An invalid, expired or
// rotated cookie is ignored: the request is decided as if it had none (no penalty).
// The key is in guard/staff.key.php (a PHP exit line, then 64 hex characters; gv_staff_key_text), written by the panel (panel/staff.php), outside the
// overlay so no settings page, backup or audit line ever shows it. The same format is read by the integration file; keep both in step.

function gv_staff_key_path() {
	$env = getenv('GV_STAFF_KEY');                 // the test harness keeps the key out of the working tree, like GV_OVERLAY
	if (is_string($env) && $env !== '') { return $env; }
	return __DIR__ . '/staff.key.php';
}

// The key from the text of a key file, or '' when it is not one. Pure.
function gv_staff_key_parse($raw) {
	if (!is_string($raw) || strlen($raw) > 256) { return ''; }
	return preg_match('/^<\?php exit; \?>\s*([0-9a-f]{64})\s*$/', $raw, $m) ? $m[1] : '';
}

// The text of a key file for $key. Pure.
function gv_staff_key_text($key) { return "<?php exit; ?>\n" . $key . "\n"; }

// The current key, or '' (no key: the bypass is off). Read only for a request that carries _gvs.
function gv_staff_key_read() {
	$p = gv_staff_key_path();
	if (!is_file($p)) { return ''; }
	return gv_staff_key_parse(@file_get_contents($p, false, null, 0, 257));
}

// The signature of one cookie. Pure. 'gvs1|' keeps it apart from every other HMAC made with any key.
function gv_staff_sig($uid, $exp, $key) {
	return hash_hmac('sha256', 'gvs1|' . $uid . '|' . $exp, $key);
}

// Whether a _gvs value is valid at $now under $key. Pure. The expiry may not lie further ahead than the longest staff.ttl
// (plus 5 minutes of clock skew), so a cookie cannot outlive the setting's range.
function gv_staff_ok($value, $key, $now) {
	if (!is_string($value) || !is_string($key) || strlen($key) !== 64 || strlen($value) > 128) { return false; }
	$p = explode('|', $value);
	if (count($p) !== 3) { return false; }
	if (!preg_match('/^[1-9][0-9]{0,9}$/', $p[0]) || !preg_match('/^[1-9][0-9]{0,11}$/', $p[1]) || !preg_match('/^[0-9a-f]{64}$/', $p[2])) { return false; }
	$exp = (int)$p[1];
	if ($exp <= (int)$now || $exp > (int)$now + GV_STAFF_TTL_MAX + 300) { return false; }
	return hash_equals(gv_staff_sig($p[0], $p[1], $key), $p[2]);
}

// Whether this request carries a valid staff cookie. Free (no file read) without one.
function gv_staff_request(array $f) {
	$v = isset($f['staffck']) ? $f['staffck'] : '';
	if (!is_string($v) || $v === '') { return false; }
	return gv_staff_ok($v, gv_staff_key_read(), time());
}

// --------------------------------------------------------------------------
// Request flow
// --------------------------------------------------------------------------

function gv_run($t0) {
	// 1. Config and facts. The only place superglobals are read.
	$cfg = gv_cfg_load();
	$f   = gv_facts($_SERVER, $_GET, $_COOKIE, $cfg);
	$log = (string)$cfg['log_dir'];
	$skip_paths = (array)$cfg['log_skip_paths'];
	if (!empty($cfg['log_skip_panel'])) {
		$panel = gv_panel_prefix($log);
		if ($panel !== '') { $skip_paths[] = $panel; }
	}
	gv_log_policy(array(
		// GV_DRY_RUN: the updater's health check (updates/verify.php) runs one synthetic request and must leave no log row.
		'skip'     => defined('GV_DRY_RUN') || gv_path_has_prefix($f['path'], $skip_paths) || gv_ip_log_skipped($f['ip'], (array)$cfg['log_skip_ips']) || gv_log_params_skipped($f, $cfg),
		'min_free' => max(0, (int)$cfg['log_min_free_mb']),
		'timeout_ms' => max(0, (int)$cfg['log_write_timeout_ms']),
	));
	$f['redact'] = (array)$cfg['log_redact_params'];
	$st  = gv_state_new();
	// captcha.mode = strong (guard/strong.php): limited passes, no way round a CAPTCHA without an HTML page, the shape puzzle.
	$strong = ($cfg['captcha']['mode'] === 'strong');
	if ($strong) { require_once __DIR__ . '/strong.php'; }
	// Several CAPTCHA types at once (guard/captypes.php). $ct stays null while only the present setting is in use, and then nothing below
	// differs from it. $sdef: the default type has the rules of strong mode for requests that are not pages (9b).
	$ct = null;
	$sdef = $strong;
	if (gv_ct_wanted($cfg) && $cfg['secret'] !== 'CHANGE_ME') {
		require_once __DIR__ . '/strong.php';
		require_once __DIR__ . '/captypes.php';
		$ct = gv_ct_state($cfg);
		if (!$ct['multi']) { $ct = null; }
		else { $sdef = ($ct['default'] !== 'classic'); }
	}
	gv_redis_ctx(array('log_dir' => $log));       // where swallowed errors are reported
	// Staff bypass: a valid _gvs cookie (an operator signed in to the shop admin) is decided at step 3a, like an enforced
	// allow list, and like one it also beats an enforced block list (1b).
	$staff = gv_staff_request($f);

	// 1b. Enforced IP block list (lists/block.bin): decided BEFORE the challenge handshake, so a listed
	// address cannot drive handshake POSTs (nonce claim, counters, a Redis round trip) either. It still
	// honours the exemptions (a payment callback from a listed address is exempt, as for every
	// enforcement) and an enforced allow list (allow wins). No Redis, no DNS. The lookup result is
	// kept for step 3a. With the secret unconfigured a block list is not applied (monitor-first).
	$ipl = gv_iplist_check($f['ip']);
	if ($ipl['block'] !== null && !$ipl['block']['monitor'] && $cfg['secret'] !== 'CHANGE_ME'
		&& ($ipl['allow'] === null || $ipl['allow']['monitor']) && !$staff
		&& !gv_is_exempt($f, $cfg['exempt_paths'], $cfg['exempt_params'], $cfg['exempt_params_paths'])) {
		$st['rs'][] = gv_iplist_reason('block', $ipl['block']);
		gv_emit($f, $st, '403', 0, $t0, $log);
		gv_send_403();
		exit;
	}

	// 1c. The marks of a check page inside an app (gv_app_marks): how far the page got. Answered here with an empty 204, so the shop does not run,
	// no token is given and none of the counters below sees it. Only an address this guard signed; anything else is an ordinary request.
	if ($f['method'] === 'GET' && isset($f['params']['gv_m']) && gv_app_mark_take($cfg, $f, $log)) { exit; }

	// 2. Verify handshake intercept. Runs before exemptions so the challenge
	// page can always complete its own POST back to the same URL.
	//
	// The handshake is metered and single-use. Everything that needs no storage
	// (signature, binding to UA and IP, age, proof of work) is checked first; then
	// ONE Redis round trip claims the nonce id (SET NX = single use), reads the
	// IP's allow override and bumps the ip, ip_ua and mint counters. Redis down:
	// the handshake stays open (fail-open) and only the stateless checks apply.
	if ($f['method'] === 'POST' && $f['xgv'] !== '') {
		// The image CAPTCHA handshake (a six-part nonce, guard/captcha.php) is a different protocol: it always ends here. In strong
		// mode every CAPTCHA answer goes to gv_strong_handshake, which refuses a classic nonce (that page asks for a new image).
		// Several types: the nonce says which one was answered.
		if ($ct !== null && strncmp($f['xgv'], 'E.', 2) === 0) { gv_ct_handshake($cfg, $f, $st, $ct, $t0, $log); exit; }
		if ($ct !== null && ($f['xgv'][0] === 'S' || $f['xgv'][0] === 'F')) { gv_strong_handshake($cfg, $f, $st, $t0, $log, $ct); exit; }
		if ($ct !== null && substr_count($f['xgv'], '.') === 5) { gv_captcha_handshake($cfg, $f, $st, $t0, $log, $ct); exit; }
		if ($strong && (strncmp($f['xgv'], 'S.', 2) === 0 || substr_count($f['xgv'], '.') === 5)) { gv_strong_handshake($cfg, $f, $st, $t0, $log); exit; }
		if (substr_count($f['xgv'], '.') === 5) { gv_captcha_handshake($cfg, $f, $st, $t0, $log); exit; }
		$bind_ip = !empty($cfg['challenge']['bind_ip']);
		$valid   = gv_nonce_check($f['xgv'], $cfg['secret'], $cfg['nonce_ttl'], $f['ua'],
			$bind_ip ? $f['ip'] : '');
		$parsed  = $valid ? gv_nonce_parse($f['xgv']) : false;
		// Proof of work is one hash and needs no storage: check it BEFORE Redis so a
		// request that cannot become a token never touches the mint counter.
		$pow_ok  = $parsed ? gv_pow_ok($f['xgv'], $f['xgvp'], $parsed[1]) : false;
		$window  = $cfg['limits']['window'];
		// The headless signals the page sent (guard/captcha.php): a score and the letters that fired, logged on every
		// outcome of this handshake. Pure, no Redis; a missing header is neutral.
		$sigs = gv_headless_parse($f['xgs']);
		if ($sigs) {
			$hsr = gv_headless_score($sigs, gv_headless_weights($cfg), $f['ua'], 45);
			$st['hs'] = $hsr[0];
			$st['hf'] = $hsr[1];
		}

		// Escalation (captcha.escalate_score, enforced only while enforce.challenge is on). The decision for THIS handshake needs
		// nothing but the signals and the proof of work, so it is made before the pipeline: the server-side flag
		// cesc:<ip + UA> (10 minutes) is WRITTEN in the same pipeline as the other commands, and when this handshake is not
		// itself escalated the flag is READ there instead. No extra round trip either way. The cookie flag stays the second signal
		// (it works with Redis down).
		$esc_at  = (int)$cfg['captcha']['escalate_score'];
		$esc_on  = ($esc_at > 0 && !empty($cfg['enforce']['challenge']));
		// The escalation is the guard's own challenge: it follows the challenge share (challenge.pct). The visitor is the device
		// id of the token it already holds (real, or observe while observe tokens are on), else its address + User-Agent.
		$esc_out = false;
		if ($esc_on && (int)$cfg['challenge']['pct'] < 100) {
			$hs_tk = gv_tok_from_cookies($f['cookies'], $cfg['secret'], $cfg['token_ttl'], gv_observe_on($cfg));
			$hs_id = gv_share_ident(($hs_tk[0] === 'v' || $hs_tk[0] === 'o') ? $hs_tk[1] : '', $f['ip'], substr(md5((string)$f['ua']), 0, 12));
			if (!gv_share_in(gv_share_key($cfg['secret']), $hs_id, $cfg['challenge']['pct'])) {
				$esc_on = false;
				$esc_out = true;
			}
		}
		$esc_pre = ($esc_on && $parsed && $pow_ok && isset($st['hs']) && $st['hs'] >= $esc_at && gv_cap_drawable($cfg));
		$conn  = gv_redis_connect($cfg['redis'], $log);
		$extra = array(array('GET', gv_key('allow:' . $f['ip'])));
		if ($parsed) {
			// The claim outlives the nonce by a margin: a nonce stays valid for
			// nonce_ttl by ITS timestamp, so a claim of exactly nonce_ttl could
			// expire first on a node whose clock runs ahead and reopen the replay.
			$extra[] = array('SET', gv_key('nonce:' . $parsed[0]), '1', 'EX',
				(string)(max(1, (int)$cfg['nonce_ttl']) + 60), 'NX');
		}
		$esc_at_idx = -1;
		if ($esc_pre) { $esc_at_idx = count($extra); $extra[] = array('SET', gv_cesc_key($f), '1', 'EX', '600'); }
		elseif ($esc_on) { $esc_at_idx = count($extra); $extra[] = array('GET', gv_cesc_key($f)); }
		$items = array(
			array(gv_key('riu:' . md5($f['ipn'] . '|' . substr(md5((string)$f['ua']), 0, 12))), $window),
			array(gv_key('ri:' . $f['ipn']), $window),
		);
		$mint_at = -1;                                // only a request that could become a token counts
		if ($parsed && $pow_ok) {
			$mint_at = count($items);
			$items[] = array(gv_key('mint:' . gv_mint_net($f, $cfg)), $window);
		}
		$counts = gv_bump_many($conn, $items, $extra, $reads);
		$st['ciu'] = $counts[0];
		$st['ci']  = $counts[1];
		$allowed_ip = ($reads[0] === '1');
		$replay     = ($parsed && $reads[1] === null);      // false (error) is no verdict
		$esc_seen   = ($esc_on && !$esc_pre && $esc_at_idx >= 0 && $reads[$esc_at_idx] === '1');     // flagged earlier, cookie or not
		$mint_n     = ($mint_at >= 0) ? $counts[$mint_at] : 0;
		// limits.mint counts tokens ISSUED. The bump rode in the same round trip as
		// the nonce claim, so give it back when this turns out to be a replay or a
		// refusal (the counter must not grow for requests that got no token).
		$mint_refused = ($mint_n > (int)$cfg['limits']['mint']) && !$allowed_ip
			&& !empty($cfg['enforce']['ratelimit']);
		if ($mint_at >= 0 && ($replay || $mint_refused) && gv_redis_alive($conn)) {
			gv_redis_cmd($conn, array('DECR', gv_key('mint:' . gv_mint_net($f, $cfg))));
		}
		// With the ignored-check counter on, the connection stays open until it is known whether a token is issued (it is reset
		// there, one command on that path only); every other exit leaves it to PHP to close.
		$ign_on = gv_ignored_on($cfg);
		gv_finish($conn, $st, !$ign_on);

		if (!$valid) {
			if (empty($cfg['enforce']['challenge'])) {
				// Monitor-first holds here too: with the challenge off nothing is
				// refused. The request is logged as a shadow rejection and handed
				// to the application like any other POST.
				gv_emit($f, $st, 'nonce_bad', 1, $t0, $log);
				gv_arm_outcome($cfg, $f, $log);
				return;
			}
			gv_emit($f, $st, 'nonce_bad', 0, $t0, $log);
			if (!headers_sent()) { http_response_code(403); }
			exit;
		}

		// New rejections are shadow-first like every other enforcement: with
		// enforce.challenge off they are logged (sh=1) and the token is still
		// issued, so monitor mode can never lock anybody out of anything.
		$reject = '';
		if ($replay) {
			$reject = 'nonce_replay';
		} elseif (!$pow_ok) {
			$reject = 'pow_bad';
		}
		$act = 'token_issued';
		$sh  = 0;
		if ($reject !== '') {
			if (!empty($cfg['enforce']['challenge'])) {
				gv_emit($f, $st, $reject, 0, $t0, $log);
				if (!headers_sent()) { http_response_code(403); }
				exit;
			}
			$act = $reject;                       // shadow: logged, token still issued
			$sh  = 1;
		} else {
			// Mint metering. An allow-listed IP is never refused a token.
			$over = ($mint_n > (int)$cfg['limits']['mint'])
				|| ($st['ci'] > (int)$cfg['limits']['ip'])
				|| ($st['ciu'] > (int)$cfg['limits']['ip_ua']);
			if ($over && !$allowed_ip) {
				if (!empty($cfg['enforce']['ratelimit'])) {
					gv_emit($f, $st, 'mint_limited', 0, $t0, $log);
					gv_send_429();
					exit;
				}
				$act = 'mint_limited';            // shadow: logged, token still issued
				$sh  = 1;
			}
		}
		// Escalation: a proof of work whose headless score reaches captcha.escalate_score does not get a token but a CAPTCHA, and
		// neither does ANY later proof of work from the same ip + UA while the server-side flag lives (a bot that drops the cookie
		// and retries gets the same answer). The answer is 202: the page reloads into the CAPTCHA. Off while the score is 0, and
		// only when the image can be drawn. In monitor mode (enforce.challenge off) it is only logged (SH_CAPT_ESC) and the token
		// is issued as usual.
		if ($reject === '' && ($esc_pre || ($esc_seen && gv_cap_drawable($cfg)))) {
			gv_capflag_cookie($cfg, gv_capflag_make($cfg['secret']), time() + 600, $f['https']);
			$st['rs'][] = 'CAPT_ESC';
			$st['cap'] = 'esc';
			gv_emit($f, $st, 'challenge', 0, $t0, $log);
			if (!headers_sent()) { http_response_code(202); }
			exit;
		}
		if ($reject === '' && $esc_at > 0 && !$esc_on && isset($st['hs']) && $st['hs'] >= $esc_at && gv_cap_drawable($cfg)) {
			$st['rs'][] = 'SH_CAPT_ESC';
			if ($esc_out) { $st['rs'][] = 'SH_CANARY'; }
		}
		// The device id is derived from the nonce, not drawn at random: if the
		// single-use claim is ever unavailable (Redis down, flushed), replaying
		// one nonce yields the SAME device again instead of a stock of fresh
		// identities, each with its own budgets.
		// A visitor that held an observe token keeps its device id (its history, budgets and verdicts stay one identity), but only
		// when the claim of THIS nonce was confirmed by Redis ('OK'): then one nonce still yields exactly one token. Without the
		// confirmation (Redis down) observe tokens, which cost nothing to get, would turn one solved nonce into many device ids.
		$keep = ($parsed && $reads[1] === 'OK' && gv_observe_on($cfg))
			? gv_tok_observe_dev($f['cookies'], $cfg['secret'], $cfg['token_ttl']) : '';
		// A token is issued: the ignored-check counter of this ip + UA starts again (challenge.ignored_max).
		if ($ign_on) {
			if (gv_redis_alive($conn)) { gv_redis_cmd($conn, array('DEL', gv_ignored_key($f))); }
			gv_redis_close($conn);
		}
		$token = gv_tok_make($cfg['secret'], $parsed ? $parsed[0] : '', 'p', $keep);
		$dev   = gv_tok_check($token, $cfg['secret'], $cfg['token_ttl']);
		gv_set_token_cookie($cfg, $token, $f['https']);
		if ($f['testck'] !== '') { gv_test_cookie($cfg, '', time() - 3600, $f['https']); }
		$st['tok'] = 'v';
		$st['dev'] = ($dev === false) ? '' : $dev;
		// One log line per request. A shadowed rejection still issues the token,
		// so its act is the would-be action with sh=1 (consumers count it as issued).
		gv_emit($f, $st, $act, $sh, $t0, $log);
		if (!headers_sent()) { http_response_code(204); }
		exit;
	}

	// 2b. Operator test switch (challenge.test_key). Needs the key AND a real
	// secret. The key sets a signed 10 minute cookie and redirects to the same URL
	// without it; while the cookie is valid this browser gets the real challenge
	// page on every GET, whatever its token or the enforce mode. Nobody else is
	// affected and nothing is exempted or relaxed. Solving the page clears it.
	$tkey = (string)$cfg['challenge']['test_key'];
	if ($tkey !== '' && $cfg['secret'] !== 'CHANGE_ME' && $f['method'] === 'GET') {
		if (isset($f['params']['gv_test']) && is_string($f['params']['gv_test'])
			&& hash_equals($tkey, $f['params']['gv_test'])) {
			gv_test_cookie($cfg, gv_test_make($cfg['secret']), time() + 600, $f['https']);
			$keep = array();
			foreach (explode('&', $f['query']) as $kv) {
				if ($kv !== '' && strncmp($kv, 'gv_test=', 8) !== 0) { $keep[] = $kv; }
			}
			if (!headers_sent()) {
				header('Cache-Control: no-store');
				header('Location: /' . ltrim($f['path'], '/') . ($keep ? '?' . implode('&', $keep) : ''), true, 302);
			}
			exit;
		}
		if ($f['testck'] !== '' && gv_test_ok($f['testck'], $cfg['secret'])) {
			$st['rs'][] = 'TEST';
			$st['hst'] = gv_app_page($cfg, $f);
			gv_emit($f, $st, 'challenge', 0, $t0, $log);
			$bits  = max(0, min(24, (int)$cfg['challenge']['pow_bits']));
			$nonce = gv_nonce_make($cfg['secret'], $f['ua'], !empty($cfg['challenge']['bind_ip']) ? $f['ip'] : '', $bits);
			gv_challenge_render($nonce, $cfg['strings'], $bits);
			exit;
		}
	}

	// 3. Exemptions. CLI was already excluded by prepend.php.
	if (gv_is_exempt($f, $cfg['exempt_paths'], $cfg['exempt_params'], $cfg['exempt_params_paths'])) {
		// log_sample.exempt < 1: only that share of exempt requests is logged (the outcome line follows the decision line).
		if (gv_exempt_sampled_out((float)$cfg['log_sample']['exempt'])) { gv_log_policy(array('skip' => true)); }
		// Log only (2026.12.09): the device id of the token / observe cookie (a pure HMAC check, no Redis, nothing decided on it) and
		// STAFF for a shop operator, so the analyzer can tie a payment callback to the customer's browser and leave staff orders out.
		$st = gv_exempt_log_state($st, $f, $cfg, $staff);
		gv_emit($f, $st, 'exempt', 0, $t0, $log);
		gv_arm_outcome($cfg, $f, $log);
		return;
	}

	// Whether this request must carry a token. Recorded on every row from here
	// on, so replay can re-decide from the log alone.
	$gate = gv_is_gate($f, !empty($cfg['challenge']['trust_headers']));
	// The reading allowance, only while it is on: which product or listing page the ADDRESS asks for (guard/allowance.php). The shop answers any
	// method with the page, so there every other method but HEAD is judged like a GET ($as_get): it needs a token and it counts. Its refusals are
	// short, never a page that would lose the body. Every other address, and the setting off or in preview, is as before.
	$al_what = array('', 0);
	if ($cfg['allowance']['mode'] === 'on' && $f['method'] !== 'HEAD') {
		require_once __DIR__ . '/allowance.php';
		$al_what = gv_al_page($f['path'], $f['params'], $cfg);
	}
	$as_get = ($al_what[0] !== '' && $f['method'] !== 'GET');
	if ($as_get) { $gate = true; }
	// Whether the address is the full one of a product or listing page, the allowance on or not: asked by the refusals of step 9b in classic mode,
	// and only for a request that is no page view while a CAPTCHA may apply to it. No Redis.
	$al_addr = null;
	$full = function () use (&$al_addr, $f, $cfg) {
		if ($al_addr === null) { require_once __DIR__ . '/allowance.php'; $al_addr = gv_al_page($f['path'], $f['params'], $cfg)[0] !== ''; }
		return $al_addr;
	};
	$st['gate'] = $gate ? 1 : 0;

	// 3a. IP lists, the rest (the lookup ran at step 1b, where an enforced block list already answered).
	//   allow list, enforce: same effect as an operator allow override, decided here: no rules, scoring,
	//     counters or challenge, and not even a Redis connection. It beats a block list and every rule.
	//   monitor list (allow or block): only SH_IPL_*:<id> in rs, the request goes on as usual.
	// An allow list only ever relaxes, so it applies with the secret unconfigured; a block list does not.
	// Staff bypass (2026.12.05): a valid _gvs cookie is the same as an enforced allow list, logged with the reason STAFF.
	if ($staff) {
		$st['rs'][] = 'STAFF';
		$st['ovr'] = 'allow';
		gv_emit($f, $st, 'allow_override', 0, $t0, $log);
		gv_arm_outcome($cfg, $f, $log);
		return;                                       // zero bytes of output
	}
	if ($ipl['allow'] !== null) {
		$st['rs'][] = gv_iplist_reason('allow', $ipl['allow']);
		if (!$ipl['allow']['monitor']) {
			$st['ovr'] = 'allow';
			gv_emit($f, $st, 'allow_override', 0, $t0, $log);
			gv_arm_outcome($cfg, $f, $log);
			return;                                   // zero bytes of output
		}
	}
	if ($ipl['block'] !== null && $ipl['block']['monitor'] && $cfg['secret'] !== 'CHANGE_ME') {
		$st['rs'][] = gv_iplist_reason('block', $ipl['block']);
	}

	// 3b. Access rules (guard/rules.json). A pure match on the request facts: no
	// Redis, no DNS. It runs after the kill switch and the exemptions (both
	// bypass rules) and before anything that can give a free pass. Where the
	// result is applied is spelled out at each step below. With the secret
	// unconfigured no rule is loaded, like every other enforcement.
	$rule = null;
	if ($cfg['secret'] !== 'CHANGE_ME') {
		try {
			$rules = gv_rules_load();
			if ($rules) { $rule = gv_rules_match($f, $rules, time()); }
		} catch (\Throwable $e) {
			$rule = null;
			gv_errlog('rules_exception', get_class($e) . ': ' . $e->getMessage());
		}
	}
	// GeoIP logging (geo.log): the lookup runs for every request. Otherwise it
	// ran only if a rule got far enough to need it. Either way the row carries
	// cc / asn exactly when a lookup ran; the file is never opened for nothing.
	if (!empty($cfg['geo']['log'])) {
		gv_geo_country($f['ip'], true);
		if (is_file(gv_geo_file(GV_GEO_ASN))) { gv_geo_asn($f['ip'], true); }
	}
	$gran = gv_geo_ran();
	if ($gran['cc']) { $f['cc'] = gv_geo_country($f['ip']); }
	if ($gran['asn']) { $f['asn'] = gv_geo_asn($f['ip']); }
	// An enforced block/challenge rule takes the place of the bot and preview
	// passes below (unless the client is a verified crawler and the rule says so).
	$rule_acts = ($rule !== null && gv_rule_overrides_pass($rule));

	// 4. Token. A pure HMAC check, so it can run before Redis is opened: the
	// device id is needed to build the batched reads below. The result stays in
	// locals and reaches $st at the point it always did (step 7), so the logged
	// row of a bot pass or a honeypot hit is unchanged.
	// tok 'o' (an observe token, only while challenge.observe_tokens is on) gives a device id and nothing else: every check
	// below that asks for a token compares with 'v', so an observe token never passes a challenge, a rule or an override.
	list($tok, $dev, $tl) = gv_tok_from_cookies($f['cookies'], $cfg['secret'], $cfg['token_ttl'], gv_observe_on($cfg));
	// Strong mode: only a pass that is valid for THIS request is CAPTCHA level. A CAPTCHA token from before strong mode, or a pass
	// from another browser or network or past its time, is worth a browser check. The page budget is checked after the reads.
	$pass = null;
	$stamps = array();                            // the solved types this request holds (several types only)
	$ticket = null;                               // the ticket of a "this service does not load" claim (guard/captypes.php)
	if ($strong || $ct !== null) {
		if ($strong) { $tl = ''; }
		$pass = gv_pass_read($f, $cfg);
		if ($pass !== null) { $tok = 'v'; $dev = $pass['dev']; }
		if ($ct !== null && $tok === 'v') { $stamps = gv_ct_pass_read($f, $cfg, $dev); }
	}
	if ($tl === 'c') { $st['tl'] = 'c'; }

	// 5. Redis. A failed connect means degraded mode, never a bypass. At most
	// two round trips follow: ONE pipeline of every GET this request can need,
	// then (only on the paths that count) ONE pipeline of counters. A transport
	// failure closes the connection (fail-fast), so a stalled Redis costs one
	// timeout, and the breaker makes the next requests skip it altogether.
	$conn = gv_redis_connect($cfg['redis'], $log);
	$bot   = gv_match_bot($f['ua'], $cfg['known_bots']);
	$is_hp = ($f['path'] === (string)$cfg['honeypot_path']);

	$reads = array();
	$cap_cand = false;
	$al = null;                                   // the reading allowance, only while it is on (guard/allowance.php)
	$ign_cand = false;
	$scs_cand = false;
	$other = false;                               // no page view, but a CAPTCHA that applies refuses it (9b)
	if ($bot !== '') {
		$reads['botbad'] = array('GET', gv_key('botbad:' . $f['ip']));
		$reads['botok']  = array('GET', gv_key('botok:' . $f['ip']));
	}
	if (!$is_hp) {
		if ($dev !== '') {
			$reads['rep']       = array('GET', gv_key('rep:' . $dev));
			$reads['ml']        = array('GET', gv_key('ml:' . $dev));
			$reads['clf']       = array('GET', gv_key('clf:' . $dev));
			$reads['allow_dev'] = array('GET', gv_key('allow:' . $dev));
			$reads['deny_dev']  = array('GET', gv_key('deny:' . $dev));
			$reads['chal_dev']  = array('GET', gv_key('chal:' . $dev));
		}
		if ($f['ip'] !== '') { $reads['allow_ip'] = array('GET', gv_key('allow:' . $f['ip'])); }
		$reads['deny_ip'] = array('GET', gv_key('deny:' . $f['ip']));
		if ($pass !== null) {                         // the page budget of the pass: the same pipeline, no extra round trip
			$reads['pp'] = array('GET', gv_key('pp:' . $pass['id']));
			$reads['po'] = array('GET', gv_key('po:' . $pass['id']));
		}
		foreach ($stamps as $i => $s) {
			$reads['sp' . $i] = array('GET', gv_key('pp:' . $s['id']));
			$reads['so' . $i] = array('GET', gv_key('po:' . $s['id']));
		}
		if ($f['ip'] !== '') { $reads['chal_ip'] = array('GET', gv_key('chal:' . $f['ip'])); }       // temporary challenge: the same pipeline
		// Honeypot history: by device when the client has one (7 days), else by address: IPv6 its /64 (7 days), IPv4 the address (short TTL).
		if ($dev !== '') { $reads['hp_dev'] = array('GET', gv_key('hpd:' . $dev)); }
		$reads['hp']      = array('GET', gv_key('hpn:' . $f['ipn']));
		// A CAPTCHA may be needed (a captcha rule matched, an escalation flag is set, or CAPTCHA instead of a device 429 is on):
		// the per-IP CAPTCHA budget is READ in this same pipeline, never in a round trip of its own. Every other request
		// pays one array test and nothing more.
		// Escalation enforced: a navigation request without a CAPTCHA-level token also reads the server-side escalation flag of
		// this ip + UA (a client that dropped the flag cookie is still sent to the CAPTCHA). Only while escalation is configured.
		// Strong mode asks the same of a gated GET that is not a page (step 9b), so it reads the flag and the counter too; classic mode does
		// for the full address of a product or listing page.
		if ($ct !== null && $gate && ($f['method'] === 'GET' || $f['method'] === 'HEAD')) {
			// Which outside services are paused. A browser with a ticket for the built-in puzzle: whether it is used up, and the short passes so far.
			$ext = array_filter(array_keys($ct['on']), 'gv_ct_is_ext');
			foreach ($ext as $x) { $reads['cxd_' . $x] = array('GET', gv_key('cxd:' . gv_ct_codes()[$x])); }
			if ($ext && ($ticket = gv_ct_ticket_read($f, $cfg)) !== null) {
				$reads['cxk'] = array('GET', gv_ct_ticket_key($ticket[2]));
				foreach (gv_ct_short_keys($f, $cfg, $dev) as $i => $k) { $reads['cxp' . $i] = array('GET', $k); }
			}
		}
		$other = ($gate && ($f['method'] === 'GET' || $f['method'] === 'HEAD' || $as_get) && !gv_is_nav($f)
			&& ($sdef || (((int)$cfg['captcha']['escalate_score'] > 0 || gv_ignored_on($cfg)) && $full())));
		$esc_read = ((int)$cfg['captcha']['escalate_score'] > 0 && !empty($cfg['enforce']['challenge']) && $gate && $tl !== 'c' && (gv_is_nav($f) || $other));
		$cap_cand = ($f['capck'] !== '' || ($rule !== null && $rule['action'] === 'captcha') || !empty($cfg['captcha']['device_budget']) || $esc_read);
		if ($cap_cand) { $reads['capb'] = array('GET', gv_key('cpi:' . gv_mint_net($f, $cfg))); }
		if ($esc_read) { $reads['cesc'] = array('GET', gv_cesc_key($f)); }
		// The ignored-check counter (challenge.ignored_max > 0): a token-less page navigation the check applies to reads how many
		// came before it (here) and adds itself (in the counters below). Over the maximum, the page is a CAPTCHA, so the CAPTCHA
		// budget is read too. Off: nothing is read or counted.
		$ign_cand = (gv_ignored_on($cfg) && $gate && $tok !== 'v' && gv_gate_enforced($f, !empty($cfg['challenge']['gate_post'])) && gv_is_nav($f));
		if ($ign_cand) {
			$reads['chi'] = array('GET', gv_ignored_key($f));
			if (!$cap_cand) { $cap_cand = true; $reads['capb'] = array('GET', gv_key('cpi:' . gv_mint_net($f, $cfg))); }
		}
		if ($other && $tok !== 'v' && gv_ignored_on($cfg)) { $reads['chi'] = array('GET', gv_ignored_key($f)); }
		// The score CAPTCHA (captcha.score > 0): a gated page navigation without a CAPTCHA-level token may need the CAPTCHA once its
		// effective score is known (after these reads). In enforce mode the per-IP CAPTCHA budget is read here, in the same pipeline;
		// in log mode nothing is read. Off: nothing at all.
		$scs_cand = (gv_score_captcha_on($cfg) && $gate && $tl !== 'c' && gv_is_nav($f));
		if ($scs_cand && !$cap_cand && $cfg['captcha']['score_mode'] === 'enforce') {
			$cap_cand = true;
			$reads['capb'] = array('GET', gv_key('cpi:' . gv_mint_net($f, $cfg)));
		}
		// The reading allowance (guard/allowance.php): its reads join this pipeline. Not "on": one string comparison and nothing else.
		// The address says what is counted, not the headers (challenge.trust_headers included).
		if ($cfg['allowance']['mode'] === 'on' && ($gate || $f['method'] === 'GET')) {
			require_once __DIR__ . '/allowance.php';
			$al_nav = gv_is_nav($f);
			if ($al_what[0] !== '' && !isset($f['asn']) && is_file(gv_geo_file(GV_GEO_ASN))) { $f['asn'] = gv_geo_asn($f['ip'], true); }
			$al = gv_al_begin($cfg, $f, $dev, $al_what, !empty($cfg['captcha']['device_budget']), (int)($f['asn'] ?? 0), time());
			if ($al !== null) {
				$reads += $al['cmds'];
				if ($al['kind'] !== '' && !$cap_cand) { $cap_cand = true; $reads['capb'] = array('GET', gv_key('cpi:' . gv_mint_net($f, $cfg))); }
			}
		}
	}
	$val = array();                               // label => reply; empty = no signal
	if ($reads && gv_redis_alive($conn)) {
		$r = gv_redis_pipeline($conn, array_values($reads));
		if ($r !== false) { $val = array_combine(array_keys($reads), $r); }
	}
	$rv = function ($label) use ($val) { return isset($val[$label]) ? $val[$label] : false; };
	// A pass whose page budget is used up counts as a browser check from here on. Redis down: the signature still holds the time,
	// the browser and the network; the pages are not counted.
	if ($pass !== null) {
		if (gv_pass_spent($rv('pp'), $rv('po'), $cfg)) { $pass = null; }
		else { $tl = 'c'; $st['tl'] = 'c'; }
	}
	if ($stamps) {
		foreach ($stamps as $i => $s) { if (gv_ct_stamp_spent($s, $rv('sp' . $i), $rv('so' . $i), $cfg)) { unset($stamps[$i]); } }
		if ($stamps) { $tl = 'c'; $st['tl'] = 'c'; $st['tt'] = gv_ct_log_codes($stamps); }
	}

	// Known bots. Still no live reverse DNS: DNS latency does not belong in
	// the request path. The Phase 2 analyzer verifies out of band and leaves a
	// verdict here, so this step costs nothing beyond the batched GETs above.
	//
	// This pass runs BEFORE the honeypot check by design: a UA claiming
	// a known bot takes the pass and is never honeypot-labelled until run_verify
	// writes a 'bad' verdict out of band. So the honeypot is not a defense
	// against fake-bot UAs - reordering it ahead of this would instead risk
	// honeypot-labelling real crawlers, which is the worse failure. See #17.
	//
	// Two limits on the pass. An operator deny on the address beats it. And a
	// claim nobody has verified yet (no 'ok' verdict for this address) draws on
	// ONE site-wide budget per bot name, limits.bot_unverified: without it a
	// client that changes address for every request could say "Googlebot" and
	// read the whole catalogue before any verdict existed. A verified crawler is
	// outside that budget. Redis down: the pass stays open (a crawler shown 503s
	// for the length of an outage costs more than it saves).
	$bot_over = false;
	$bot_fake = false;
	if ($bot !== '' && $rv('deny_ip') === '1') {
		$st['bot'] = $bot;
		$bot = '';                                    // denied: judged like anyone else
	}
	// A bot verified by its network (bot_asns: Meta's crawlers) is judged here, in band: the ASN lookup is a local file read, and its
	// answer replaces the reverse-DNS verdict. No ASN database, or an address it does not know: FAIL CLOSED - no bot pass and no
	// verdict (BOT_ASN_UNKNOWN); the request is handled like any other client (a link-preview fetcher still gets its preview budget).
	// A bot verified by its operator's published IP range list (bot_ranges: OpenAI, Perplexity, Anthropic) is judged the same way, from
	// its list (downloaded or pasted; a local file read, any age). No list, or unreadable: FAIL CLOSED (BOT_RANGES_MISSING). It wins over bot_asns.
	$range_url = ($bot !== '') ? gv_bot_range_url($cfg, $bot) : '';
	$bot_asns = ($bot !== '' && $range_url === '') ? gv_bot_asns($cfg, $bot) : array();
	$asn_verdict = '';
	if ($range_url !== '') {
		$asn_verdict = gv_bot_range_verdict($f['ip'], $range_url);
		if ($asn_verdict === '') {
			$st['bot'] = $bot;
			$st['rs'][] = 'BOT_RANGES_MISSING';
			$bot = '';
		}
	}
	if ($bot_asns) {
		$asn_verdict = gv_bot_asn_verdict($f['ip'], $bot_asns, is_file(gv_geo_file(GV_GEO_ASN)));
		if (gv_geo_ran()['asn']) { $f['asn'] = gv_geo_asn($f['ip'], true); }
		if ($asn_verdict === '') {
			$st['bot'] = $bot;
			$st['rs'][] = 'BOT_ASN_UNKNOWN';
			$bot = '';
		}
	}
	// A refuted network check of a name that is ALSO a link-preview fetcher (preview_bots: facebookexternalhit) is no fake claim
	// (2026.12.15). The Instagram and Facebook apps prefetch a shared link ON THE PHONE with that User-Agent, from the visitor's mobile
	// or home network: on production 1,000+ Iranian addresses a day were BOT_FAKE (+35) and got the browser check. Such a request is
	// handled exactly as a link preview (5b below), as before 2026.12.07: the preview budget of its name, then like any other client.
	// No verdict, no BOT_FAKE, no reason, and the row's bot field is the preview name only when the preview pass is given. Only for the
	// in-band network checks (bot_asns, bot_ranges); a name not in preview_bots (meta-webindexer) is still refuted below.
	if ($bot !== '' && $asn_verdict === 'bad' && gv_bot_is_preview($cfg, $bot)) {
		$bot = '';
	}
	if ($bot !== '') {
		$st['bot'] = $bot;
		$verdict = ($bot_asns || $range_url !== '') ? $asn_verdict : gv_bot_verdict_from($rv('botbad'), $rv('botok'));
		// A VERIFIED crawler skips a rule that asks for it (the default). A claim
		// that is unverified, or refuted ('bad'), never does. With Redis down no
		// verdict can be read, and a known bot keeps its pass during an outage, so
		// the rule is skipped too and the row says so (RULE_SKIP_DEGRADED).
		if ($rule !== null) {
			$skip = gv_rule_bot_skip($rule, $verdict, gv_redis_alive($conn));
			if ($skip !== '') {
				if ($skip === 'degraded') { $st['rs'][] = 'RULE_SKIP_DEGRADED'; }
				$rule = null;
				$rule_acts = false;
			}
		}
		if ($verdict === 'bad') {
			// An impersonator must be judged, not trusted. Revoke the pass and
			// fall through into normal scoring like any other client.
			$st['botv'] = 'bad';
			$bot_fake   = true;
		} else {
			if ($verdict === 'ok') { $st['botv'] = 'ok'; }
			// The pass bumps only its own counters (rb, rbu), never rd/riu/ri.
			$unverified_over = false;
			if (gv_redis_alive($conn)) {
				$items = array(array(gv_key('rb:' . $f['ipn']), $cfg['limits']['window']));
				if ($verdict !== 'ok') { $items[] = array(gv_key('rbu:' . $bot), $cfg['limits']['window']); }
				$n = gv_bump_many($conn, $items);
				if ($n[0] > (int)$cfg['limits']['bot']) { $bot_over = true; }
				if (isset($n[1]) && $n[1] > (int)$cfg['limits']['bot_unverified']) { $unverified_over = true; }
			}
			if ($unverified_over && !$bot_over) {
				// Over the shared budget and unverified: no pass, and no 429
				// either - it is handled like any other client from here on.
				$st['rs'][] = 'BOT_UNVERIFIED';
				$bot = '';
			} elseif (!$bot_over && !$rule_acts) {
				if ($rule !== null) { $st['rs'][] = gv_rule_reason($rule); }
				gv_finish($conn, $st);
				gv_emit($f, $st, 'allow_bot', 0, $t0, $log);
				gv_arm_outcome($cfg, $f, $log);
				return;
			}
		}
	}

	// 5b. Link-preview fetchers (Telegram, WhatsApp, ...). They cannot solve a
	// challenge and publish nothing to verify them by, so the pass is not a
	// trust decision: it is a small SITE-WIDE budget per fetcher name. Real
	// previews are a trickle. A scraper that borrows the User-Agent shares that
	// one budget across all of its addresses, uses it up and is then handled
	// like any other client - changing IP does not buy a new budget.
	// No Redis, no pass: without a counter the budget cannot be enforced. An
	// operator deny on the address still wins.
	if ($bot === '' && !$is_hp && !$rule_acts && $rv('deny_ip') !== '1' && gv_redis_alive($conn)) {
		$pv = gv_match_bot($f['ua'], $cfg['preview_bots']);
		if ($pv !== '') {
			$n = gv_bump($conn, gv_key('rp:' . $pv), $cfg['limits']['window']);
			if ($n >= 1 && $n <= (int)$cfg['limits']['preview']) {
				$st['bot'] = $pv;
				if ($rule !== null) { $st['rs'][] = gv_rule_reason($rule); }
				gv_finish($conn, $st);
				gv_emit($f, $st, 'allow_preview', 0, $t0, $log);
				gv_arm_outcome($cfg, $f, $log);
				return;
			}
		}
	}

	// 6. Honeypot. Fires regardless of the enforce toggles: it is labelling data.
	if ($is_hp) {
		if (gv_redis_alive($conn)) {
			if ($dev !== '') {
				gv_r_setex($conn, gv_key('hpd:' . $dev), 604800, '1');            // a device is one browser, not everybody behind its address
			} else {
				gv_r_setex($conn, gv_key('hpn:' . $f['ipn']), strpos($f['ip'], ':') !== false ? 604800 : (int)$cfg['honeypot_ip_ttl'], '1');
			}
		}
		$st['hp'] = 1;
		gv_finish($conn, $st);
		gv_emit($f, $st, '404_hp', 0, $t0, $log);
		gv_send_404();
		exit;
	}

	// 7. Token (verified in step 4).
	$st['tok'] = $tok;
	$st['dev'] = $dev;

	// 7b. Offline verdicts for real users. All three are per device, because
	// they describe a browsing identity rather than an address. is_numeric()
	// rejects both a miss (null) and a failed read (false), so a stalled Redis
	// leaves the neutral sentinels in place.
	if ($st['dev'] !== '') {
		$rep = $rv('rep');
		$st['rep'] = is_numeric($rep) ? (int)$rep : 0;
		$ml = $rv('ml');
		$st['ml'] = is_numeric($ml) ? (int)$ml : -1;
		$clf = $rv('clf');
		$st['clf'] = is_numeric($clf) ? (int)$clf : -1;
	}

	// 7c. Operator overrides. An allow short-circuits everything below it: no
	// scoring, no counters, no challenge. It is deliberately not gated by any
	// enforce toggle, because a permissive override can only ever make the
	// guard less strict and must work the instant it is set.
	$st['ovr'] = gv_override_from(
		($st['dev'] !== '') ? $rv('allow_dev') : null, $rv('allow_ip'),
		($st['dev'] !== '') ? $rv('deny_dev') : null, $rv('deny_ip'),
		($st['dev'] !== '') ? $rv('chal_dev') : null, $rv('chal_ip'));
	if ($st['ovr'] === 'deny') { $st['rs'][] = 'OVR_DENY'; }                  // acts at once, monitor mode or not
	if ($st['ovr'] === 'allow') {
		gv_finish($conn, $st);
		gv_emit($f, $st, 'allow_override', 0, $t0, $log);
		gv_arm_outcome($cfg, $f, $log);
		return;                                   // zero bytes of output
	}

	// 8. Static score. gv_score stays pure and Phase 1 shaped; the Phase 2
	// contributions are folded in below.
	$hp_hist   = ($rv('hp') === '1' || $rv('hp_dev') === '1');
	$scored    = gv_score($f, $hp_hist);
	$st['sc']  = $scored[0];
	$st['rs']  = array_merge($scored[1], $st['rs']);
	// The rule reason rides on every row of a request that matched a rule.
	if ($rule !== null) { $st['rs'][] = gv_rule_reason($rule); }
	if ($bot_fake) {
		// Part of the static score on purpose: it counts whatever the signal
		// toggles say, because a revoked bot claim is not a shadow signal.
		$st['sc'] += 35;
		$st['rs'][] = 'BOT_FAKE';
	}

	// What an enforced rule (or an escalation flag) asks of this request. Computed BEFORE the counters because a
	// CAPTCHA page has to be counted against the per-IP CAPTCHA budget in the same pipeline. Rule actions are operator
	// actions: they do not depend on enforce.block / enforce.challenge (the rule's own mode does), and the holdout never
	// suppresses them. The counters below run as for any request, so a blocked client keeps counting up exactly like
	// one under an operator deny.
	$page   = $as_get || gv_gate_enforced($f, !empty($cfg['challenge']['gate_post']));
	// The challenge share (challenge.pct < 100): is this visitor inside it? Asked at most once, and only when a share is set
	// (one HMAC, no Redis). The visitor is the device id it holds (a real or an observe token), else its address + User-Agent.
	$share_pct = (int)$cfg['challenge']['pct'];
	$share_memo = null;
	$share_in = function () use (&$share_memo, $share_pct, $cfg, $f, &$st) {
		if ($share_pct >= 100) { return true; }
		if ($share_memo === null) {
			$share_memo = gv_share_in(gv_share_key($cfg['secret']), gv_share_ident($st['dev'], $f['ip'], substr(md5((string)$f['ua']), 0, 12)), $share_pct);
		}
		return $share_memo;
	};
	$canary_out = false;                          // the share kept the guard's own challenge from this request
	$is_nav = ($cap_cand || $scs_cand) ? gv_is_nav($f) : false;
	$cap_ok = true;                               // only asked when a CAPTCHA could be needed
	// Several types: what the rule and the override ask for, whether this request holds exactly that ($rl, $ol), and what would be shown.
	// With one type all of them are the values above.
	$rneed = ''; $oneed = ''; $relse = 'puzzle'; $oelse = 'puzzle';
	$rl = $tl; $ol = $tl;
	$ct_plan = null;
	if ($ct !== null) {
		$ct_alive = gv_redis_alive($conn);          // now: the connection is closed before the page is served
		$ct_plan = function ($type, $else) use ($cfg, $ct, $ct_alive, $rv, $stamps, $ticket) {
			$type = $type === '' ? $ct['default'] : $type;
			return gv_ct_plan($type, gv_ct_instead($cfg, $else, $stamps), $ct_alive, is_string($rv('cxd_' . $type)), gv_ct_ticket_flag($ticket, $type, $rv('cxk'), array($rv('cxp0'), $rv('cxp1')), $cfg));
		};
		if ($st['ovr'] === 'captcha') { list($oneed, $oelse) = gv_ct_override($st['dev'] !== '' ? $rv('chal_dev') : null, $rv('chal_ip')); $oneed = gv_ct_named($ct, $oneed); if ($oneed !== '') { $st['cta'] = gv_ct_codes()[$oneed]; } }
		if ($rule !== null && $rule['action'] === 'captcha') {
			$rneed = gv_ct_named($ct, $rule['captcha_type'] ?? '');
			$relse = $rneed !== '' ? (string)($rule['captcha_else'] ?? 'puzzle') : 'puzzle';
			if ($oneed !== '') { $rneed = $oneed; $relse = $oelse; }                // the override is the more specific one
		}
		if ($rneed !== '') { $rl = gv_ct_satisfied($stamps, $rneed, $relse) ? 'c' : ''; }
		if ($oneed !== '') { $ol = gv_ct_satisfied($stamps, $oneed, $oelse) ? 'c' : ''; }
	}
	$drawable = function ($type, $else) use ($cfg, $ct_plan) { return $ct_plan === null ? gv_cap_drawable($cfg) : gv_ct_drawable($cfg, $ct_plan($type, $else)[0]); };
	if ($cap_cand || $scs_cand) { $cap_ok = $drawable('', 'puzzle'); }
	$ra = ($rule !== null) ? gv_rule_act($rule, $st['tok'], $gate, $page, $rl, $is_nav, $rneed === '' ? $cap_ok : $drawable($rneed, $relse)) : array('', '');
	$cap_ask = array($rneed, $relse);            // the type of the CAPTCHA to serve, when $ra asks for one
	// An escalation flag (a proof of work that looked headless): the next HTML page is a CAPTCHA, never for an
	// exempt path or an allowed client (they returned long before this point).
	if ($ra[1] === '' && $gate && $page && $is_nav && $tl !== 'c' && $cap_ok
		&& ($rv('cesc') === '1' || ($f['capck'] !== '' && gv_capflag_ok($f['capck'], $cfg['secret'])))) {
		if ($share_in()) {
			$ra = array('captcha', 'captcha');
			$cap_ask = array('', 'puzzle');
			$st['rs'][] = 'CAPT_ESC';
		} else {
			// Outside the challenge share: the escalation is the guard's own challenge, so it is only logged.
			$st['rs'][] = 'SH_CAPT_ESC';
			$canary_out = true;
		}
	}
	// The ignored check (challenge.ignored_max): this ip + UA was sent more than ignored_max token-less page views within
	// ignored_window and solved none of them (a token resets the count). The page is a CAPTCHA (CHAL_IGNORED), only inside the
	// challenge share while enforce.challenge is on and the image can be drawn; otherwise it is only logged (SH_CHAL_IGNORED).
	// An enforced rule or the headless escalation above decides first; an operator deny still ends in a 403 below.
	if ($ign_cand && $ra[1] === '' && $tl !== 'c') {
		$chi = $rv('chi');
		if (is_numeric($chi) && (int)$chi >= (int)$cfg['challenge']['ignored_max']) {
			if (!empty($cfg['enforce']['challenge']) && $cap_ok && $share_in()) {
				$ra = array('captcha', 'captcha');
				$cap_ask = array('', 'puzzle');
				$st['rs'][] = 'CHAL_IGNORED';
			} else {
				$st['rs'][] = 'SH_CHAL_IGNORED';
			}
		}
	}
	// A temporary challenge / CAPTCHA override (Temporary blocks page). Read in the pipeline above, decided here exactly like an
	// enforced rule of that action; a rule that asks for more (a block, or a CAPTCHA over a challenge) keeps priority.
	$capb_x = false;                              // the CAPTCHA budget, read on its own only for an override (no rule or flag read it)
	if ($st['ovr'] === 'challenge' || $st['ovr'] === 'captcha') {
		if ($st['ovr'] === 'captcha' && !$cap_cand) { $is_nav = gv_is_nav($f); $cap_ok = $drawable('', 'puzzle'); }
		$oa = gv_override_act($st['ovr'], $st['tok'], $gate, $page, $ol, $is_nav, $oneed === '' ? $cap_ok : $drawable($oneed, $oelse));
		if ($oa[0] !== '') {
			$st['rs'][] = ($st['ovr'] === 'captcha' ? 'OVR_CAPTCHA' : 'OVR_CHALLENGE');
			if ($ra[0] === '' || ($ra[1] === 'challenge' && $oa[1] === 'captcha')) { $ra = $oa; $cap_ask = array($oneed, $oelse); }
			if ($ra[1] === 'captcha' && !$cap_cand && gv_redis_alive($conn)) {
				$capb_x = gv_redis_cmd($conn, array('GET', gv_key('cpi:' . gv_mint_net($f, $cfg))));
			}
		}
	}
	// 9a. The reading allowance: over it the page is a CAPTCHA (READ_ASK), and when the solves of the day are used up, or for a price watcher,
	// a polite 429 until the next day (READ_STOP, READ_WATCH). An enforced block and an operator's decision stay above it; a client with an
	// allow, a verified crawler and staff returned long before. The page is written down only when it is going to be served.
	$al_add = array(); $al_mark = array();
	$al_page = '';                                // which of its two pages answers a 429
	$al_need = false;                             // over it, and the request cannot be shown a CAPTCHA page: the short refusal of step 9b
	if ($al !== null && $st['ovr'] !== 'deny' && ($bot === '' || $bot_fake)) {
		$al_v = gv_al_verdict($al, $rv, $cfg);
		if ($al_v === 'ask' && !$cap_ok) { $al_v = 'ok'; }                          // no CAPTCHA can be drawn: nobody is stopped for that
		if ($al_v === 'ask' && !$al_nav) {
			if ($ra[1] === '' || $ra[1] === 'challenge') { $al_need = true; $st['rs'][] = 'READ_ASK'; }
		} elseif ($al_v === 'ask') {
			if ($ra[1] === '' || $ra[1] === 'challenge') { $ra = array('captcha', 'captcha'); $cap_ask = array('', 'puzzle'); $st['rs'][] = 'READ_ASK'; $al_page = 'wait'; }
		} elseif ($al_v === 'stop' || $al_v === 'watch') {
			if ($ra[1] !== '403') { $ra = array('429', '429'); $st['rs'][] = $al_v === 'stop' ? 'READ_STOP' : 'READ_WATCH'; $al_page = 'stop'; }
		} elseif ($al_v === 'ok' && $ra[1] === '') {
			$al_esc = gv_effective_score($st['sc'], $st['rep'], $st['ml'], $st['clf'], $cfg);
			$al_no = (!empty($cfg['enforce']['block']) && $al_esc >= (int)$cfg['hard_block_score'])
				|| ($scs_cand && $cfg['captcha']['score_mode'] === 'enforce' && $cap_ok && $al_esc >= (int)$cfg['captcha']['score'])
				|| ($st['tok'] !== 'v' && !empty($cfg['enforce']['challenge']) && $page && $share_in());
			if (!$al_no) { $al_add = gv_al_add_cmds($al); }
		}
		$al_mark = $al['mark'] ?? array();
	}
	// 9b. Strong mode: a CAPTCHA that applies to a gated GET that is not an HTML page (XHR, fetch(), an Accept without text/html)
	// cannot be shown, and without this such a request would pass with any token. It is refused with a short 403 (CAPT_NEEDED)
	// until the client holds a valid pass. POST, exempt paths, allow lists and verified crawlers never get here or are unchanged.
	// Classic mode does the same for the full address of a product or listing page (2026.12.43): there such a request is the page itself, read
	// without the CAPTCHA. The shop's other AJAX keeps the normal flow.
	$capt_need = false;
	if ($gate && ($f['method'] === 'GET' || $f['method'] === 'HEAD' || $as_get) && !gv_is_nav($f)) {
		$by_rule = ($rl !== 'c' && $rule !== null && $rule['mode'] === 'enforce' && $rule['action'] === 'captcha');
		$by_ovr = ($ol !== 'c' && $st['ovr'] === 'captcha');
		$strict = $sdef || (($by_rule || $by_ovr || $other || $f['capck'] !== '') && $full());
		// Several types: the same for a rule or an override that names a type, whatever the default is.
		$need_def = ($strict && $tl !== 'c');
		$why = ($by_rule && ($strict || $rneed !== ''));
		$nask = $why ? array($rneed, $relse) : array('', 'puzzle');
		if ($by_ovr && ($strict || $oneed !== '')) { $why = true; $nask = array($oneed, $oelse); $st['rs'][] = 'OVR_CAPTCHA'; }
		if (!$why && $need_def && ($rv('cesc') === '1' || ($f['capck'] !== '' && gv_capflag_ok($f['capck'], $cfg['secret'])))) {
			if ($share_in()) { $why = true; $st['rs'][] = 'CAPT_ESC'; }
			else { $st['rs'][] = 'SH_CAPT_ESC'; $canary_out = true; }
		}
		if (!$why && $need_def && $tok !== 'v' && gv_ignored_on($cfg) && is_numeric($rv('chi')) && (int)$rv('chi') >= (int)$cfg['challenge']['ignored_max']) {
			if (!empty($cfg['enforce']['challenge']) && $share_in()) { $why = true; $st['rs'][] = 'CHAL_IGNORED'; }
			else { $st['rs'][] = 'SH_CHAL_IGNORED'; }
		}
		$capt_need = gv_captcha_needed(true, $gate, $as_get ? 'GET' : $f['method'], false, '', $why, $why && $drawable($nask[0], $nask[1]));   // without GD the browser check stands
	}
	$cap_over = false;                            // the client is over its per-IP CAPTCHA budget
	$cap_dev = false;                             // CAPTCHA instead of the device-budget 429
	$cap_count = ($ra[1] === 'captcha') ? 'pipe' : '';
	$cap_left = false;                            // ms until that budget starts again, for the page that says how long to wait

	// 9. Rate counters, all in one round trip. Skipped entirely in degraded
	// mode; values stay 0.
	$over = $bot_over;
	$over_long = false;
	if (gv_redis_alive($conn)) {
		$window = $cfg['limits']['window'];
		$items = array();
		// The device token gets two more budgets on fixed long windows. The short
		// window above only sees speed; a scraper that paces itself (one page
		// every few seconds, around the clock) never trips it, whatever address
		// it comes from, but it cannot stay under an hourly and a daily budget
		// and still fetch a catalogue. Counted per token, so a rotating IP
		// changes nothing. Same round trip as the other counters.
		if ($st['dev'] !== '') {
			$items[] = array(gv_key('rd:' . $st['dev']), $window);
			$items[] = array(gv_key('rdh:' . $st['dev']), 3600);
			$items[] = array(gv_key('rdd:' . $st['dev']), 86400);
		}
		$uah = substr(md5((string)$f['ua']), 0, 12);
		$items[] = array(gv_key('riu:' . md5($f['ipn'] . '|' . $uah)), $window);
		$items[] = array(gv_key('ri:' . $f['ipn']), $window);
		if ($ign_cand) { $items[] = array(gv_ignored_key($f), (int)$cfg['challenge']['ignored_window']); }
		// The CAPTCHA page about to be served counts against the per-IP budget in this same pipeline; a client already over
		// its budget adds NOTHING (no key, no write): it gets a 429 below.
		if ($cap_count === 'pipe') {
			$cb = $rv('capb');
			if ($cb === false) { $cb = $capb_x; }
			if (is_numeric($cb) && (int)$cb >= (int)$cfg['captcha']['ip_budget']) { $cap_over = true; }
			else { $items[] = array(gv_key('cpi:' . gv_mint_net($f, $cfg)), (int)$cfg['captcha']['ip_window']); }
		}
		// A page view (or another request) on a pass is counted against it; static files that reach PHP are not.
		if ($pass !== null && $gate && ($f['method'] === 'GET' || $f['method'] === 'HEAD') && !gv_is_static_path($f['path'])) {
			$items[] = array(gv_key((gv_is_nav($f) ? 'pp:' : 'po:') . $pass['id']), (int)$cfg['captcha']['pass_ttl']);
		}
		if ($stamps && $gate && ($f['method'] === 'GET' || $f['method'] === 'HEAD') && !gv_is_static_path($f['path'])) {
			foreach ($stamps as $s) { $items[] = array(gv_key((gv_is_nav($f) ? 'pp:' : 'po:') . $s['id']), gv_ct_pass_ttl($cfg, $s['fb'])); }
		}
		// A page view already over that budget may get the page that says how long to wait: the time left is asked in this same round trip
		// (one read, nothing written). A pass that opens the page needs no answer to it.
		$cb = $rv('capb');
		if ($cb === false) { $cb = $capb_x; }
		$ask_left = (is_numeric($cb) && (int)$cb >= (int)$cfg['captcha']['ip_budget'] && ($cap_count === 'pipe' || $tl !== 'c') && gv_is_nav($f))
			? array(array('PTTL', gv_key('cpi:' . gv_mint_net($f, $cfg)))) : array();
		$counts = gv_bump_many($conn, $items, array_merge($al_add, $al_mark, $ask_left), $extra_out);
		if ($ask_left) { $cap_left = end($extra_out); }
		if ($st['dev'] !== '') {
			$st['cd'] = array_shift($counts);
			if ($st['cd'] > (int)$cfg['limits']['device']) { $over = true; }
			$st['cdh'] = array_shift($counts);
			if ($st['cdh'] > (int)$cfg['limits']['device_hour']) { $over = true; $over_long = true; $st['rs'][] = 'DEV_HOUR'; }
			$st['cdd'] = array_shift($counts);
			if ($st['cdd'] > (int)$cfg['limits']['device_day']) { $over = true; $over_long = true; $st['rs'][] = 'DEV_DAY'; }
		}
		$st['ciu'] = $counts[0];
		if ($st['ciu'] > (int)$cfg['limits']['ip_ua']) { $over = true; }
		$st['ci'] = $counts[1];
		if ($st['ci'] > (int)$cfg['limits']['ip']) { $over = true; }
	}
	// CAPTCHA instead of the hourly / daily device 429 (captcha.device_budget, default off): a client holding a
	// CAPTCHA-level token is waived from those two budgets; one without gets a CAPTCHA, not a 429, when the device
	// budgets are the ONLY thing it is over and the request asks for an HTML page.
	// While the reading allowance is on, a solve does not waive them without end: each of the three solves of the day lifts them by one more
	// hour's (day's) worth, and over that there is a CAPTCHA while a solve is left, then the 429 (gv_al_lift). A confirmed customer keeps the waiver.
	if ($over_long && !empty($cfg['captcha']['device_budget'])) {
		$over_other = ($st['cd'] > (int)$cfg['limits']['device']) || $bot_over || ($st['ciu'] > (int)$cfg['limits']['ip_ua']) || ($st['ci'] > (int)$cfg['limits']['ip']);
		$lift = ($al !== null && isset($al['exempt']) && !$al['exempt']) ? gv_al_lift($st['cdh'], $st['cdd'], $al['solves'], $cfg) : array(true, true);
		if ($tl === 'c' && $lift[0]) { $over = $over_other; }
		elseif (!$over_other && $gate && $page && $is_nav && $cap_ok && $lift[1]) {
			$cb = $rv('capb');
			$cap_dev = true;
			if (is_numeric($cb) && (int)$cb >= (int)$cfg['captcha']['ip_budget']) { $cap_over = true; }
		}
	}
	// A page the rate limit refuses was not read: it is taken off the allowance again (one round trip, only for such a request).
	if ($al_add && $over && !empty($cfg['enforce']['ratelimit']) && gv_redis_alive($conn)) { gv_redis_pipeline($conn, gv_al_undo_cmds($al)); }
	gv_finish($conn, $st);

	// 10. Decision, now judging the effective score.
	$st['esc'] = gv_effective_score($st['sc'], $st['rep'], $st['ml'], $st['clf'], $cfg);
	$intended  = gv_decide($st['esc'], $over, $gate, $st['tok'], $cfg['hard_block_score'],
		$st['ovr']);

	// 10b. $ra (computed before the counters): what an enforced rule adds.

	// 10c. The score CAPTCHA (captcha.score): does the effective score reach the threshold on a request it can apply to? The same
	// rule as below, asked as if the request were allowed; the decision itself is taken on what is served (gv_score_captcha). A known
	// crawler still holding its pass (verified, or not refuted yet: it only got here over its rate budget or for an enforced rule) is
	// never sent to it.
	$scs_nav = ($scs_cand && $is_nav && $gate && $page);
	$scs_crawler = ($bot !== '' && !$bot_fake);
	$scs_hit = ($scs_cand && gv_score_captcha($st['esc'], 'allow', $scs_nav, $tl, $cap_ok, 0, $scs_crawler,
		$cfg['captcha']['score'], $cfg['captcha']['score_mode']) !== '');

	// 11. Act. Every branch logs exactly one line.
	if ($intended === 'allow' && $ra[0] === '' && !$scs_hit && !$capt_need && !$al_need) {
		gv_emit($f, $st, 'allow', 0, $t0, $log);
		gv_arm_outcome($cfg, $f, $log);
		return;                                   // zero bytes of output
	}
	if ($intended === 'allow' && $ra[0] !== '') { $intended = ($ra[0] === 'captcha') ? 'challenge' : $ra[0]; }     // a CAPTCHA page is a challenge in the log

	// Holdout: a small deterministic slice measured but never enforced against.
	// It is the only source of outcome data this system has not already biased
	// with its own gating, and the only way to estimate false negatives.
	// Applied at the gate, so the intended action is still computed and logged.
	$st['hold'] = gv_is_holdout(($st['dev'] !== '' ? $st['dev'] : $f['ip']),
		$cfg['holdout_salt'], $cfg['holdout_pct']) ? 1 : 0;
	// What is actually served: the first rule that matches AND is enforced. The
	// holdout suppresses the classifier's own decisions (score block, challenge)
	// but never a 429 (resource protection) or an operator deny (an action); a
	// deny is passed through gv_served untouched by the holdout for that reason.
	$served = gv_served($st['esc'], $over, $gate, $st['tok'], $cfg['hard_block_score'], $st['ovr'],
		$cfg['enforce'], $st['hold'], $page);
	// The challenge share: the guard's own challenge is served only inside it. Outside, the decision is taken again with the
	// challenge masked (gv_served), exactly as when enforce.challenge is off for this visitor. Rules and overrides below are not
	// affected: they are applied on top of this, at 100 %.
	if ($served === 'challenge' && $share_pct < 100 && !$share_in()) {
		$served = gv_served($st['esc'], $over, $gate, $st['tok'], $cfg['hard_block_score'], $st['ovr'],
			$cfg['enforce'], $st['hold'], $page, false);
		$canary_out = true;
	}
	if ($st['ovr'] === 'deny') { $served = '403'; }                // an operator action: acts in monitor mode too, and the holdout never suppresses it
	if ($ra[1] === '403') { $served = '403'; }
	elseif ($ra[1] === 'challenge' && $served === 'allow') { $served = 'challenge'; }
	elseif ($ra[1] === 'captcha' && ($served === 'allow' || $served === 'challenge')) { $served = 'captcha'; }
	elseif ($ra[1] === '429' && $served !== '403') { $served = '429'; }              // the reading allowance
	elseif ($cap_dev && $served === '429') { $served = 'captcha'; }
	// The score CAPTCHA (captcha.score): only on top of an allow or a browser check, so a 403, a 429 or a CAPTCHA already decided
	// above stays as it is. In enforce mode (outside the holdout) the page is a CAPTCHA (CAPT_SCORE) and counts against the per-IP
	// CAPTCHA budget read in the pipeline; in log mode it is only logged (SH_CAPT_SCORE) and nothing changes for the visitor.
	$scs = $scs_hit ? gv_score_captcha($st['esc'], $served, $scs_nav, $tl, $cap_ok, $st['hold'], $scs_crawler,
		$cfg['captcha']['score'], $cfg['captcha']['score_mode']) : '';
	if ($scs !== '') { $st['rs'][] = $scs; }
	if ($scs === 'CAPT_SCORE') {
		$served = 'captcha';
		if ($intended === 'allow') { $intended = 'challenge'; }   // a CAPTCHA page is a challenge in the log
		$cb = $rv('capb');
		if (is_numeric($cb) && (int)$cb >= (int)$cfg['captcha']['ip_budget']) { $cap_over = true; }
	}
	// Strong mode, step 9b: the short 403 takes the place of an allow or a browser check; a 403 or 429 stays what it is. Logged as a
	// challenge (it asks for a CAPTCHA, it is not a block).
	// A POST (PUT, ...) to a product or listing page without a token while the reading allowance is on: the same, in place of the check page.
	if ((($capt_need || $al_need) && gv_captcha_needed_served($served, true) === 'challenge') || ($as_get && ($served === 'challenge' || $served === 'captcha'))) {
		if ($intended !== 'allow' && $intended !== 'challenge') { $st['rs'][] = 'SH_' . $intended; }
		$st['rs'][] = 'CAPT_NEEDED';
		gv_emit($f, $st, 'challenge', 0, $t0, $log);
		gv_send_403();
		exit;
	}
	// A CAPTCHA for a client over its per-IP CAPTCHA budget is a 429, decided here with NO Redis work at all. A page view gets a small page
	// that says how long to wait (2026.12.46, gv_captcha_budget_send), everything else the short text.
	$al_wait = ($al_page === 'wait' && $served === 'captcha' && $cap_over);          // many tabs waiting for one CAPTCHA: say so
	$cap_wait = false;
	if ($served === 'captcha' && $cap_over) { $served = '429'; $st['rs'][] = 'CAPT_BUDGET'; $cap_wait = gv_captcha_budget_page($f); }
	$served_act = ($served === 'captcha') ? 'challenge' : $served;
	if ($served === 'captcha') {
		$st['cap'] = 'show';
		$st['cty'] = $strong ? $cfg['captcha']['type'] : 'classic';
		if ($ct !== null) {
			if ($ra[1] !== 'captcha') { $cap_ask = array('', 'puzzle'); }                 // the score CAPTCHA, or the one instead of a device 429
			$st['cty'] = $cap_ask[0] === '' ? $ct['default'] : $cap_ask[0];
			$cap_plan = $ct_plan($cap_ask[0], $cap_ask[1]);
			$st['cfb'] = gv_ct_fb_word($cap_plan);
			if ($cap_plan[0] === 'later') { $st['cap'] = 'later'; $st['rs'][] = 'CAPT_LATER'; }
		}
		// Redis is not alive: the attempt counter cannot count, so this CAPTCHA is issued with a proof of work of at least 20 bits
		// that is bound to every typed answer (gv_captcha_pow_bits): each guess costs real CPU, and an answer of at least 6 characters.
		if (!empty($st['rd'])) { $st['rs'][] = 'CAPT_DEGRADED'; }
	}

	if ($served === 'allow') {
		// Monitor mode or holdout: record what would have happened and allow.
		// The application runs, so this path is armed like any other allow -
		// and it is where the holdout's outcome data comes from.
		if ($canary_out) { $st['rs'][] = 'SH_CANARY'; }       // would have been challenged with challenge.pct at 100
		// Observe token (challenge.observe_tokens): a token-less page view that would have been asked for a token gets a device
		// id instead. No Redis, no extra page: one HMAC and a cookie (more HMACs only while a share below 100 % is enforced).
		if (gv_observe_eligible($cfg, $f, $st)) {
			$opct = !empty($cfg['enforce']['challenge']) ? $share_pct : 100;
			$okey = ($opct < 100) ? gv_share_key($cfg['secret']) : '';
			$was_in = ($opct < 100) ? gv_share_in($okey, gv_share_ident('', $f['ip'], substr(md5((string)$f['ua']), 0, 12)), $opct) : true;
			if (gv_observe_issue($cfg, $f, gv_tok_observe_make($cfg['secret'], $opct, $okey, $was_in))) { $st['ot'] = 1; }
		}
		// intended 'allow' gets here only with SH_CAPT_SCORE on the row (log mode, or the holdout): it is a plain allow, not a shadow.
		gv_emit($f, $st, $intended, $intended === 'allow' ? 0 : 1, $t0, $log);
		gv_arm_outcome($cfg, $f, $log);
		return;
	}
	if ($served_act !== $intended) {
		// A higher rule matched but is in shadow, and a lower one is enforced.
		// One row per request: it carries what was served, and names the
		// shadowed rule in rs so the would-be action is not lost.
		$st['rs'][] = 'SH_' . $intended;
	}
	if ($served_act === 'challenge') { $st['hst'] = gv_app_page($cfg, $f); }          // 0 (not logged) for everybody but a page view inside an app
	gv_emit($f, $st, $served_act, 0, $t0, $log);
	$intended = $served;
	if ($intended === '403') { gv_send_403(); exit; }
	if ($intended === '429' && ($al_page === 'stop' || $al_wait)) { gv_al_send($cfg, $al_page, time(), $al_nav, gv_captcha_budget_left($cap_left, $cfg)); exit; }
	if ($intended === '429' && $cap_wait) { gv_captcha_budget_send($cfg, $f, gv_captcha_budget_left($cap_left, $cfg), $strong || $ct !== null); exit; }
	if ($intended === '429') { gv_send_429(); exit; }
	if ($served === 'captcha') {
		// The CAPTCHA instead of a device 429 and the score CAPTCHA are counted here (one extra command, only on those paths); a rule's
		// CAPTCHA was counted in the counters pipeline.
		if (($cap_dev && $ra[1] !== 'captcha') || $scs === 'CAPT_SCORE') { gv_captcha_count_page($cfg, $f, $log); }
		if ($ct !== null) { gv_ct_serve($cfg, $f, $log, $ct, $st['cty'], $cap_plan, ($rule !== null) ? (int)$rule['pow_bits'] : 0, !empty($st['rd'])); exit; }
		if ($strong) {
			gv_strong_serve($cfg, $f, $log, ($rule !== null) ? (int)$rule['pow_bits'] : 0, !empty($st['rd']));
			exit;
		}
		$pb = max(0, min(24, (int)$cfg['challenge']['pow_bits']));
		if ($rule !== null && (int)$rule['pow_bits'] > 0) { $pb = (int)$rule['pow_bits']; }
		gv_captcha_serve($cfg, $f, gv_captcha_pow_bits($cfg, $pb, !empty($st['rd'])), !empty($st['rd']));
		exit;
	}
	$bits  = max(0, min(24, (int)$cfg['challenge']['pow_bits']));
	if ($ra[1] === 'challenge' && $rule !== null && (int)$rule['pow_bits'] > 0) { $bits = (int)$rule['pow_bits']; }
	$nonce = gv_nonce_make($cfg['secret'], $f['ua'], !empty($cfg['challenge']['bind_ip']) ? $f['ip'] : '', $bits);
	gv_challenge_render($nonce, $cfg['strings'], $bits);
	exit;
}

$gv_t0 = microtime(true);
// GV_NO_AUTORUN lets the admin panel load this file as a library - it needs
// gv_cfg_load() and the overlay validators, and must not run a request cycle
// on itself. prepend.php never defines it, so the guard still runs normally
// in front of the host application.
if (PHP_SAPI !== 'cli' && !defined('GV_NO_AUTORUN')) {
	try {
		gv_run($gv_t0);
	} catch (\Throwable $e) {
		// fail-open: never break the host application, but leave a trace. This also
		// covers a config file that does not parse; gv_errlog falls back to the
		// shipped log directory when no config was loaded.
		gv_errlog('guard_exception', get_class($e) . ': ' . $e->getMessage()
			. ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
	}
}
