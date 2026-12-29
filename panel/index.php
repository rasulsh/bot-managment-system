<?php
// Bot Guard admin panel - front controller.
//
// Session check, routing and dispatch. Every route is listed here explicitly;
// there is no dynamic include of a path derived from the request.
declare(strict_types=0);

if (PHP_VERSION_ID < 80000) {
	http_response_code(500);
	header('Content-Type: text/plain; charset=utf-8');
	header('X-LiteSpeed-Cache-Control: no-cache');
	echo 'Bot Guard panel requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n";
	exit;
}

define('GP_BOOT', 1);

require_once __DIR__ . '/config_io.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/acl.php';
require_once __DIR__ . '/demo.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/update.php';
require_once __DIR__ . '/replay.php';
require_once __DIR__ . '/filters.php';
require_once __DIR__ . '/savedfilters.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/reasons.php';
require_once __DIR__ . '/overrides.php';
require_once __DIR__ . '/labels.php';
require_once __DIR__ . '/uarule.php';
require_once __DIR__ . '/live.php';
require_once __DIR__ . '/flags.php';
require_once __DIR__ . '/logpage.php';
require_once __DIR__ . '/logindex.php';
require_once __DIR__ . '/logsearch.php';
require_once __DIR__ . '/dash.php';
require_once __DIR__ . '/health.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/iplists.php';
require_once __DIR__ . '/feeds.php';
require_once __DIR__ . '/staff.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/shell.php';
require_once __DIR__ . '/insights.php';
require_once __DIR__ . '/cases.php';
require_once __DIR__ . '/autopilot.php';
require_once __DIR__ . '/quickmenu.php';
require_once __DIR__ . '/captchatry.php';
require_once __DIR__ . '/captypes.php';
require_once __DIR__ . '/appcheck.php';
require_once __DIR__ . '/captchastuck.php';
require_once __DIR__ . '/queries.php';

$GP_LANG = require __DIR__ . '/lang.php';

// Translate one key. Missing keys render as the key itself rather than blank,
// so a typo is visible instead of silently producing an empty label.
function gp_t($key) {
	global $GP_LANG;
	return isset($GP_LANG[$key]) ? $GP_LANG[$key] : $key;
}

gp_note_panel_prefix();       // see panel/data.php

// --------------------------------------------------------------------------
// Headers
// --------------------------------------------------------------------------

// The hardening headers shared by every panel response, minus Content-Type so
// each caller sets its own (text/html for pages, text/csv for the log export).
function gp_hardening_headers() {
	if (headers_sent()) { return; }
	header('X-Content-Type-Options: nosniff');
	header('Referrer-Policy: no-referrer');
	header('X-Frame-Options: DENY');
	// Keep every panel response out of search results. Together with the robots
	// meta tag in layout.php; robots.txt is deliberately NOT used (see
	// docs/09-ADMIN-PANEL.md): it would announce the panel's URL and stop crawlers
	// from ever reading this header.
	header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
	header('Cache-Control: no-store, no-cache, must-revalidate');
	// LiteSpeed's page cache (LSCache) must never keep a panel page: it caches on its own header, not on Cache-Control. Every panel
	// response carries this (the versioned static assets are the only cacheable thing, and they are served by the web server itself).
	header('X-LiteSpeed-Cache-Control: no-cache');
	// 'unsafe-inline' for scripts is required because every enhancement in this
	// panel is a small inline block - there is no bundler and no external JS.
	header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
		. "style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; "
		. "connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}

function gp_send_headers() {
	if (headers_sent()) { return; }
	header('Content-Type: text/html; charset=utf-8');
	gp_hardening_headers();
}

// A bare 404 with no body. Used when the panel is not installed, so nothing
// hints that a panel exists at this path at all.
function gp_bare_404() {
	if (!headers_sent()) {
		http_response_code(404);
		header('Content-Type: text/plain; charset=utf-8');
		header('X-Robots-Tag: noindex, nofollow');
		header('Cache-Control: no-store');
		header('X-LiteSpeed-Cache-Control: no-cache');
	}
	exit;
}

// --------------------------------------------------------------------------
// Boot
// --------------------------------------------------------------------------

$gp_cfg = gp_panel_config();
if ($gp_cfg === null) {
	// No credentials installed: the panel does not exist as far as the web is
	// concerned. Run php panel/setpass.php to install it.
	gp_bare_404();
}
if (PHP_SAPI !== 'cli') { gp_staff_ensure(); }     // staff bypass key: created on the first panel request after an install or update (panel/staff.php)

if (!gp_ip_allowed($gp_cfg)) {
	gp_send_headers();
	http_response_code(403);
	echo '<!doctype html><html lang="en" dir="ltr"><meta charset="utf-8"><body>'
		. gp_e(gp_t('login_ip_blocked')) . '</body></html>';
	exit;
}

$gp_route = (isset($_GET['r']) && is_string($_GET['r'])) ? $_GET['r'] : 'dashboard';
$gp_user = gp_current_user();
$gp_role = gp_current_role();      // '' when nobody is signed in
$gp_flash = array();          // array of array(kind, message)
gp_flash_load_from_cookie();  // pick up any flash left by the previous redirect
$gp_post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$gp_section = ($gp_post && gp_section_valid(gp_post_section($gp_route, $_POST))) ? gp_post_section($gp_route, $_POST) : '';   // where this POST's messages go

// $section: the page section the message belongs to (default: the section of the POST action being handled, see gp_post_section).
function gp_flash($kind, $message, $section = null, $undo = null) {
	global $gp_flash, $gp_section;
	$e = array('kind' => $kind, 'message' => $message);
	$sec = $section === null ? (string)$gp_section : (string)$section;
	if ($sec !== '') { $e['section'] = $sec; }
	if ($undo !== null) { $e['undo'] = $undo; }
	$gp_flash[] = $e;
}

// Persist any pending flashes into a short-lived signed cookie (gp_flash_encode
// lives in auth.php). SameSite=Strict (like the login and known-device cookies; the session cookie is Lax), so it
// rides the same-site 303 and is never sent cross-site.
function gp_flash_save_to_cookie() {
	global $gp_flash, $gp_cfg;
	if (headers_sent() || empty($gp_flash)) { return; }
	$secret = isset($gp_cfg['session_secret']) ? (string)$gp_cfg['session_secret'] : '';
	$value = gp_flash_encode($gp_flash, $secret);
	if ($value === '') { return; }
	setcookie(GP_FLASH_COOKIE, $value, array(
		'expires'  => time() + 30,
		'path'     => gp_cookie_path(),
		'secure'   => gp_is_https(),
		'httponly' => true,
		'samesite' => 'Strict',
	));
}

// Merge flashes left by the previous request, then expire the cookie at once so
// a message is shown exactly once. Any verification failure is ignored silently.
function gp_flash_load_from_cookie() {
	global $gp_flash, $gp_cfg;
	$raw = isset($_COOKIE[GP_FLASH_COOKIE]) ? (string)$_COOKIE[GP_FLASH_COOKIE] : '';
	if ($raw === '') { return; }
	gp_flash_clear_cookie();
	$secret = isset($gp_cfg['session_secret']) ? (string)$gp_cfg['session_secret'] : '';
	foreach (gp_flash_decode($raw, $secret) as $entry) {
		$gp_flash[] = $entry;
	}
}

function gp_flash_clear_cookie() {
	if (headers_sent()) { return; }
	setcookie(GP_FLASH_COOKIE, '', array(
		'expires'  => time() - 3600,
		'path'     => gp_cookie_path(),
		'secure'   => gp_is_https(),
		'httponly' => true,
		'samesite' => 'Strict',
	));
}

function gp_redirect($route, $extra = array(), $to_section = '') {
	$query = array_merge(array('r' => $route), $extra);
	$url = 'index.php?' . http_build_query($query);
	// Back to the section that was acted on, so the message is on screen (same page only).
	global $gp_flash, $gp_route;
	if ($route === $gp_route && !empty($gp_flash)) {
		foreach (array_reverse($gp_flash) as $m) { if (!empty($m['section'])) { $url .= '#msg-' . $m['section']; break; } }
	} elseif ($to_section !== '') { $url .= '#msg-' . $to_section; }      // the row of another page the action was pressed on (gp_quick_back)
	gp_flash_save_to_cookie();                 // carry any pending flash across the 303
	if (!headers_sent()) { header('Cache-Control: no-store'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Location: ' . $url, true, 303); }
	exit;
}

// Render a view inside the layout. $view is a fixed name from the route table,
// never anything derived from the request.
function gp_render($view, array $vars = array()) {
	global $gp_user, $gp_role, $gp_flash, $gp_route;
	$vars['user'] = $gp_user;
	$vars['role'] = $gp_role;
	$vars['flash'] = ($view === 'login') ? array() : $gp_flash;   // login draws its own message in the card
	$vars['route'] = $gp_route;
	$vars['view_file'] = __DIR__ . '/views/' . $view . '.php';
	gp_send_headers();
	extract($vars, EXTR_SKIP);
	require __DIR__ . '/views/layout.php';
	exit;
}

// --------------------------------------------------------------------------
// Login and logout
// --------------------------------------------------------------------------

if ($gp_route === 'login') {
	if ($gp_user !== null) { gp_redirect('dashboard'); }
	$gp_login_msg = '';
	if ($gp_post && gp_panel_config() !== null && !gp_login_csrf_check($_POST['csrf'] ?? '')) {
		// A POST without the cookie and its matching field (a cross-site form, an expired page): not an attempt, nothing is counted.
		$gp_login_msg = gp_t('login_csrf');
		$gp_login_user = is_string($_POST['username'] ?? null) ? substr($_POST['username'], 0, 200) : '';   // the name stays, the password never does
		unset($_COOKIE[GP_LOGIN_CSRF_COOKIE]);                                                              // a stale cookie is replaced below with the form
		$gp_post = false;
	}
	if ($gp_post) {
		$result = gp_login_attempt($_POST['username'] ?? '', $_POST['password'] ?? '');
		if ($result[0]) { gp_redirect('dashboard'); }
		// The message is drawn inside the login card, not by the layout.
		$gp_login_msg = $result[1] === 'login_locked'
			? sprintf(gp_t('login_locked'), max(1, (int)ceil(((int)($result[2] ?? 0)) / 60)))
			: gp_t($result[1]);
		$gp_login_user = is_string($_POST['username'] ?? null) ? substr($_POST['username'], 0, 200) : '';
	}
	gp_render('login', array('login_msg' => $gp_login_msg ?? '', 'login_user' => $gp_login_user ?? '', 'login_csrf' => gp_login_csrf_issue()));
}

if ($gp_route === 'logout') {
	if ($gp_user !== null && gp_csrf_check($_POST['csrf'] ?? '')) {
		gp_logout($gp_user);
	}
	gp_redirect('login');
}

// --------------------------------------------------------------------------
// Everything below requires a session
// --------------------------------------------------------------------------

// The Request log's search endpoint (?r=logs&api=search, 2026.12.18) answers JSON, its refusals too: the page's script cannot follow a
// redirect to the login page, so it is told what happened instead (401 no session, 403 the role may not read the Request log).
$gp_logs_api = ($gp_route === 'logs' && isset($_GET['api']));
if ($gp_user === null) {
	if ($gp_logs_api) { gp_lxs_json(401, array('ok' => false, 'error' => 'login', 'message' => gp_t('lx_err_login'))); }
	gp_redirect('login');
}

// Access control: ONE permission map (panel/acl.php), checked here for GET and POST BEFORE any handler runs. Deny by default:
// a route or POST action that is not in the map needs the admin role. A denied request gets HTTP 403 and an audit line.
$gp_method = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') ? 'POST' : 'GET';
$gp_action = gp_acl_action($gp_route, $_POST);
if (!gp_acl_allows($gp_role, $gp_route, $gp_method, $gp_action)) {
	gp_audit_append(array('event' => 'acl_denied', 'actor' => $gp_user, 'ip' => gp_client_ip(), 'key' => substr($gp_route, 0, 60),
		'old' => null, 'new' => array('method' => $gp_method, 'action' => substr($gp_action, 0, 40), 'role' => $gp_role)));
	// An address that is no page at all is still denied (and recorded), but answered as what it is: not found, inside the layout
	// (ui-audit NAV-11). A real page the role may not open stays a 403.
	if (!array_key_exists($gp_route, gp_acl_map())) {
		http_response_code(404);
		gp_render('notfound');
	}
	if ($gp_logs_api) { gp_lxs_json(403, array('ok' => false, 'error' => 'denied', 'message' => gp_t('lx_err_denied'))); }
	http_response_code(403);
	gp_render('forbidden');
}

// State-changing routes are POST only and must carry the CSRF token. A GET
// never changes state anywhere in this panel.
// A body larger than post_max_size arrives with NO post data at all. Decided here, before the CSRF gate empties $_POST itself: a request
// the CSRF check rejected is not also "an upload that was too big" (the page used to report both for the same request).
$gp_body_overflow = ($gp_post && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0);
if ($gp_post && !gp_csrf_check($_POST['csrf'] ?? '')) {
	if (!$gp_body_overflow) { gp_flash('error', gp_t('err_csrf')); }       // an over-size body has its own message (no token could arrive with it)
	$gp_post = false;
	$_POST = array();
}

$gp_ip = gp_client_ip();

switch ($gp_route) {

	case 'dashboard':
		// The Demo role gets a separate, data-minimised view model and nothing else (panel/demo.php).
		if ($gp_role === 'demo') { gp_render('demo', array('demo' => gp_demo_model())); }
		// 2026.12.22: a case decided or undone (views/cases.php, and the Undo of its message). Admin only (the ACL map).
		if ($gp_post && (isset($_POST['case_decide']) || isset($_POST['case_undo']))) {
			$cid = is_string($_POST['case'] ?? null) ? $_POST['case'] : (is_string($_POST['case_undo'] ?? null) ? $_POST['case_undo'] : '');
			if (isset($_POST['case_undo'])) {
				$r = gp_case_undo((string)$_POST['case_undo'], $gp_user, $gp_ip);
				gp_flash($r[0] ? 'ok' : 'error', $r[1]);
			} else {
				$found = null;
				foreach (gp_cases_now($gp_role, $lx_cases) as $c) { if ($c['id'] === $cid) { $found = $c; } }
				$r = $found === null ? array(false, gp_t('case_gone'), '')
					: gp_case_decide($found, is_string($_POST['choice'] ?? null) ? $_POST['choice'] : '', $gp_role, $gp_user, $gp_ip);
				gp_flash($r[0] ? 'ok' : 'error', $r[1], null, $r[0] ? gp_undo('dashboard', array('case_undo' => $cid)) : null);
				if ($r[2] !== '') { gp_flash('warn', $r[2]); }
			}
			gp_redirect('dashboard', array('view' => 'cases'));
		}
		if ($gp_post && isset($_POST['killswitch'])) {
			$stop = $_POST['killswitch'] === 'stop';
			// Stopping all protection takes a confirmation step: the form that carries confirm=1 is only drawn by the confirmation state.
			$dv = (($_GET['view'] ?? '') === 'details') ? array('view' => 'details') : array();     // pressed on the full dashboard: back to it
			if ($stop && (($_POST['confirm'] ?? '') !== '1')) { gp_redirect('dashboard', $dv + array('kill_confirm' => 1)); }
			if (gp_killswitch_set($stop)) {
				gp_audit_append(array('event' => 'killswitch', 'actor' => $gp_user,
					'ip' => $gp_ip, 'key' => 'guard.off',
					'old' => $stop ? false : true, 'new' => $stop ? true : false));
				gp_flash($stop ? 'warn' : 'ok', gp_t($stop ? 'dash_kill_stopped' : 'dash_kill_started'));
			} else {
				// The emergency button did nothing (the project directory is not
				// writable by PHP). Saying so is the whole point of the button.
				gp_flash('error', gp_t('write_failed'));
			}
			gp_redirect('dashboard', $dv);
		}
		if (($_GET['view'] ?? '') === 'cases') {
			$cases = gp_cases_now($gp_role, $lx_cases, $cases_at);
			// The menu's count keeps the last complete answer while the background job has none yet.
			if ($cases_at !== 0) { gp_cases_remember($gp_role, count($cases)); }
			$sel = is_string($_GET['case'] ?? null) ? $_GET['case'] : '';
			gp_render('cases', array('cases' => $cases, 'sel' => $sel, 'tab' => (($_GET['tab'] ?? '') === 'decided') ? 'decided' : 'open',
				'done' => gp_cases_done(), 'lx' => $lx_cases, 'derived_at' => $cases_at));
		}
		$hin = gp_health_inputs();
		$hjobs = $hin['jobs'];
		$hcfg = gp_cfg();
		$hrules = gp_rules_state();
		$hlists = gp_iplists_state()['lists'];
		$alerts = gp_health_alerts($hin);
		// 2026.12.22: the Overview (views/overview.php). The full dashboard (health, funnel, jobs, storage, ...) is ?view=details.
		if (($_GET['view'] ?? '') !== 'details') {
			$lx = gp_lx_state();
			$gl = gp_groups($lx);
			$groups = is_array($gl) ? $gl['groups'] : null;
			$seen = is_array($gl) ? ($gl['seen'] ?? null) : null;
			$ready = gp_ready_evidence($lx);
			$derived_at = gp_derived_at($gl, $ready);
			$cases = gp_cases(array('snapshot' => $hin['snapshot'], 'alerts' => $alerts, 'groups' => $groups, 'seen' => $seen,
				'main' => is_array($gl) ? (string)($gl['main'] ?? '') : '', 'main_set' => !empty($gl['main_set']), 'wrong' => is_array($gl) ? ($gl['wrong'] ?? null) : null, 'ready' => $ready, 'rules' => $hrules['rules'], 'lists' => $hlists, 'role' => $gp_role,
				'done' => gp_cases_done(), 'scale' => $hin['captcha_scale'] ?? array(), 'autopilot' => gp_ap_state()));
			if ($derived_at !== 0) { gp_cases_remember($gp_role, count($cases)); }
			gp_render('overview', array(
				'snapshot' => $hin['snapshot'], 'cases' => $cases, 'groups' => $groups, 'seen' => $seen, 'derived_at' => $derived_at,
				'groups_pending' => is_array($gl) && $gl['groups'] === null,
				'kill' => gp_killswitch_on(), 'kill_confirm' => (($_GET['kill_confirm'] ?? '') === '1'),
				'pipeline' => gp_pipeline_status(), 'span' => (($_GET['span'] ?? '') === '7d') ? '7d' : '24h',
				'stuck' => gp_cs_open(gp_cs_counted()),
			));
		}
		gp_render('dashboard', array(
			'snapshot' => $hin['snapshot'], 'clf_labels' => gp_clf_labels(), 'ready_ev' => $ready_ev = gp_ready_evidence(gp_lx_state()),
			'derived_at' => gp_derived_at(null, $ready_ev),
			'cfg'      => $hcfg,
			'kill'     => gp_killswitch_on(),
			'kill_confirm' => (($_GET['kill_confirm'] ?? '') === '1'),
			'redis_up' => $hin['redis_up'],
			'health'   => gp_guard_health(),
			'rinfo'    => gp_redis_info(),
			'exposed'  => $hin['exposed'],
			'pipeline' => gp_pipeline_status(),
			'storage'  => $hin['storage'],
			'ip_open'  => empty($gp_cfg['ip_allowlist']),
			'geo_warn' => $hin['geo_warn'],
			'alerts'   => $alerts,
			'jobs'     => $hjobs,
			'queue'    => $hin['queue'],
			'cron'     => $hin['cron'],
			'cron_card' => gp_cron_card_needed($hjobs, $hin['cron']),
			'cron_lines' => gp_cron_setup_lines($hjobs, $hin['cron']),
			'protection' => gp_protection_mode($hcfg, $hrules['rules'], $hlists, 'gp_temp_stops_active'),
			'rsum'     => gp_rules_summary($hrules['rules']),
			'isum'     => gp_iplists_summary($hlists),
			'rules'    => $hrules['rules'],
			'iplists'  => $hlists,
			'geo'      => gp_geo_status(),
			'feeds'    => $hin['feeds'],
			'perms'    => $hin['perms'],
			// Chart markers from the change history (2026.11.46): the last 8 days of the audit trail, newest 2000 entries at most.
			'events'   => gp_dash_events(gp_audit_read(2000), time() - 8 * 86400, time()),
		));

	case 'logs':
		$filter = gp_logs_filter_from_request();
		// The list a row's Details link was on (its filter, range and position): an action in the panel returns there (F-22, 2026.12.21).
		$lback = gp_quick_back($_GET['back'] ?? '');
		$list_url = $lback !== null && $lback[0] === 'logs' ? 'index.php?' . http_build_query(array('r' => 'logs') + $lback[1]) : '';
		// One row's Details panel (ui-roadmap D5, 2026.11.54): ?r=logs&date=YYYYMMDD&row=<byte offset>&rid=<request id>. Read only, the
		// same GET permission as the page. frag=1 answers the bare panel for the page's script; without it the panel is a page of its own
		// (the link works without JavaScript). The row is read again from the log and must carry that request id (gp_logp_row).
		if (isset($_GET['row'], $_GET['rid']) && is_string($_GET['row']) && is_string($_GET['rid'])) {
			$dday = preg_replace('/\D/', '', (string)($filter['date'] ?? ''));
			$drow = (ctype_digit($_GET['row']) && strlen($_GET['row']) <= 12 && strlen($dday) === 8) ? gp_logp_row($dday, (int)$_GET['row'], $_GET['rid']) : array(null, 'missing');
			if (($_GET['frag'] ?? '') === '1') {
				gp_send_headers();
				if ($drow[0] === null) { http_response_code(404); echo '<p class="gp-help" role="alert" data-logs="detail-missing">' . gp_e(gp_t('logs_detail_missing')) . '</p>'; exit; }
				$row = $drow[0]; $f = array('date' => $dday); $role = $gp_role;
				$lx = gp_lx_state();
				require __DIR__ . '/views/traffic_drawer.php';
				exit;
			}
			if ($drow[0] === null) { http_response_code(404); }
			gp_render('traffic', array('one' => true, 'row' => $drow[0], 'day' => $dday, 'list_url' => $list_url, 'lx' => gp_lx_state()));
		}
		// 2026.12.18: the search index (panel/logindex.php, written by the background job only; panel/logsearch.php). It answers the page and
		// the JSON search unless it cannot be used (the day view then says why in one line) or the address asks for the day view (view=day, or
		// a byte position of the day pager: pos, first, cursor). Everything here only reads: the connection is opened read-only.
		$lx = gp_lx_state();
		if (isset($_GET['ix']) && is_string($_GET['ix'])) {
			// One index row's Details (?r=logs&ix=<id>): built from the index row, no file is read. raw=1 reads its original JSONL line by its
			// day file and byte offset (gp_lx_raw: the line must still carry the row's request id). frag=1 answers the bare panel for the script.
			$ixid = preg_match('/^[1-9]\d{0,18}$/', $_GET['ix']) ? $_GET['ix'] : '';
			$xraw = ($_GET['raw'] ?? '') === '1';
			$xrow = null;
			if ($ixid !== '' && $lx['mode'] === 'index') {
				try { $xrow = $xraw ? gp_lx_raw($lx['db'], (int)$ixid)[0] : gp_lx_row_by_id($lx['db'], (int)$ixid); }
				catch (\Throwable $e) { $xrow = null; }
			}
			if (($_GET['frag'] ?? '') === '1') {
				gp_send_headers();
				if ($xrow === null) { http_response_code(404); echo '<p class="gp-help" role="alert" data-logs="detail-missing">' . gp_e(gp_t($xraw ? 'lx_raw_missing' : 'logs_detail_missing')) . '</p>'; exit; }
				$row = $xrow; $f = array(); $role = $gp_role; $ix = $ixid; $raw = $xraw;
				require __DIR__ . '/views/traffic_drawer.php';
				exit;
			}
			if ($xrow === null) { http_response_code(404); }
			gp_render('traffic', array('one' => true, 'row' => $xrow, 'day' => $xrow ? (string)($xrow['_day'] ?? '') : '', 'ix' => $ixid, 'raw' => $xraw, 'list_url' => $list_url, 'lx' => $lx));
		}
		// 2026.12.22: the top bar's search (?find=) becomes the filter it means; Groups (?view=groups). Live is its own view of Traffic
		// (r=live, 2026.12.23): an address with ?live=1 goes there with its filters.
		if (($_GET['live'] ?? '') === '1' && !$gp_logs_api) {
			gp_redirect('live', array_diff_key($_GET, array_flip(array('r', 'live', 'frag', 'n', 'pos', 'dir', 'first', 'cursor', 't', 'date', 'view'))));
		}
		if (isset($_GET['find']) && is_string($_GET['find']) && !$gp_logs_api) {
			// Whether an address or a User-Agent in the search index holds the word: which of the two a word means.
			$gp_has = function ($what, $want) {
				$lx = gp_lx_state();
				if ($lx['mode'] !== 'index') { return null; }
				try { return $lx['db']->one('SELECT 1 FROM ' . ($what === 'path' ? 'paths WHERE p' : 'ua WHERE ua') . " LIKE ? ESCAPE '\\'", array(gp_lxs_like($want))) !== null; }
				catch (\Throwable $e) { return null; }
			};
			$t = gp_find_target(trim(substr($_GET['find'], 0, 200)), $gp_has);
			if ($t !== null && $t[0] !== 'logs') { gp_redirect($t[0], $t[1], $t[2] ?? ''); }
			// The Traffic page's search carries the filters in use (with=<their query string>): the search adds to them.
			$keep = array();
			if (is_string($_GET['with'] ?? null)) { parse_str(substr($_GET['with'], 0, 4000), $keep); }
			$keep = array_filter(array_diff_key($keep, array_flip(array('r', 'find', 'with', 'frag', 'pos', 'dir', 'first', 'cursor', 't', 'view', 'ix', 'raw'))), 'is_string');
			foreach ($t !== null ? array_keys($t[1]) : array() as $k) { unset($keep[$k . '_op']); }
			gp_redirect('logs', ($t !== null ? $t[1] : array()) + $keep);
		}
		if (($_GET['view'] ?? '') === 'groups') {
			$gl = gp_groups($lx);
			gp_render('traffic', array('groups' => array('list' => is_array($gl) && $gl['groups'] !== null ? gp_groups_fastest($gl['groups'], GP_GROUPS_MAX) : null,
				'seen' => is_array($gl) ? ($gl['seen'] ?? null) : null, 'pending' => is_array($gl) && $gl['groups'] === null, 'main' => gp_main_country_shown($lx)), 'lx' => $lx,
				'derived_at' => gp_derived_at($gl, null)));
		}
		$lx_day = (($_GET['view'] ?? '') === 'day') || isset($_GET['pos']) || isset($_GET['first']) || isset($_GET['cursor']);
		if ($gp_logs_api) {
			if ($lx['mode'] !== 'index') { gp_lxs_json(503, array('ok' => false, 'error' => 'index', 'why' => $lx['why'], 'message' => gp_t('lx_err_index'))); }
			if ($_GET['api'] !== 'search') { gp_lxs_json(400, array('ok' => false, 'error' => 'api', 'message' => gp_t('lx_error'))); }
			try { $lxm = gp_lxs_page($filter, $_GET, $lx); }
			catch (\Throwable $e) {
				$lxb = gp_lx_is_broken($e);
				gp_lxs_json($lxb ? 503 : 500, array('ok' => false, 'error' => $lxb ? 'index' : 'search', 'message' => gp_t($lxb ? 'lx_err_index' : 'lx_error')));
			}
			gp_lxs_json(200, gp_lxs_answer($lxm));
		}
		if ($lx['mode'] === 'index' && !$lx_day) {
			$lxm = null;
			try { $lxm = gp_lxs_page($filter, $_GET, $lx); }
			catch (\Throwable $e) { $lx = array('mode' => 'fallback', 'why' => 'broken', 'error' => $e->getMessage()) + $lx; }
			if ($lxm !== null) {
				// Export CSV: the rows of this page, each read back from its original line (one pass per day file) for every column.
				if (($_GET['export'] ?? '') === 'csv') { gp_logs_export_csv(gp_lx_raw_many($lx['db'], $lxm['res']['rows'])); }
				gp_render('traffic', array('m' => $lxm, 'lx' => $lx, 'dates' => gp_logp_dates(400)));
			}
		}
		// The day (YYYYMMDD or YYYY-MM-DD), the page size, the position (pos / dir: byte offsets, so a page can be shared) and a time to jump to.
		$ldays = gp_logp_dates(400);
		$lday = preg_replace('/\D/', '', (string)($filter['date'] ?? ''));
		if (strlen($lday) !== 8) { $lday = $ldays ? $ldays[0] : date('Ymd'); }
		$filter['date'] = $lday;
		$lsize = gp_logp_size($_GET['n'] ?? ($_GET['limit'] ?? 50));
		$lopts = array();
		if (isset($_GET['first'])) { $lopts = array('pos' => 0, 'dir' => 'fwd'); }
		elseif (isset($_GET['pos']) && is_string($_GET['pos']) && ctype_digit($_GET['pos']) && strlen($_GET['pos']) <= 12) { $lopts = array('pos' => (int)$_GET['pos'], 'dir' => (($_GET['dir'] ?? '') === 'fwd') ? 'fwd' : 'back'); }
		elseif (isset($_GET['cursor']) && is_string($_GET['cursor']) && ctype_digit($_GET['cursor']) && (int)$_GET['cursor'] > 0) {       // the old link: bytes from the end
			$lf = gp_logp_find($lday);
			$lend = !$lf ? 0 : ($lf['gz'] ? gp_lx_gz_usize($lf['path']) : $lf['size']);      // a .gz day is counted: see gp_logp_find
			$lopts = array('pos' => max(0, $lend - (int)$_GET['cursor']), 'dir' => 'back');
		}
		$ljump = is_string($_GET['t'] ?? null) ? trim($_GET['t']) : '';
		if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $ljump, $jm)) {
			$jts = gp_live_parse_time(substr($lday, 0, 4) . '-' . substr($lday, 4, 2) . '-' . substr($lday, 6, 2) . 'T' . sprintf('%02d:%02d:%02d', (int)$jm[1], (int)$jm[2], isset($jm[3]) ? (int)$jm[3] : 0));
			if ($jts > 0) { $lopts = array('jump' => $jts); }
		}
		$lmctx = gp_monitor_ctx();
		$lhide = gp_monitor_apply($_GET, $lmctx['logs_default']);
		$page = gp_logp_page($filter, $lday, $lsize, $lopts, $lhide ? $lmctx : null);
		if (($_GET['export'] ?? '') === 'csv') {
			gp_logs_export_csv($page[0]);
		}
		gp_render('traffic', array(
			'filter' => $filter, 'rows' => $page[0], 'meta' => $page[1],
			'dates' => $ldays, 'size' => $lsize, 'hide' => $lhide, 'jump' => $ljump, 'jump_on' => isset($lopts['jump']),
			'pipeline' => $page[0] ? null : gp_pipeline_status(), 'lx' => $lx,
		));

	case 'live':
		// The Live requests page. Read only: the log is tailed from a byte-offset cursor, no Redis, no writes. ?poll=1 answers JSON
		// (a GET, never cached); anything else is the page. Operators and admins only (the ACL map): demo never gets here.
		if (($_GET['poll'] ?? '') === '1') {
			gp_hardening_headers();
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: no-store, no-cache, must-revalidate');
			$ans = gp_live_answer(gp_live_request_from_get($_GET));
			echo json_encode($ans, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
			exit;
		}
		gp_render('live', array('req' => gp_live_request_from_get($_GET), 'dates' => gp_log_dates(), 'pipeline' => gp_pipeline_status()));

	case 'identity':
		$identity = (string)($_GET['id'] ?? '');
		if ($gp_post && isset($_POST['label'])) {
			// Operator labelling (panel/labels.php): writes the classifier's ground-truth file; admin only (the ACL map), audit-logged.
			$lb = gp_quick_back($_POST['back'] ?? '');
			$who = is_string($_POST['identity'] ?? null) ? $_POST['identity'] : '';
			$had = gp_gt_get($who);                                   // what Undo puts back
			$lr = gp_gt_handle_post($_POST, $gp_user, $gp_ip);
			$undo = null;
			if ($lr[0] && $had !== gp_gt_get_fresh($who)) {
				$undo = gp_undo('identity', array('identity' => $who, 'label' => $had === 1 ? 'bot' : ($had === 0 ? 'human' : 'clear'))
					+ (is_string($_POST['back'] ?? null) && strlen($_POST['back']) <= 300 ? array('back' => $_POST['back']) : array()));
			}
			gp_flash($lr[0] ? 'ok' : 'error', gp_t($lr[1]) . ($lr[2] !== '' ? ': ' . $lr[2] : ''), $lb !== null && $lb[2] !== '' ? $lb[2] : 'identity-label', $undo);
			if ($lb !== null) { gp_redirect($lb[0], $lb[1], $lb[2]); }
			gp_redirect('identity', array('id' => (string)($_POST['identity'] ?? '')));
		}
		if ($gp_post && isset($_POST['override'])) {
			gp_handle_override_post($gp_user, $gp_ip);
			gp_redirect('identity', array('id' => $identity));
		}
		$idfilter = gp_filter_parse($_GET, array('act' => 'choice', 'path' => 'text'));
		$idfound = $identity !== '' ? gp_identity_search($identity, 60, $idfilter) : array(array(), array());
		gp_render('identity', array(
			'filter'   => $idfilter,
			'identity' => $identity,
			'verdicts' => $identity !== '' ? gp_identity_verdicts($identity) : array(),
			'rows'     => $idfound[0],
			'id_days'  => $idfound[1],            // which days were searched, and how far (gp_identity_search)
			// The allow-list overlap of a deny override reads the logs (the addresses a device was seen on): only when asked for (?shadow=1).
			'shadow'   => ($identity !== '' && ($_GET['shadow'] ?? '') === '1') ? gp_iplists_deny_shadow(array($identity)) : array(),
			'shadow_ran' => (($_GET['shadow'] ?? '') === '1'),
			'redis_up' => gp_redis_up(),
		));

	case 'overrides':
		// The "Block / allow" menu (panel/quickmenu.php): the menu alone for the script (part=1), or as a page. An action answers with the menu
		// and its message, so the result is where the button was pressed.
		$qact = $gp_post ? (isset($_POST['menu']) ? $_POST['identity'] ?? '' : null) : ($_GET['act'] ?? null);
		if (is_string($qact) && gp_acl_allows($gp_role, 'overrides', 'POST')) {
			$qsrc = $gp_post ? $_POST : $_GET;
			$qback = is_string($qsrc['back'] ?? null) && gp_quick_back($qsrc['back']) !== null ? $qsrc['back'] : '';
			$qid = gp_identity_canon(trim($qact));
			$qdid = $gp_post ? gp_quick_do($_POST, $gp_user, $gp_ip) : array('msgs' => array(), 'open' => '');
			$qhtml = strlen($qid) <= 128 && preg_match('/^[A-Za-z0-9._:-]+$/', $qid) ? gp_quick_actions_html($qid, $qback, $gp_role, $qdid + array('user' => $gp_user)) : '';
			if ($qhtml !== '' && ($qsrc['part'] ?? '') === '1') {
				gp_hardening_headers();
				header('Content-Type: text/html; charset=utf-8');
				echo $qhtml;
				exit;
			}
			if ($qhtml !== '') { gp_render('quickmenu', array('menu' => $qhtml, 'back' => $qback)); }
			gp_flash('error', gp_t('ovr_err_identity'));
			gp_redirect('overrides');
		}
		if ($gp_post) {
			// A quick action returns to the page it was pressed on (Logs, Identity, Live), its message to the log row it was pressed on.
			$qb = (($_POST['from'] ?? '') === 'quick') ? gp_quick_back($_POST['back'] ?? '') : null;
			if ($qb !== null && $qb[2] !== '') { $gp_section = $qb[2]; }
			$okeep = gp_handle_override_post($gp_user, $gp_ip);
			if ($qb !== null) { gp_redirect($qb[0], $qb[1], $qb[2]); }
			// A refused add keeps what was typed in the form (ui-audit F-10): the page reads it back from ?new=.
			gp_redirect('overrides', $okeep !== null && $okeep !== '' ? array('new' => $okeep) : array());
		}
		$ofilter = gp_filter_parse($_GET, array('kind' => 'choice', 'identity' => 'ident'));
		$onew = is_string($_GET['new'] ?? null) ? substr(trim($_GET['new']), 0, 128) : '';
		gp_render('overrides', array(
			'new_identity' => preg_match('/^[A-Za-z0-9._:-]*$/', $onew) ? $onew : '',
			'new_typed' => preg_match('//u', $onew) ? $onew : '',
			'new_ctype' => is_string($_GET['ctype'] ?? null) ? $_GET['ctype'] : '',
			'filter'   => $ofilter,
			'items'    => $oitems = gp_overrides_list(200, $ofilter, $ometa),
			// The deny-shadow warning is about every deny decision, whatever the filter shows.
			'items_all' => $oall = ($ofilter ? gp_overrides_list() : $oitems),
			'list_meta' => $ometa,
			'shadow'   => gp_iplists_deny_shadow(array_values(array_map(function ($i) { return $i['identity']; }, array_filter($oall, function ($i) { return $i['kind'] === 'deny'; })))),
			'redis_up' => gp_redis_up(),
		));

	case 'rules':
		$rcfg = gp_cfg();
		$draft = null;
		$errors = array();
		$details = array();
		$warnings = array();
		$impact = null;
		$catch = null;                                  // "What this rule would catch" (2026.11.46): 7 days, on demand only
		$ua_flow = !empty($_POST['ua_token']);          // the form came from "Block / Challenge this User-Agent" (panel/uarule.php)
		$ua_preview = null;
		$ua_none = false;
		if ($gp_post && isset($_POST['do']) && $_POST['do'] === 'state') {
			// On / Test / Off from the table, with Undo in the message.
			$rid = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
			list($ok, $msg, $from, $mode, $rname) = gp_rules_set_state($rid, is_string($_POST['state'] ?? null) ? $_POST['state'] : '',
				is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '', !empty($_POST['ack']), $gp_user, $gp_ip);
			if (!$ok && $msg === 'rule_state_danger') {
				gp_flash('warn', sprintf(gp_t($msg), $rname), 'rule-editor');
				gp_redirect('rules', array('edit' => $rid, 'impact' => '1'), 'rule-editor');
			}
			if (!$ok) { gp_flash('error', gp_t($msg), 'rules-list'); gp_redirect('rules'); }
			if ($msg !== '') {
				gp_flash('ok', sprintf(gp_t($msg), $rname), 'rules-list',
					gp_undo('rules', array('do' => 'state', 'id' => $rid, 'state' => $from, 'mode' => $mode, 'ack' => '1')));
			}
			gp_redirect('rules');
		}
		if ($gp_post && isset($_POST['do']) && is_string($_POST['do'])) {
			$res = gp_rules_action($_POST['do'], $_POST, $gp_user, $gp_ip, $rcfg);
			if ($res['ok']) {
				gp_flash('ok', gp_t($res['msg']), $res['msg'] === 'rule_saved' || $_POST['do'] === 'save' ? 'rules-list' : null);
				// Reordering from the editor keeps the editor open.
				gp_redirect('rules', $_POST['do'] === 'move' && is_string($_GET['edit'] ?? null) ? array('edit' => $_GET['edit']) : array());
			}
			gp_flash(in_array($res['msg'], array('rule_warnings', 'rule_preview'), true) ? 'warn' : 'error', gp_t($res['msg']));
			$draft = $res['draft'];
			$errors = $res['errors'];
			$details = $res['details'];
			$warnings = $res['warnings'];
			$impact = $res['impact'];
			if ($_POST['do'] === 'preview' && !$ua_flow && is_array($draft) && empty($errors)) { $catch = gp_rules_catch($draft); }
		}
		$rstate = gp_rules_state();
		if ($draft === null && isset($_GET['edit']) && is_string($_GET['edit'])) {
			foreach ($rstate['rules'] as $r) { if ($r['id'] === $_GET['edit']) { $draft = $r; } }
		}
		if ($draft === null && isset($_GET['new'])) {
			if (isset($_GET['uaft']) && is_string($_GET['uaft'])) {
				// "Block / Challenge this User-Agent" from the request details: a token chosen from the UA, "contains", Monitor mode.
				$ua_flow = true;
				$tok = gp_ua_token_suggest(substr($_GET['uaft'], 0, 300));
				$ua_none = ($tok === '');
				$draft = gp_rule_from_ua_token($tok, ($_GET['uact'] ?? '') === 'challenge' ? 'challenge' : 'block');
			} elseif (is_string($_GET['ctg'] ?? null) && ($ctd = gp_ct_rule_draft($_GET['ctg'], is_string($_GET['ctype'] ?? null) ? $_GET['ctype'] : '', $rstate['rules'])) !== null) {
				$draft = $ctd;                                  // "Give it another CAPTCHA" for a group (panel/captypes.php)
			} else {
				// "Quick block" from a log row passes the UA: a monitor-mode rule pre-filled from it.
				$draft = isset($_GET['qua']) && is_string($_GET['qua']) ? gp_rule_from_ua(substr($_GET['qua'], 0, 300)) : gp_rule_blank();
			}
		}
		if ($ua_flow && $draft !== null && is_array($draft['ua'] ?? null) && !empty($draft['ua']['values']) && (($gp_post && ($_POST['do'] ?? '') === 'preview') || ($_GET['uapv'] ?? '') === '1')) {
			$ua_preview = gp_ua_preview((string)$draft['ua']['values'][0]);
		}
		// Opening the form does NOT scan the logs any more (a 4 MiB read on a plain GET): the form has a button that adds ?impact=1.
		if ($impact === null && $draft !== null && !$gp_post && ($_GET['impact'] ?? '') === '1') {
			$pv = gv_rule_validate(array_merge($draft, array('id' => $draft['id'] === '' ? 'r-preview' : $draft['id'], 'name' => $draft['name'] === '' ? 'preview' : $draft['name'])), false);
			if ($pv[0]) { $impact = gp_rules_impact($pv[1]); $catch = gp_rules_catch($pv[1]); }
		}
		$rfilter = gp_rules_filter_from_request($_GET);
		$rnow = time();
		$rvisible = array();
		foreach ($rstate['rules'] as $r) { if (gp_rules_filter_match($r, $rfilter, $rnow)) { $rvisible[] = $r; } }
		$test_in = array('ua' => is_string($_GET['test_ua'] ?? null) ? substr($_GET['test_ua'], 0, 500) : '',
			'path' => is_string($_GET['test_path'] ?? null) ? substr($_GET['test_path'], 0, 300) : '',
			'verified' => !empty($_GET['test_verified']),
			'ip' => is_string($_GET['test_ip'] ?? null) ? substr($_GET['test_ip'], 0, 45) : '');
		$rtest = (($_GET['test'] ?? '') === '1')
			? gp_rules_test($rstate['rules'], $test_in['ua'], $test_in['path'], $test_in['verified'], $rcfg, $rnow, $test_in['ip']) : null;
		gp_render('rules', array(
			'state' => $rstate, 'all' => $rstate['rules'], 'visible' => $rvisible, 'filter' => $rfilter,
			'draft' => $draft, 'errors' => $errors, 'details' => $details, 'warnings' => $warnings, 'impact' => $impact, 'catch' => $catch,
			'ua_flow' => $ua_flow, 'ua_preview' => $ua_preview, 'ua_none' => $ua_none,
			'test' => $rtest, 'test_in' => $test_in, 'snapshot' => gp_snapshot(), 'ready_ev' => $ready_ev = gp_ready_evidence(gp_lx_state()),
			'derived_at' => gp_derived_at(null, $ready_ev),
		));

	case 'geo':
		$gcfg = gp_cfg();
		if ($gp_post && isset($_POST['do']) && is_string($_POST['do'])) {
			$do = $_POST['do'];
			$r = array(false, 'err_generic', '');
			if ($do === 'upload') { $r = gp_geo_upload(isset($_FILES['source']) && is_array($_FILES['source']) ? $_FILES['source'] : array(), $gp_user, $gp_ip); }
			elseif ($do === 'compile') { $r = gp_geo_compile($gp_user); }
			elseif ($do === 'delete') { $r = gp_geo_delete_source(is_string($_POST['name'] ?? null) ? $_POST['name'] : '', $gp_user, $gp_ip); }
			elseif ($do === 'rollback') { $r = gp_geo_rollback(($_POST['kind'] ?? '') === 'asn' ? 'asn' : 'country', $gp_user, $gp_ip); }
			gp_flash($r[0] ? 'ok' : 'error', gp_t($r[1]) . ($r[2] !== '' ? ': ' . $r[2] : '') . ($do === 'upload' && $r[0] ? '. ' . gp_t('geo_up_next') : ''));
			gp_redirect('geo');
		}
		// A body larger than post_max_size arrives with no POST data at all (so no CSRF
		// token): tell the operator why instead of showing a bare "invalid token".
		if ($gp_body_overflow) {
			gp_flash('error', gp_t('geo_up_toobig'));
		}
		$gstate = gp_rules_state();
		$gtest_in = array('ip' => is_string($_GET['ip'] ?? null) ? substr($_GET['ip'], 0, 45) : '',
			'ua' => is_string($_GET['ua'] ?? null) ? substr($_GET['ua'], 0, 500) : '',
			'path' => is_string($_GET['path'] ?? null) ? substr($_GET['path'], 0, 300) : '',
			'verified' => !empty($_GET['verified']));
		$gstatus = gp_geo_status();
		$gfilter = gp_filter_parse($_GET, array('name' => 'text', 'use' => 'choice'));
		$gstatus['sources_all'] = count($gstatus['sources']);
		$gstatus['sources'] = gp_geo_filter_sources($gstatus['sources'], $gfilter);
		gp_render('geo', array(
			'filter' => $gfilter,
			'status' => $gstatus, 'cfg' => $gcfg, 'geo_rules' => gp_geo_rules_need($gstate['rules']),
			'test_in' => $gtest_in,
			'test' => (($_GET['test'] ?? '') === '1')
				? gp_geo_test($gtest_in['ip'], $gtest_in['ua'], $gtest_in['path'], $gtest_in['verified'], $gstate['rules'], $gcfg, time()) : null,
			'test_ran' => (($_GET['test'] ?? '') === '1'),
			'jobs' => array_slice(array_values(array_filter(gp_job_list(30), function ($j) { return ($j['type'] ?? '') === 'geo_compile'; })), 0, 5),
		));

	case 'iplists':
		if ($gp_post && isset($_POST['do']) && is_string($_POST['do'])) {
			$do = $_POST['do'];
			$r = array(false, 'err_generic', '');
			if (strncmp($do, 'feed_', 5) === 0) {
				// IP range feeds (panel/feeds.php). Fetching is a network call: allow it a minute.
				@set_time_limit(90);
				$fid = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
				if ($do === 'feed_save') {
					$fsv = gp_feed_save($_POST, $gp_user, $gp_ip);
					if ($fsv['ok']) { gp_flash('ok', gp_t($fsv['msg']) . ($fsv['detail'] !== '' ? ': ' . $fsv['detail'] : ''), 'feeds-list'); gp_redirect('iplists'); }
					gp_flash('error', gp_t($fsv['msg']));
					$feed_save = $fsv;
				} else {
					if ($do === 'feed_delete') { $r = gp_feed_delete($fid, $gp_user, $gp_ip); $r[0] && ($sec_override = 'feeds-list'); }
					elseif ($do === 'feed_accept_cap') { $r = gp_feed_accept_cap($fid, $gp_user, $gp_ip); }
					elseif ($do === 'feed_discard_hold') { $r = gp_feed_discard_hold($fid, $gp_user, $gp_ip); }
					elseif ($do === 'feed_manual') { $r = gp_feed_manual($fid, $_POST['text'] ?? '', isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : null, $gp_user, $gp_ip); }
					elseif ($do === 'feed_update' || $do === 'feed_accept_hold') {
						$sr = gp_feed_sync($fid, $gp_user, $gp_ip, $do === 'feed_accept_hold' ? array('accept_hold' => true) : array());
						if ($sr['ok']) {
							$r = array(true, $sr['status'] === 'held' ? 'feed_upd_held' : ($sr['status'] === 'nochange' ? 'feed_upd_nochange' : 'feed_upd_applied'),
								sprintf(gp_t('feed_diff_line'), gp_num($sr['added']), gp_num($sr['removed']), gp_num($sr['unchanged'])));
						} else { $r = array(false, 'feed_upd_failed', gp_feed_error_text($sr['error'] . ($sr['detail'] !== '' ? ': ' . $sr['detail'] : ''))); }
					}
					gp_flash($r[0] ? ($r[1] === 'feed_upd_held' ? 'warn' : 'ok') : 'error', gp_t($r[1]) . ($r[2] !== '' ? ': ' . $r[2] : ''), isset($sec_override) ? $sec_override : null);
					gp_redirect('iplists');
				}
			} elseif ($do === 'entry_add' || $do === 'entry_remove') {
				// One entry of a list, from the Entries tab (admin only like every POST of this page).
				$eid_post = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
				$r = gp_iplists_entry($do, $eid_post, $_POST['entry'] ?? '', $gp_user, $gp_ip);
				gp_flash($r[0] ? 'ok' : 'error', gp_t($r[1]) . ($r[2] !== '' ? ': ' . $r[2] : ''), 'ipl-entries');
				// A refused "Add entry" shows the Entries tab again with the typed entry in the box (ui-audit F-16); nothing was written.
				if ($r[0] || $do !== 'entry_add') { gp_redirect('iplists', array('list' => $eid_post)); }
				$entry_keep = array($eid_post, substr(trim(is_string($_POST['entry'] ?? null) ? $_POST['entry'] : ''), 0, 100));
			} elseif ($do === 'save' || $do === 'preview') {
				$sv = gp_iplists_save($_POST, isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : null, $gp_user, $gp_ip);
				if ($sv['ok']) { gp_flash('ok', gp_t($sv['msg']) . ($sv['detail'] !== '' ? ': ' . $sv['detail'] : ''), 'ipl-lists'); gp_redirect('iplists'); }
				gp_flash($sv['msg'] === 'ipl_confirm' ? 'warn' : ($sv['msg'] === 'ipl_preview' ? 'ok' : 'error'), gp_t($sv['msg']) . ($sv['detail'] !== '' ? ': ' . $sv['detail'] : ''));
				$ipl_save = $sv;
			} else {
				if ($do === 'delete') { $r = gp_iplists_delete(is_string($_POST['id'] ?? null) ? $_POST['id'] : '', $gp_user, $gp_ip); }
				elseif ($do === 'set') {
					// On / Test / Off from the table, with Undo in the message (as on Rules).
					$before = gp_ipl_find(gp_iplists_state()['lists'], is_string($_POST['id'] ?? null) ? $_POST['id'] : '');
					$r = gp_iplists_set($_POST, $gp_user, $gp_ip);
					$after = $before !== null ? gp_ipl_find(gp_iplists_state()['lists'], $before['id']) : null;
					if ($r[0] && $after !== null && ($after['enabled'] !== $before['enabled'] || $after['mode'] !== $before['mode'])) {
						$now_is = !$after['enabled'] ? 'off' : ($after['mode'] === 'enforce' ? 'on' : 'test');
						gp_flash('ok', sprintf(gp_t('ipl_state_' . $now_is), (string)($after['name'] !== '' ? $after['name'] : $after['id'])) . ($r[2] !== '' ? ' ' . $r[2] : ''), null,
							gp_undo('iplists', array('do' => 'set', 'id' => $before['id'], 'enabled' => $before['enabled'] ? '1' : '0', 'mode' => $before['mode'])));
						gp_redirect('iplists');
					}
				}
				elseif ($do === 'compile') {
					$r = gp_iplists_compile_auto($gp_user, !empty($_POST['job']));
					gp_ipl_audit($gp_user, $gp_ip, 'compile', null, array('ok' => $r[0], 'result' => $r[1], 'job' => !empty($_POST['job'])));
				}
				elseif ($do === 'rollback') { $r = gp_iplists_rollback(($_POST['type'] ?? '') === 'block' ? 'block' : 'allow', $gp_user, $gp_ip); }
				gp_flash($r[0] ? 'ok' : 'error', gp_t($r[1]) . ($r[2] !== '' ? ': ' . $r[2] : ''));
				gp_redirect('iplists');
			}
		}
		if (($_GET['export'] ?? '') !== '' && is_string($_GET['export'])) {
			$ex = gp_iplists_export($_GET['export']);
			if ($ex[0] === null) { gp_flash('error', gp_t('ipl_not_found')); gp_redirect('iplists'); }
			gp_hardening_headers();
			header('Content-Type: text/plain; charset=utf-8');
			header('Content-Disposition: attachment; filename="' . $ex[0]['id'] . '.txt"');
			echo $ex[1];
			exit;
		}
		// A body larger than post_max_size arrives with no POST data at all (so no CSRF token).
		if ($gp_body_overflow) {
			gp_flash('error', gp_t('ipl_up_toobig'));
		}
		$istate = gp_iplists_state();
		$istatus = gp_iplists_status();
		// "New block list" is ?new=1&type=block: there type says what to create, it is not a filter of the table behind the editor.
		$ifilter = gp_filter_parse(isset($_GET['new']) ? array_diff_key($_GET, array('type' => 1, 'type_op' => 1)) : $_GET, gp_iplists_filter_spec());
		$irows = gp_iplists_rows($istate['lists'], $istatus, gp_snapshot());
		$iedit = null;
		if (isset($ipl_save)) { $iedit = $ipl_save['draft']; }
		elseif (isset($_GET['edit']) && is_string($_GET['edit'])) {
			// The editor opens with the list's current entries in the box (one per line, with their expiry), unless the list is too big for a box.
			$iedit = gp_ipl_find($istate['lists'], $_GET['edit']);
			if ($iedit) { $iedit['base_version'] = gp_ipl_version($iedit); }
			if ($iedit) { $et = gp_ipl_editor_text($iedit['id'], gp_ipl_editor_lines()); $iedit['text'] = (string)$et[0]; $iedit['text_big'] = $et[0] === null; $iedit['text_lines'] = $et[1];
				// The box holds the whole list, so it opens in Replace all: a line deleted from the box is removed (after the preview and
				// Confirm). In Add these a deleted line was simply not added again, and the entry stayed. A list too big to show, or an
				// empty one, opens with an empty box in Add these.
				$iedit['edit_mode'] = ($iedit['text_big'] || $iedit['text'] === '') ? 'add' : 'replace'; }
		}
		elseif (isset($_GET['new'])) { $iedit = array('id' => '', 'name' => '', 'type' => (($_GET['type'] ?? '') === 'allow' ? 'allow' : 'block'), 'mode' => 'monitor', 'enabled' => true, 'force' => false, 'note' => '', 'text' => ''); }
		$eid = isset($entry_keep) ? $entry_keep[0] : (isset($_GET['list']) && is_string($_GET['list']) ? $_GET['list'] : '');
		$efilter = gp_filter_parse($_GET, array('entry' => 'text', 'family' => 'choice'));
		$itest_ip = is_string($_GET['ip'] ?? null) ? substr($_GET['ip'], 0, 45) : '';
		$feed_draft = null;
		if (isset($feed_save)) { $feed_draft = $feed_save['draft']; }
		elseif (isset($_GET['edit_feed']) && is_string($_GET['edit_feed'])) { $feed_draft = gp_feed_find(gp_feeds_state()['feeds'], $_GET['edit_feed']); }
		elseif (isset($_GET['new_feed'])) {
			$feed_draft = gp_feed_blank();
			$pre = gp_feed_presets();
			if (is_string($_GET['preset'] ?? null) && isset($pre[$_GET['preset']])) { $feed_draft = array_merge($feed_draft, $pre[$_GET['preset']]); }
		}
		// The never-check list (three settings), shown on this page to whoever may open Settings.
		$inever = null;
		if (gp_acl_allows($gp_role, 'settings', 'GET')) {
			$ncfg = gp_effective_config();
			$inever = array('text' => array());
			foreach (array('exempt_paths', 'exempt_params', 'exempt_params_paths') as $nk) { $inever['text'][$nk] = gp_settings_field_text($nk, gp_effective_value($ncfg, $nk)); }
			$inever['paths'] = gp_lines_to_list($inever['text']['exempt_paths']);
			$inever['params'] = gp_lines_to_list($inever['text']['exempt_params']);
		}
		gp_render('iplists', array(
			'never' => $inever,
			'feeds_state' => gp_feeds_state(), 'feed_edit' => $feed_draft, 'feed_save' => isset($feed_save) ? $feed_save : null,
			'state' => $istate, 'status' => $istatus, 'all' => $irows, 'visible' => gp_iplists_filter_rows($irows, $ifilter), 'filter' => $ifilter,
			'edit' => $iedit, 'save' => isset($ipl_save) ? $ipl_save : null, 'entry_keep' => isset($entry_keep) ? $entry_keep[1] : null,
			'warnings' => gp_iplists_warnings_cached($istate['lists']),
			'pending' => gp_iplists_pending($istate, $istatus), 'health' => gp_iplists_health(),
			'eid' => $eid, 'efilter' => $efilter, 'entries' => $eid !== '' ? gp_iplists_entries($eid, $efilter) : array(array(), 0, 0, 0),
			'test_ip' => $itest_ip, 'test' => (($_GET['test'] ?? '') === '1') ? gp_iplists_test($itest_ip) : null, 'test_ran' => (($_GET['test'] ?? '') === '1'),
			'limit' => gp_geo_upload_limit(), 'jobs' => array_slice(array_values(array_filter(gp_job_list(30), function ($j) { return ($j['type'] ?? '') === 'iplist_compile'; })), 0, 5),
			'prev' => array('allow' => is_file(gv_iplist_file('allow') . '.prev'), 'block' => is_file(gv_iplist_file('block') . '.prev')),
		));

	case 'captcha_preview':
		// A sample CAPTCHA image for the Settings page, drawn with the values typed in the form (query string) over the
		// saved ones. Logged-in operators only (the session check above); nothing is saved and no answer is shown.
		$cv = gp_cfg();
		$pq = array();
		if (isset($_GET['level']) && is_string($_GET['level']) && ctype_digit($_GET['level'])) { $pq['level'] = (int)$_GET['level']; }
		if (isset($_GET['length']) && is_string($_GET['length']) && ctype_digit($_GET['length'])) { $pq['length'] = (int)$_GET['length']; }
		foreach (array('charset', 'warp', 'noise', 'overlap') as $pk) { if (isset($_GET[$pk]) && is_string($_GET[$pk])) { $pq[$pk] = $_GET[$pk]; } }
		$pp = gv_captcha_params(array('captcha' => array_merge($cv['captcha'], $pq)));
		$png = gv_captcha_available() ? gv_captcha_image(gv_captcha_answer($pp['length'], $pp['charset']), $pp) : '';
		gp_hardening_headers();
		if ($png === '') { http_response_code(204); exit; }
		header('Content-Type: image/png');
		header('Content-Length: ' . strlen($png));
		echo $png;
		exit;

	case 'captcha_try':
		// "Try it": real strong-mode puzzles for an administrator (panel/captchatry.php). Post-redirect-get, so a reload draws a
		// new puzzle and records nothing twice.
		$tcfg = gp_cfg();
		$tua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
		// 2026.12.39: one type by name. An outside service is shown on a page of its own, whose policy allows only that service.
		$ttype = $gp_post ? $_POST['type'] ?? '' : $_GET['type'] ?? '';
		$ttype = is_string($ttype) && isset(gv_ct_codes()[$ttype]) ? $ttype : '';
		if (gv_ct_is_ext($ttype)) {
			$gp_section = 'ct-' . $ttype;
			if ($gp_post) {
				$tr = gp_ct_try_check($ttype, is_string($_POST['nonce'] ?? null) ? $_POST['nonce'] : '', $_POST['answer'] ?? null, $tua, $gp_user, $gp_ip);
				gp_hardening_headers();
				// Refused: the reply of the service goes to this page only, in the body of this answer. No cookie, no log.
				if (isset($tr[2])) {
					header('Content-Type: application/json; charset=utf-8');
					echo gv_strong_json(array('msg' => $tr[1], 'reply' => $tr[2], 'hint' => $tr[3]));
					exit;
				}
				gp_flash($tr[0] ? 'ok' : 'error', $tr[1]);
				gp_flash_save_to_cookie();
				http_response_code(204);
				exit;
			}
			$tk = gv_ct_keys_read()[$ttype] ?? null;
			if ($tk === null || $tk['secret'] === '') { gp_flash('error', gp_t('ct_err_nokeys')); gp_redirect('captcha'); }
			list($tcsp, $thtml) = gp_ct_try_page($ttype, $tk, $tua, gp_csrf_token());
			gp_send_headers();
			header('Content-Security-Policy: ' . $tcsp);
			header('Referrer-Policy: strict-origin-when-cross-origin');          // the service checks the site by it
			echo $thtml;
			exit;
		}
		if ($ttype !== '') { $tcfg = gv_ct_cfg($tcfg, $ttype); }
		$tback = $ttype !== '' ? array('type' => $ttype) : array();
		if ($ttype === 'classic') {
			if ($gp_post) {
				$tn = is_string($_POST['nonce'] ?? null) ? $_POST['nonce'] : '';
				$ts = gv_captcha_nonce_state($tn, gp_try_secret($tcfg), $tua, '');
				$res = $ts === 'exp' ? 'expired' : ($ts !== 'ok' ? 'bad' : (gv_captcha_answer_ok($tn, gp_try_secret($tcfg), is_string($_POST['answer'] ?? null) ? $_POST['answer'] : '') ? 'ok' : 'wrong'));
				gp_flash($res === 'ok' ? 'ok' : 'error', gp_t('try_res_' . $res));
				gp_redirect('captcha_try', $tback);
			}
			$cp = gv_captcha_params($tcfg);
			$ca = gv_captcha_answer($cp['length'], $cp['charset']);
			gp_render('captcha_try', array('classic' => gv_captcha_available() ? array(gv_captcha_nonce_make(gp_try_secret($tcfg), $tua, '', 0, $cp['time'], $ca), 'data:image/png;base64,' . base64_encode(gv_captcha_image($ca, $cp))) : null, 'try_type' => 'classic'));
		}
		if ($gp_post) {
			if (!empty($_POST['clear'])) {
				gp_try_clear();
			} else {
				$res = gp_try_check($tcfg, $tua, is_string($_POST['nonce'] ?? null) ? $_POST['nonce'] : '', is_string($_POST['answer'] ?? null) ? $_POST['answer'] : '');
				gp_flash($res === 'ok' ? 'ok' : 'error', gp_t('try_res_' . $res));
			}
			gp_redirect('captcha_try', $tback);
		}
		$tries = gp_try_list();
		gp_render('captcha_try', array('shapes' => gp_try_shapes_read(), 'pz' => gp_try_puzzle($tcfg, $tua), 't' => gv_strong_strings($tcfg['strings']), 'tries' => $tries, 'stats' => gp_try_stats($tries),
			'type' => $tcfg['captcha']['type'], 'mode' => $tcfg['captcha']['mode'], 'try_type' => $ttype));

	case 'captcha':
		// CAPTCHA types (2026.12.39, panel/captypes.php).
		if ($gp_post) {
			$cdo = is_string($_POST['do'] ?? null) ? $_POST['do'] : '';
			// "Tried the CAPTCHA and could not solve it": the button of one row (2026.12.46, panel/captchastuck.php).
			if ($cdo === 'stuck') {
				$cr = gp_cs_do(is_string($_POST['id'] ?? null) ? $_POST['id'] : '', is_string($_POST['what'] ?? null) ? $_POST['what'] : '', $gp_user, $gp_ip);
				gp_flash($cr[0] ? 'ok' : 'error', $cr[1], 'ct-stuck', $cr[2]);
				gp_redirect('captcha');
			}
			$ctype = is_string($_POST['type'] ?? null) && in_array($_POST['type'], gp_ct_ext(), true) ? $_POST['type'] : '';
			if ($cdo === 'keys') { $cr = gp_ct_keys_save($ctype, $_POST, $gp_user, $gp_ip); }
			elseif ($cdo === 'keys_remove') { $cr = gp_ct_keys_remove($ctype, $gp_user, $gp_ip); }
			else { $cr = gp_ct_save($_POST, $gp_user, $gp_ip); $ctype = ''; }
			gp_flash($cr[0] ? 'ok' : 'error', $cr[1], $ctype !== '' ? 'ct-' . $ctype : 'captcha');
			gp_redirect('captcha', $ctype !== '' ? array('open' => $ctype) : array());
		}
		$crules = gp_rules_state()['rules'];
		gp_render('captcha', array('st' => gp_ct_state(), 'counted' => gp_ct_counted(), 'apps' => gp_ac_counted(), 'stuck' => gp_cs_counted(), 'trouble' => gp_ct_trouble(), 'unusable' => gp_ct_unusable($crules), 'rules' => $crules,
			'open' => is_string($_GET['open'] ?? null) ? $_GET['open'] : ''));

	case 'captcha_reach':
		if ($gp_post) {
			if (($_POST['do'] ?? '') === 'server') {
				$cr = array();
				foreach (gp_ct_ext() as $ct) { $x = gp_ct_reach_server($ct); $cr[$ct] = array($x['ok'], $x['ms']); if (!$x['ok']) { gp_flash('error', sprintf(gp_t('ct_r_server_no'), gp_ct_label($ct), $x['why']), 'captcha-reach'); } }
				gp_ct_reach_add('server', $cr, '');
				gp_redirect('captcha_reach');
			}
			$cr = json_decode(is_string($_POST['res'] ?? null) ? substr($_POST['res'], 0, 2000) : '', true);
			gp_hardening_headers();
			http_response_code(is_array($cr) && gp_ct_reach_add('browser', $cr, $gp_ip) ? 204 : 400);
			exit;
		}
		if (is_string($_GET['frame'] ?? null)) {
			$fr = gp_ct_reach_frame($_GET['frame']);
			gp_send_headers();
			if ($fr === null) { http_response_code(404); exit; }
			header('X-Frame-Options: SAMEORIGIN');
			header('Referrer-Policy: strict-origin-when-cross-origin');
			header('Content-Security-Policy: ' . $fr[0]);
			echo $fr[1];
			exit;
		}
		$casn = (int)gv_geo_asn($gp_ip, true);
		gp_render('captcha_reach', array('list' => gp_ct_reach_list(), 'net' => $casn > 0 ? gp_net_name($casn) . ' (' . $gp_ip . ')' : $gp_ip));

	case 'replay':
		$params = gp_replay_params_from_request();
		$result = null;
		if ($gp_post && ($_POST['action'] ?? '') === 'apply') {
			$save = gp_config_save(gp_replay_overlay_from_params($params), $gp_user, $gp_ip);
			gp_flash($save['ok'] ? 'ok' : 'error',
				$save['ok'] ? gp_t('rep_applied') : gp_t('set_invalid'), 'replay-actions');
		}
		if ($gp_post && ($_POST['action'] ?? '') === 'full') {
			$job = gp_job_enqueue('replay_full',
				array('days' => $params['days'], 'set' => gp_replay_overlay_from_params($params)),
				$gp_user);
			gp_flash($job['ok'] ? 'ok' : 'error',
				$job['ok'] ? gp_t('job_enqueued') : gp_t('job_needs_redis'), 'replay-actions');
		}
		if ($gp_post) {
			// Post-redirect-get (ui-audit F-9): the result page is a GET with the same values, so a reload never applies or queues twice.
			gp_redirect('replay', gp_replay_query($params));
		}
		if (($_GET['run'] ?? '') === '1') {
			$result = gp_replay_run($params);
		}
		gp_render('replay', array('params' => $params, 'result' => $result,
			'cfg' => gp_cfg(), 'dates' => gp_log_dates()));

	case 'models':
		$confirm_clf = false;
		if ($gp_post) {
			$type = (string)($_POST['job'] ?? '');
			$job_params = array('days' => 7);
			if ($type === 'promote_clf') {
				// A classifier is promoted only after the operator has seen what it would have done over the last 7 days
				// (2026.11.44): the first press shows the Replay summary; the confirmation carries the time of that summary,
				// and the worker refuses it when the candidate was retrained since.
				$gate = gp_clf_promotion(gp_model_status());
				if (($_POST['confirm'] ?? '') !== '1') {
					gp_render('models', array('models' => gp_model_status(), 'clf_labels' => gp_clf_labels(), 'confirm_clf' => true));
				}
				if (!$gate['ok'] || (string)($_POST['replay_at'] ?? '') !== $gate['replay_at']) {
					gp_flash('error', $gate['ok'] ? gp_t('mdl_confirm_stale') : $gate['reason']);
					gp_redirect('models');
				}
				$job_params['replay_at'] = $gate['replay_at'];
			}
			$job = gp_job_enqueue($type, $job_params, $gp_user);
			gp_flash($job['ok'] ? 'ok' : 'error',
				$job['ok'] ? gp_t('job_enqueued') : ($job['error'] ?? gp_t('err_generic')));
			gp_redirect('models');
		}
		gp_render('models', array('models' => gp_model_status(), 'clf_labels' => gp_clf_labels(), 'confirm_clf' => $confirm_clf));

	case 'settings':
		// Only the fields changed on this page are saved; a changed field that also changed elsewhere since the page was opened
		// is refused by name and keeps what was typed (gp_settings_read_post, 2026.11.49).
		$set_errors = array();
		$set_conflicts = array();
		$set_posted = null;
		if ($gp_post && ($_POST['action'] ?? '') === 'save') {
			$form = gp_settings_read_post($_POST);
			$set_conflicts = $form['conflicts'];
			foreach ($form['bad_lines'] as $k => $bad) { $set_errors[$k] = array('bad_lines', gp_settings_bad_lines_text($bad)); }
			// An emptied number field was ignored without a word (ui-audit F-15): it is refused by name now.
			foreach ($form['emptied'] as $k) { $set_errors[$k] = 'empty_number'; }
			if ($set_errors) {
				// Nothing is written while a box could not be read; the other changed values are checked too, so every error shows at once.
				$save = array('ok' => false, 'errors' => array(), 'applied' => array());
				foreach (gp_overlay_diff(array_diff_key($form['values'], $set_conflicts)) as $chg) {
					$chk = gp_overlay_validate($chg['key'], $chg['new']);
					if (!$chk[0]) { $set_errors[$chg['key']] = $chk[1]; }
				}
			} elseif (!array_filter(gp_overlay_diff($set_new = array_diff_key($form['values'], $set_conflicts)), function ($chg) { return !gp_overlay_validate($chg['key'], $chg['new'])[0]; })
				&& ($set_open = implode(',', gp_bots_opened(gv_overlay_apply(gp_effective_config(), $set_new)))) !== '' && ($_POST['bots_sure'] ?? '') !== $set_open) {
				// 2026.12.40: a known bot nothing verifies is a free pass for whoever writes its name. Said before saving (after any real error); Save again saves it.
				$save = array('ok' => false, 'errors' => array(), 'applied' => array());
				$set_errors['known_bots'] = array('bots_unverified', gp_bots_words(explode(',', $set_open)));
			} else {
				$save = gp_config_save(array_diff_key($form['values'], $set_conflicts), $gp_user, $gp_ip);
				$set_errors = $save['errors'];
			}
			if ($save['ok'] && !$set_conflicts) {
				// The never-check list is also edited on the IP lists page (from=iplists): the save is the same, the reader goes back there.
				$set_back = ($_POST['from'] ?? '') === 'iplists';
				gp_flash('ok', $save['applied'] ? gp_t('set_saved') : gp_t('set_nochange'), $set_back ? 'ipl-never' : null);
				gp_redirect($set_back ? 'iplists' : 'settings', array(), $set_back ? 'ipl-never' : '');
			}
			foreach ($set_conflicts as $k => $now) {
				$set_errors[$k] = array('changed_elsewhere', $now === '' ? gp_t('set_empty_value') : (strlen($now) > 200 ? substr($now, 0, 197) . '...' : str_replace("\n", ' | ', $now)));
			}
			if ($save['ok'] && $save['applied']) { gp_flash('ok', gp_t('set_saved_others'), 'settings-save'); }
			if ($set_conflicts) {
				$names = array();
				foreach (array_keys($set_conflicts) as $k) {
					$lk = 'lbl_' . str_replace('.', '_', $k);
					$names[] = (gp_t($lk) === $lk ? $k : gp_t($lk)) . ' (' . $k . ')';
				}
				gp_flash('error', sprintf(gp_t('set_conflict'), implode(', ', $names)), 'settings-save');
			} elseif (isset($save['errors']['_write'])) {
				gp_flash('error', gp_t('write_failed'));
			}
			// A refused field is named in the summary at the top of the form and under the field; no second banner (ui-audit F-16).
			// Nothing written: the page shows everything as typed and keeps the page's original values (a conflicting field takes
			// the value now in force as its new original, so Save again uses the typed value on purpose). Something written: the
			// page shows the values in force, apart from the refused fields.
			$set_posted = array('f' => is_array($_POST['f'] ?? null) ? $_POST['f'] : array(),
				'present' => is_array($_POST['present'] ?? null) ? $_POST['present'] : array(),
				'orig' => is_array($_POST['orig'] ?? null) ? $_POST['orig'] : array(),
				'all' => !($save['ok'] && $save['applied']));
		}
		if ($gp_post && ($_POST['action'] ?? '') === 'staff_rotate') {
			// Staff bypass (2026.12.05): a new key ends every staff cookie. Audited without the value (panel/staff.php).
			$ok = gp_staff_rotate($gp_user, $gp_ip);
			gp_flash($ok ? 'ok' : 'error', gp_t($ok ? 'staff_rotated' : 'staff_rotate_failed'), 'settings-staff');
			gp_redirect('settings');
		}
		if ($gp_post && ($_POST['action'] ?? '') === 'reset' && isset($_POST['key'])) {
			$reset_key = is_string($_POST['key']) ? $_POST['key'] : '';
			// Reset says what it did (ui-audit F-11): the field now follows the config file again.
			if (!gp_config_reset($reset_key, $gp_user, $gp_ip)) { gp_flash('error', gp_t('write_failed')); }
			elseif (isset(gp_overlay_whitelist()[$reset_key])) {
				$rlk = 'lbl_' . str_replace('.', '_', $reset_key);
				gp_flash('ok', sprintf(gp_t('set_reset_done'), (gp_t($rlk) === $rlk ? $reset_key : gp_t($rlk)) . ' (' . $reset_key . ')'), 'settings-reset');
			}
			gp_redirect('settings');
		}
		gp_render('settings', array(
			'cfg'       => gp_effective_config(),
			'overlay'   => gp_overlay_current(),
			'errors'    => $set_errors,
			'conflicts' => $set_conflicts,
			'posted'    => $set_posted,
			'bots_sure' => isset($set_errors['known_bots']) ? ($set_open ?? '') : '',
		));

	case 'config_file':
		$cf_text = null;
		$cf_check = null;
		// 2026.12.25: the check before the editor asks "save?": what Save would refuse. Writes nothing.
		if ($gp_post && ($_POST['action'] ?? '') === 'check_file') {
			$cf_check = gp_overlay_file_precheck(is_string($_POST['content'] ?? null) ? $_POST['content'] : '', (string)($_POST['base_hash'] ?? ''));
			gp_send_headers();
			header('Content-Type: application/json; charset=utf-8');
			$cf_open = $cf_check['ok'] ? gp_bots_opened(gv_overlay_apply(gp_file_config(), $cf_check['values'])) : array();
			echo json_encode(array('ok' => $cf_check['ok'], 'changed' => $cf_check['changed'], 'bots' => implode(',', $cf_open), 'warn' => $cf_open ? sprintf(gp_t('bots_open'), gp_bots_words($cf_open)) : ''));
			exit;
		}
		if ($gp_post && ($_POST['action'] ?? '') === 'save_file') {
			$cf_text = is_string($_POST['content'] ?? null) ? $_POST['content'] : '';
			$cf_check = gp_overlay_file_precheck($cf_text, (string)($_POST['base_hash'] ?? ''));
			$cf_open = $cf_check['ok'] ? implode(',', gp_bots_opened(gv_overlay_apply(gp_file_config(), $cf_check['values']))) : '';
			if ($cf_open !== '' && ($_POST['bots_sure'] ?? '') !== $cf_open) {
				$cf_check['ok'] = false;
				$cf_check['errors'][] = array('line' => 1, 'column' => 1, 'key' => 'known_bots', 'message' => gp_overlay_msg(array('bots_unverified', gp_bots_words(explode(',', $cf_open)))));
			} else { $cf_open = ''; $cf_check = gp_overlay_file_save($cf_text, (string)($_POST['base_hash'] ?? ''), $gp_user, $gp_ip); }
			if ($cf_check['ok']) {
				gp_flash('ok', $cf_check['changed'] ? gp_t('cf_saved') : gp_t('set_nochange'));
				gp_redirect('config_file');
			}
			gp_flash('error', gp_t('cf_not_saved'));
		}
		$cf_backup = is_string($_GET['backup'] ?? null) ? $_GET['backup'] : '';
		$cf_from_backup = false;
		if ($cf_text === null && $cf_backup !== '') {
			$cf_text = gp_overlay_backup_read($cf_backup);
			$cf_from_backup = $cf_text !== null;
		}
		$cf_current = gp_overlay_file_raw();
		gp_render('config_file', array(
			'text'        => $cf_text === null ? $cf_current : $cf_text,
			'base_hash'   => $cf_check !== null && isset($_POST['base_hash']) && is_string($_POST['base_hash'])
				? $_POST['base_hash'] : hash('sha256', $cf_current),
			'check'       => $cf_check,
			'bots_sure'   => $cf_open ?? '',
			'from_backup' => $cf_from_backup ? $cf_backup : '',
			'backups'     => gp_overlay_backups(),
			'path'        => gv_overlay_path(),
		));

	case 'users':
		// Admin only (the ACL above). Every action audits actor, target, before / after; never a password hash.
		if ($gp_post) {
			$do = is_string($_POST['do'] ?? null) ? $_POST['do'] : '';
			$target = is_string($_POST['username'] ?? null) ? $_POST['username'] : '';
			$pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
			$r = array(false, 'err_generic');
			if ($do === 'create') { $r = gp_users_create($gp_user, $target, is_string($_POST['role'] ?? null) ? $_POST['role'] : '', $pw); }
			elseif ($do === 'role') {
				$was = gp_users_find($target);
				$same_role = $was !== null && ($was['role'] ?? null) === ($_POST['role'] ?? null);       // saved unchanged: said as such
				$r = gp_users_set_role($gp_user, $target, is_string($_POST['role'] ?? null) ? $_POST['role'] : '');
			}
			elseif ($do === 'enable') { $r = gp_users_set_enabled($gp_user, $target, true); }
			elseif ($do === 'disable') { $r = gp_users_set_enabled($gp_user, $target, false); }
			elseif ($do === 'reset') { $r = gp_users_reset_password($gp_user, $target, $pw); }
			elseif ($do === 'delete') { $r = gp_users_delete($gp_user, $target); }
			elseif ($do === 'unlock') {
				// Clear a sign-in lockout (admin only, like everything on this page): a name, an address, or every counter.
				$ul_user = is_string($_POST['unlock_user'] ?? null) ? gp_users_norm(substr($_POST['unlock_user'], 0, 64)) : '';
				$ul_ip = is_string($_POST['unlock_ip'] ?? null) ? trim(substr($_POST['unlock_ip'], 0, 64)) : '';
				$ul_all = !empty($_POST['unlock_all']);
				if ($ul_ip !== '' && filter_var($ul_ip, FILTER_VALIDATE_IP) === false) { $r = array(false, 'usr_err_unlock_ip'); }
				elseif (!$ul_all && $ul_user === '' && $ul_ip === '') { $r = array(false, 'usr_err_unlock_none'); }
				else {
					$cleared = gp_login_unlock($ul_user, $ul_ip !== '' ? gv_ip_canon($ul_ip) : '', $ul_all);
					gp_audit_append(array('event' => 'login_unlock', 'actor' => $gp_user, 'ip' => $gp_ip, 'key' => $ul_all ? 'all' : trim($ul_user . ' ' . $ul_ip),
						'old' => null, 'new' => array('cleared' => $cleared)));
					$r = array(true, '');
				}
			}
			$usec = $do === 'create' ? 'users-create' : ($do === 'unlock' ? 'users-unlock' : ($target !== '' ? 'usr-' . gp_row_key($target) : null));
			gp_flash($r[0] ? 'ok' : 'error', $r[0] ? gp_t('usr_done_' . (!empty($same_role) ? 'role_same' : $do)) : gp_t($r[1]), $usec);
			// A refused "Create user" shows the form again with the name and the role kept (never the password), so a retry cannot
			// create the wrong role (ui-audit F-6). Nothing was written, so answering the POST with the page is safe.
			if ($r[0] || $do !== 'create') { gp_redirect('users'); }
			$ucreate = array('username' => substr($target, 0, 64), 'role' => is_string($_POST['role'] ?? null) ? $_POST['role'] : '');
		}
		$ust = gp_users_state();
		$ufilter = gp_filter_parse($_GET, array('role' => 'choice', 'enabled' => 'choice', 'q' => 'text'));
		$urows = array();
		foreach ($ust['users'] as $u) {
			if (isset($ufilter['role']) && !gp_filter_test('choice', $ufilter['role'], $u['role'])) { continue; }
			if (isset($ufilter['enabled']) && !gp_filter_test('choice', $ufilter['enabled'], $u['enabled'] ? 'yes' : 'no')) { continue; }
			if (isset($ufilter['q']) && !gp_filter_test('text', $ufilter['q'], $u['username'])) { continue; }
			unset($u['password_hash']);
			$urows[] = $u;
		}
		usort($urows, function ($a, $b) { return strcmp($a['username'], $b['username']); });
		gp_render('users', array('create' => isset($ucreate) ? $ucreate : null, 'locks' => gp_login_lock_state(), 'users' => $urows, 'all_count' => count($ust['users']), 'filter' => $ufilter, 'state' => $ust, 'me' => $gp_user));

	case 'account':
		// Any role: change your OWN password (the current one is required). Other sessions of the user end; this one is reissued.
		if ($gp_post && ($_POST['do'] ?? '') === 'password') {
			$cur = is_string($_POST['current'] ?? null) ? $_POST['current'] : '';
			$new = is_string($_POST['new'] ?? null) ? $_POST['new'] : '';
			$rep = is_string($_POST['repeat'] ?? null) ? $_POST['repeat'] : '';
			if (!hash_equals($new, $rep)) { gp_flash('error', gp_t('acc_err_repeat')); gp_redirect('account'); }
			$auth = gp_reauth($gp_user, $cur);
			if ($auth !== 'ok') { gp_flash('error', gp_t($auth === 'locked' ? 'login_locked_short' : 'usr_err_current')); gp_redirect('account'); }
			$r = gp_users_change_own_password($gp_user, $cur, $new);
			if ($r[0]) { gp_session_set_cookie(gp_session_make($gp_user, $gp_cfg['session_secret'], null, $r[2]), $gp_cfg['session_ttl']); }
			gp_flash($r[0] ? 'ok' : 'error', gp_t($r[0] ? 'acc_changed' : $r[1]));
			gp_redirect('account');
		}
		// Saved filters (Request log, Live traffic): admin and operator (the ACL map), each user's own file only, every change audited.
		// The form posts the page it came from and that page's query; the answer goes back to the same page with the same filter.
		if ($gp_post && ($_POST['do'] ?? '') === 'filters') {
			$sf_page = in_array($_POST['page'] ?? '', gp_sf_pages(), true) ? (string)$_POST['page'] : 'logs';
			$sf_q = gp_sf_clean_query($sf_page, is_string($_POST['q'] ?? null) ? $_POST['q'] : '');
			$sf_op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
			$r = gp_sf_apply($gp_user, $sf_op, array('page' => $sf_page, 'name' => $_POST['name'] ?? '', 'id' => $_POST['id'] ?? '', 'q' => $sf_q), gp_client_ip());
			gp_flash($r[0] ? 'ok' : 'error', $r[2] !== '' ? sprintf(gp_t($r[1]), $r[2]) : gp_t($r[1]));
			$sf_back = array();
			parse_str($sf_q, $sf_back);
			gp_redirect($sf_page, $sf_back);
		}
		gp_render('account', array('me' => gp_session_record()));

	case 'update':
		// Admin page: upload a GitHub ZIP, review, apply with the password, roll back. Every POST needs the CSRF token (checked above).
		if ($gp_post) {
			$do = (string)($_POST['do'] ?? '');
			if ($do === 'upload') {
				$r = gp_upd_upload(isset($_FILES['zip']) && is_array($_FILES['zip']) ? $_FILES['zip'] : array(), $gp_user);
				if ($r[0]) { gp_redirect('update', array('plan' => $r[1])); }
				gp_flash('error', gp_t($r[2]) . ($r[3] !== '' ? ': ' . $r[3] : ''));
				gp_redirect('update');
			}
			if ($do === 'discard') {
				gp_upd_plan_discard((string)($_POST['plan'] ?? ''));
				gp_flash('ok', gp_t('upd_discarded'));
				gp_redirect('update');
			}
			if ($do === 'apply') {
				$pid = (string)($_POST['plan'] ?? '');
				$auth = gp_reauth($gp_user, $_POST['password'] ?? '');
				if ($auth !== 'ok') {
					gp_flash('error', gp_t($auth === 'locked' ? 'login_locked_short' : 'upd_err_password'));
					gp_redirect('update', array('plan' => $pid));
				}
				$confirm = isset($_POST['confirm']) && is_array($_POST['confirm']) ? array_map('strval', array_keys(array_filter($_POST['confirm']))) : array();
				$r = gp_upd_apply($pid, $gp_user, array('confirm' => $confirm));
				if (!$r['ok']) {
					gp_upd_audit('update_failed', $gp_user, $r['error'], null, array('detail' => substr((string)$r['detail'], 0, 200)));
					gp_flash('error', gp_t($r['error']) . ($r['detail'] !== '' ? ': ' . $r['detail'] : ''));
					gp_redirect('update', array('plan' => $pid));
				}
				gp_upd_audit('update_apply', $gp_user, $r['stamp'], null, array('stamp' => $r['stamp']));
				// The health check is a fresh request served by the NEW code, judged by the OLD updates/verify.php.
				if (!headers_sent()) { header('Location: recover.php?a=verify&ts=' . rawurlencode($r['stamp']) . '&k=' . rawurlencode($r['verify_key']), true, 303); }
				exit;
			}
			if ($do === 'verify') {
				// "Run the check now": the same verify code, inside this authenticated request (no extra URL needed). It ends the
				// request with a redirect to the result page; it only returns when it could not start.
				$vr = gp_upd_verify_inprocess(is_string($_POST['stamp'] ?? null) ? $_POST['stamp'] : '', $gp_user);
				gp_flash('error', gp_t($vr[1]));
				gp_redirect('update');
			}
			if ($do === 'pip') {
				$pr = gp_upd_pip_queue(is_string($_POST['stamp'] ?? null) ? $_POST['stamp'] : '', $gp_user);
				gp_flash($pr[0] ? 'ok' : 'error', gp_t($pr[1]));
				gp_redirect('update', array('res' => 'ok', 'ts' => is_string($_POST['stamp'] ?? null) ? $_POST['stamp'] : ''));
			}
			if ($do === 'rollback') {
				$stamp = (string)($_POST['stamp'] ?? '');
				$rb = gp_upd_rollback($stamp);
				gp_upd_audit('update_rollback', $gp_user, $stamp, null, array('ok' => $rb[0], 'log' => array_slice($rb[1], 0, 5)));
				gp_flash($rb[0] ? 'ok' : 'error', gp_t($rb[0] ? 'upd_rolled_back' : 'upd_err_rollback') . ($rb[0] ? '' : ': ' . implode('; ', array_slice($rb[1], 0, 3))));
				gp_redirect('update');
			}
			gp_redirect('update');
		}
		// A body larger than post_max_size arrives with no POST data at all: say why.
		if ($gp_body_overflow) {
			gp_flash('error', gp_t('upd_err_phplimit') . ': ' . gp_bytes(gp_upd_upload_limit()));
		}
		$upd_ts = (isset($_GET['ts']) && is_string($_GET['ts']) && preg_match('/^\d{8}-\d{6}(-\d+)?$/', $_GET['ts'])) ? $_GET['ts'] : '';
		$upd_res = (isset($_GET['res']) && is_string($_GET['res']) && in_array($_GET['res'], array('ok', 'rolled', 'rollback_failed'), true)) ? $_GET['res'] : '';
		$upd_m = null; $upd_token = ''; $upd_lines = array(); $upd_perms = null;
		if ($upd_ts !== '' && $upd_res === 'ok') {
			$upd_m = gp_upd_post_verify($upd_ts, $gp_user);
			$upd_token = gp_upd_token_take($upd_ts);
			$uj = gp_job_health(); $uc = gp_cron_check(null, true, true);
			$upd_lines = gp_cron_setup_lines($uj, $uc);
			$upd_perms = gp_perm_scan(true);          // the post-update check: modes, cron scripts, readable secrets
		} elseif ($upd_ts !== '') {
			foreach (gp_upd_history(10) as $hh) { if ($hh['stamp'] === $upd_ts) { $upd_m = $hh; } }
		}
		$upd_plan = isset($_GET['plan']) ? gp_upd_plan_load((string)$_GET['plan']) : null;
		gp_render('update', array('env' => gp_upd_environment(), 'version' => gp_upd_version(), 'plan' => $upd_plan, 'history' => gp_upd_history(10),
			'res' => $upd_res, 'ts' => $upd_ts, 'm' => $upd_m, 'token' => $upd_token, 'cron_lines' => $upd_lines, 'perms' => $upd_perms,
			'web_url' => 'recover.php'));

	case 'autopilot':
		// 2026.12.38: a list as CSV. Everybody who can open the page can read the list; the file is for administrators only.
		if (!$gp_post && isset($_GET['csv'])) {
			if (!gp_acl_allows($gp_role, 'autopilot', 'POST')) {
				gp_audit_append(array('event' => 'acl_denied', 'actor' => $gp_user, 'ip' => $gp_ip, 'key' => 'autopilot', 'old' => null, 'new' => array('method' => 'GET', 'action' => 'csv', 'role' => $gp_role)));
				http_response_code(403);
				gp_render('forbidden');
			}
			if (in_array($_GET['csv'], array_merge(gp_ap_csv_lists(), gp_al_csv_lists()), true)) { gp_ap_export_csv($_GET['csv']); }
			gp_redirect('autopilot');
		}
		// 2026.12.36: one setting, Undo of one action, and "turn off and remove everything" (panel/autopilot.php; admin only, audit-logged).
		if ($gp_post) {
			if (isset($_POST['off_all'])) {
				list($ok, $n, $wait) = gp_ap_off_all($gp_user, $gp_ip);
				list($al_ok, , $al_up) = gp_al_off_all($gp_user, $gp_ip);        // the reading allowance with it (panel/allowance.php)
				$ok = $ok && $al_ok;
				gp_flash($ok ? ($wait ? 'error' : 'ok') : 'error', $ok ? sprintf(gp_t($wait ? 'ap_off_wait' : 'ap_off_done'), gp_num($n), gp_num($wait)) . ' ' . gp_t($al_up ? 'al_off_done' : 'al_off_later') : gp_t('ap_write_failed'), 'autopilot');
			} elseif (isset($_POST['al_undo'])) {
				$r = gp_al_undo(is_string($_POST['al_undo']) ? $_POST['al_undo'] : '', $gp_user, $gp_ip);
				gp_flash($r === 'ok' ? 'ok' : 'error', gp_t($r === 'ok' ? 'al_undo_ok' : ($r === 'later' ? 'al_undo_later' : 'ap_undo_' . $r)), 'autopilot');
			} elseif (isset($_POST['al_mode'])) {
				$m = is_string($_POST['al_mode']) ? $_POST['al_mode'] : '';
				$ok = gp_al_set_mode($m, $gp_user, $gp_ip);
				gp_flash($ok ? 'ok' : 'error', $ok ? sprintf(gp_t('al_mode_set'), gp_t('ap_mode_' . $m)) : gp_t('ap_write_failed'), 'autopilot');
			} elseif (isset($_POST['undo'])) {
				$r = gp_ap_undo(is_string($_POST['key'] ?? null) ? $_POST['key'] : '', $gp_user, $gp_ip);
				gp_flash($r === 'ok' ? 'ok' : 'error', gp_t('ap_undo_' . $r), 'autopilot');
			} else {
				$m = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '';
				$ok = gp_ap_set_mode($m, $gp_user, $gp_ip);
				gp_flash($ok ? 'ok' : 'error', $ok ? sprintf(gp_t('ap_mode_set'), gp_t('ap_mode_' . $m)) : gp_t('ap_write_failed'), 'autopilot');
			}
			gp_redirect('autopilot');
		}
		$ap_bf = gp_lx_status()['backfill']['state'] ?? '';
		gp_render('autopilot', array('ap' => gp_ap_state(), 'al' => gp_al_state(), 'pv' => gp_ap_preview(), 'no_index' => (gp_lx_state()['mode'] ?? '') !== 'index',
			'indexing' => $ap_bf === 'running' || !empty(gp_lx_request_get()['backfill'])));

	case 'labels':
		// Your labels (2026.11.45): the operator labels of panel/labels.php as one list. Removing one is the same write as "Remove label"
		// on the Look up a visitor page (admin only, audit-logged).
		if ($gp_post && isset($_POST['label'])) {
			$lr = gp_gt_handle_post(array('label' => 'clear', 'identity' => (string)($_POST['identity'] ?? '')), $gp_user, $gp_ip);
			gp_flash($lr[0] ? 'ok' : 'error', gp_t($lr[1]) . ($lr[2] !== '' ? ': ' . $lr[2] : ''), 'labels');
			gp_redirect('labels');
		}
		gp_render('labels', array('entries' => gp_gt_entries(), 'clf_labels' => gp_clf_labels()));

	case 'audit':
		// FL-8 (2026.11.56): a date range (from, to) and an Older pager (before), three read-only query parameters; same GET permission.
		$arange = gp_audit_range($_GET);
		$apage = gp_audit_page($afilter = gp_filter_parse($_GET, array('event' => 'choice', 'actor' => 'ident', 'q' => 'text')), $arange);
		gp_render('audit', array(
			'filter' => $afilter,
			'range'   => $arange,
			'entries' => $apage['rows'],
			'older'   => $apage['older'],
			'capped'  => $apage['capped'],
			'actors'  => gp_audit_actors(),
			'query'   => (string)($_GET['q'] ?? ''),
		));

	case 'export':
		// System -> Export (2026.12.16): admin only (acl.php). The POST builds the file in this request, writes one Change history line and
		// sends it as a download (gp_export_send ends the request); nothing is kept on the server. A POST without a valid CSRF token never
		// gets here as a POST: the check above turns it into a GET with the error flash, so the page is shown again and no file is made.
		// 2026.12.44: the section Queries on the same page (panel/queries.php): it leaves a request for the worker, or sends the last result.
		if ($gp_post && isset($_POST['q_do'])) {
			list($ok, $msg) = gp_q_post($_POST, $gp_user, $gp_ip);
			gp_flash($ok ? 'ok' : 'error', $msg);
			if (!$ok && is_string($_POST['q_text'] ?? null)) { gp_render('export', array('windows' => gp_export_windows(), 'q_text' => $_POST['q_text'])); }      // what was typed stays
			gp_redirect('export');
		}
		if ($gp_post) { gp_export_send($_POST, $gp_user, $gp_ip, $gp_role); }
		gp_render('export', array('windows' => gp_export_windows()));

	case 'jobs':
		if ($gp_post) {
			if (isset($_POST['cron_refresh'])) {
				$r = gp_cron_check_refresh($gp_user, $gp_ip);
				gp_flash($r[0] ? 'ok' : 'warn', gp_t($r[1]));
				gp_redirect('jobs');
			}
			if (isset($_POST['perm_refresh'])) {
				gp_perm_scan(true);
				gp_audit_append(array('event' => 'perm_check_refresh', 'actor' => $gp_user, 'ip' => $gp_ip, 'key' => 'perm-check', 'old' => null, 'new' => null));
				gp_flash('ok', gp_t('perm_rescanned'));
				gp_redirect('jobs');
			}
			if (isset($_POST['logindex']) && is_string($_POST['logindex'])) {
				// The Request log's search index (2026.12.18): ask the background job to build it for every retained day, rebuild it, cancel
				// the build, or turn the index off / on. The panel writes only the request file or the off switch; the job does the rest.
				$lxev = array('backfill' => 'logindex_backfill', 'rebuild' => 'logindex_rebuild', 'cancel' => 'logindex_cancel', 'off' => 'logindex_off', 'on' => 'logindex_on');
				$r = isset($lxev[$_POST['logindex']]) ? gp_lx_card_action($_POST['logindex'], $gp_user) : array(false, 'err_generic');
				if ($r[0]) {
					gp_audit_append(array('event' => $lxev[$_POST['logindex']], 'actor' => $gp_user, 'ip' => $gp_ip, 'key' => 'logindex', 'old' => null, 'new' => null));
				}
				gp_flash($r[0] ? 'ok' : 'error', gp_t($r[0] ? $r[1] : 'write_failed'));
				gp_redirect('jobs');
			}
			if (isset($_POST['seen'])) {
				$r = gp_jobs_mark_seen((string)$_POST['seen'], $gp_user, $gp_ip);
				gp_flash($r[0] ? 'ok' : 'error', gp_t($r[1]));
				gp_redirect('jobs', array('job' => (string)$_POST['seen']));
			}
			$job = gp_job_enqueue((string)($_POST['job'] ?? ''), array('days' => 7), $gp_user);
			// The queue's error is a code or an English sentence: an unknown job gets a plain message (ui-audit F-16).
			$jerr = (string)($job['error'] ?? '');
			gp_flash($job['ok'] ? 'ok' : 'error',
				$job['ok'] ? gp_t('job_enqueued') : ($jerr === 'unknown job type' ? gp_t('job_err_unknown') : ($jerr !== '' ? $jerr : gp_t('err_generic'))));
			gp_redirect('jobs');
		}
		$jdetail = (isset($_GET['job']) && is_string($_GET['job']) && isset(gp_job_defs()[$_GET['job']])) ? $_GET['job'] : '';
		$jhealth = gp_job_health();
		$jcron = gp_cron_check();
		gp_render('jobs', array('jobs' => gp_job_list(), 'redis_up' => gp_redis_up(), 'health' => $jhealth, 'detail' => $jdetail,
			'queue' => gp_queue_health(null, $jhealth), 'cron' => $jcron, 'cron_lines' => gp_cron_setup_lines($jhealth, $jcron), 'perms' => gp_perm_scan(), 'php_env' => gp_php_env(),
			'runs' => $jdetail !== '' ? gp_job_runs($jdetail) : array(), 'errors' => $jdetail !== '' ? gp_job_error_blocks($jdetail) : array(),
			'lxc' => gp_lx_card(), 'confirm' => gp_marks_summary()));
}

// Unknown route: an honest 404, inside the layout (ui-audit NAV-11). Rendering the dashboard under a 404 status both masked the status
// and did work the request never asked for; this page does no work.
http_response_code(404);
gp_render('notfound');

// --------------------------------------------------------------------------
// Request helpers
// --------------------------------------------------------------------------

// Stream the current page as CSV - only the rows the log view is showing, not
// the whole filter. The export link label and its title say so (logs_export /
// logs_export_hint); a full-filter streaming export is out of scope under the
// existing scan-byte caps. gp_csv_write quotes the values and
// neutralises formulas; nothing here is interpolated into HTML.
function gp_logs_export_csv(array $rows) {
	if (!headers_sent()) {
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="guard-logs.csv"');
		// The same hardening headers as every other panel response (nosniff,
		// X-Frame-Options, Referrer-Policy, Cache-Control, CSP); the CSV
		// Content-Type set above is preserved because the helper never sets one.
		gp_hardening_headers();
	}
	$cols = array('ts', 'rid', 'ip', 'dev', 'm', 'p', 'q', 'act', 'sh', 'hold', 'ovr',
		'tok', 'sc', 'esc', 'rs', 'rep', 'ml', 'clf', 'botv', 'cc', 'asn', 'st', 'by', 'dur');
	// The short codes stay the columns (scripts and old exports depend on them); the last column spells the reasons out
	// (docs/14-REASON-CODES.md lists every code).
	$lines = array(array_merge($cols, array('rs_names')));
	foreach ($rows as $row) {
		$line = array();
		foreach ($cols as $col) {
			if (in_array($col, array('st', 'by', 'dur'), true)) {
				$line[] = isset($row['_out'][$col]) ? $row['_out'][$col] : '';
			} elseif ($col === 'rs') {
				$line[] = implode(' ', isset($row['rs']) && is_array($row['rs']) ? $row['rs'] : array());
			} else {
				$line[] = isset($row[$col]) ? (is_array($row[$col]) ? json_encode($row[$col]) : $row[$col]) : '';
			}
		}
		$line[] = implode(' | ', array_map('gp_reason_label', isset($row['rs']) && is_array($row['rs']) ? array_values(array_filter($row['rs'], 'is_string')) : array()));
		$lines[] = $line;
	}
	gp_csv_write($lines);
	exit;
}

// One list of the Autopilot page as a file (the route has checked that this is an administrator).
function gp_ap_export_csv($list) {
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="autopilot-' . $list . '-' . date('Ymd-Hi') . '.csv"');
	gp_hardening_headers();
	gp_csv_write(in_array($list, gp_al_csv_lists(), true) ? gp_al_csv_rows($list, gp_al_state()) : gp_ap_csv_rows($list, gp_ap_state(), gp_ap_preview()));
	exit;
}

// Add, extend or clear an override from either the overrides page or the
// identity page. Every write is audited.
function gp_handle_override_post($user, $ip) {
	// Returns the typed identity when an add was refused, so the page can show it again in the form (ui-audit F-10); null otherwise.
	$action = (string)($_POST['override'] ?? '');
	$identity = trim((string)($_POST['identity'] ?? ''));
	$ttl = gp_override_ttl_from_post($_POST);
	// An action of a log row's panel or of the visitor page (from=quick) leaves the section to the caller: the row it was pressed on (F-22).
	$sec = (!in_array($_POST['from'] ?? '', array('list', 'quick'), true)) ? 'override-add' : null;
	$keep = ($action !== 'clear' && $action !== 'retime') ? substr($identity, 0, 128) : null;
	if ($identity === '') { gp_flash('error', gp_t('ovr_err_empty'), $sec); return $keep; }
	$via = (string)($_POST['from'] ?? '');
	$canon = gp_identity_canon($identity);
	if (strlen($canon) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $canon)) { gp_flash('error', gp_t('ovr_err_identity'), $sec); return $keep; }
	if (!gp_redis()) { gp_flash('error', gp_t('ovr_err_redis'), $sec); return $keep; }

	// Undo of the decision a message offered (2026.12.22): put back what was there before.
	if ($action === 'undo') {
		$p = function ($k) { return is_string($_POST[$k] ?? null) ? $_POST[$k] : ''; };
		$ok = gp_override_restore($identity, $p('kind'), $p('prev_kind'), (int)$p('prev_ttl'), $user, $ip);
		gp_flash($ok ? 'ok' : 'error', gp_t($ok ? 'undo_done' : 'undo_failed'));
		return null;
	}
	if ($action === 'clear') {
		$n = gp_override_clear($identity);
		if ($n) {
			gp_audit_append(array('event' => 'override_clear', 'actor' => $user,
				'ip' => $ip, 'key' => $identity, 'old' => null, 'new' => null));
			gp_flash('ok', gp_t('ovr_cleared'));
		} else {
			gp_flash($n === 0 ? 'warn' : 'error', gp_t($n === 0 ? 'ovr_gone' : 'err_generic'));
		}
		return null;
	}
	// Change the time left of one that exists (extend or shorten).
	if ($action === 'retime') {
		$kind = (string)($_POST['kind'] ?? '');
		if ($ttl > 0 && gp_override_retime($kind, $identity, $ttl)) {
			gp_audit_append(array('event' => 'override_retime', 'actor' => $user, 'ip' => $ip, 'key' => $identity,
				'old' => array('kind' => $kind), 'new' => array('ttl' => $ttl)));
			gp_flash('ok', gp_t('ovr_retimed'));
		} else {
			gp_flash('error', gp_t($ttl > 0 ? 'ovr_gone' : 'ovr_bad_ttl'));
		}
		return null;
	}
	$action = gp_override_kind_post($action, $_POST['ctype'] ?? '', $canon);         // a CAPTCHA may name its type (2026.12.39)
	if ($action !== '') {
		if ($ttl <= 0) { gp_flash('error', gp_t('ovr_bad_ttl'), $sec); return $keep; }
		$prev = gp_override_peek($action, gp_identity_canon($identity));
		if (gp_override_set($action, $identity, $ttl)) {
			gp_audit_append(array('event' => 'override_' . gp_override_base($action), 'actor' => $user,
				'ip' => $ip, 'key' => $identity, 'old' => null,
				'new' => array('ttl' => $ttl, 'via' => $via) + (gp_override_type($action) !== '' ? array('captcha' => gp_override_type($action)) : array()) + (gp_override_else($action) !== '' ? array('captcha_else' => gp_override_else($action)) : array())));
			// Undo puts back what this kind held before; a quick action also returns to the row it was pressed on.
			$undo = $prev === null ? null : gp_undo('overrides', array('override' => 'undo', 'identity' => gp_identity_canon($identity), 'kind' => $action,
				'prev_kind' => $prev[0], 'prev_ttl' => $prev[1])
				+ (($_POST['from'] ?? '') === 'quick' && is_string($_POST['back'] ?? null) && strlen($_POST['back']) <= 300 ? array('from' => 'quick', 'back' => $_POST['back']) : array()));
			gp_flash('ok', trim(gp_t('ovr_added') . ' ' . gp_override_else_text($action)), null, $undo);
			// A deny under an ENFORCED allow list does nothing: the allow list is checked first.
			if ($action !== 'allow') {
				$sh = gp_iplists_deny_shadow(array(gp_identity_canon($identity)));
				if ($sh) { gp_flash('warn', str_replace('%s', (string)reset($sh), gp_t('ovr_deny_shadowed'))); }
			}
			// An address many people share (a mobile network, carrier-grade NAT): say so while the operator can still change it.
			$shared = $action === 'allow' ? null : gp_override_shared_ip(gp_identity_canon($identity));
			if ($shared !== null) { gp_flash('warn', str_replace('%s', $shared[1], gp_t('ovr_shared_' . $shared[0])) . ' ' . gp_t('ovr_shared_advice')); }
			return null;
		}
		gp_flash('error', gp_t('err_generic'), $sec);
		return $keep;
	}
	gp_flash('error', gp_t('err_generic'), $sec);
	return $keep;
}

// The Settings form is read by gp_settings_read_post() in config_io.php (the self-test calls it there).
