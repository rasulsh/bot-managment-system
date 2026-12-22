<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<!doctype html>
<html lang="en" dir="ltr" data-bs-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
<meta name="color-scheme" content="light dark">
<script>
// Apply the saved theme before the first paint, so there is no flash (2026.12.17: Metis dark mode, data-bs-theme). The choice is stored
// as before (localStorage gp_theme: light | dark; nothing saved = Auto). Auto follows the system setting; the script at the end of the
// page keeps following it when the system setting changes. data-theme stays set for a saved choice, as before.
(function () {
	var d = document.documentElement, t = null;
	try { t = window.localStorage.getItem('gp_theme'); } catch (e) {}
	d.className += ' gp-js';
	if (t === 'light' || t === 'dark') { d.setAttribute('data-theme', t); }
	else { t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light'; }
	d.setAttribute('data-bs-theme', t);
})();
</script>
<title><?= gp_e(gp_t('app_name')) ?> — <?= gp_e(gp_t('app_sub')) ?></title>
<link rel="stylesheet" href="<?= gp_e(gp_asset_url('metis/metis.css')) ?>">
<link rel="stylesheet" href="<?= gp_e(gp_asset_url('app.css')) ?>">
<style>
/* The fonts are declared here, not in the stylesheets: their URLs carry the same version query string as the stylesheets.
 * Inter (Metis' Latin font, variable weight) for Latin; Vazirmatn only for Arabic script (unicode-range), so Persian text in paths, product
 * names and User-Agents renders in it inside any table; Bootstrap Icons: the subset of the icons the panel uses. */
@font-face { font-family: 'Inter'; src: url('<?= gp_e(gp_asset_url('metis/inter-latin.woff2')) ?>') format('woff2'); font-weight: 100 900; font-style: normal; font-display: swap; unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }
@font-face { font-family: 'Vazirmatn'; src: url('<?= gp_e(gp_asset_url('vazirmatn-regular.woff2')) ?>') format('woff2'); font-weight: 400; font-style: normal; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-08FF, U+200C-200F, U+FB50-FDFF, U+FE70-FEFE; }
@font-face { font-family: 'Vazirmatn'; src: url('<?= gp_e(gp_asset_url('vazirmatn-bold.woff2')) ?>') format('woff2'); font-weight: 600 900; font-style: normal; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-08FF, U+200C-200F, U+FB50-FDFF, U+FE70-FEFE; }
@font-face { font-family: 'bootstrap-icons'; src: url('<?= gp_e(gp_asset_url('metis/bootstrap-icons.woff2')) ?>') format('woff2'); font-display: block; }
</style>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'><text y='14' font-size='14'>&#128737;</text></svg>">
</head>
<body class="gp-body admin-layout<?= !empty($user) ? ' gp-signed-in' : '' ?>"<?= (!empty($user) && ($role ?? '') !== 'admin') ? ' data-readonly="1"' : '' ?>>
<a class="gp-skip skip-link" href="#main"><?= gp_e(gp_t('skip_to_content')) ?></a>

<?php
// What this page is: the view's file name (notfound, forbidden and login are drawn without the sidebar, as the Metis auth and error pages).
$gp_view = isset($view_file) ? basename((string)$view_file, '.php') : '';
$gp_bare = empty($user) || in_array($gp_view, array('notfound', 'forbidden'), true);
// The menu in seven groups (2026.11.50, Round 8 P1: ui-audit.md NAV-7, decision D6; it stays fixed after this). Each item:
// route => array(label key, Bootstrap Icons name, ACL route, href, extra class). The routes (?r=...) and hashes are unchanged. "Never-check
// list" is a shortcut to the Settings section that holds the exemptions (same page, same permission). Every item has its own icon
// (NAV-10; 2026.12.17: Bootstrap Icons, the Metis icon set).
$gp_groups = array(
	'nav_g_overview'   => array('dashboard' => array('nav_dashboard', 'bi-speedometer2')),
	'nav_g_traffic'    => array('live' => array('nav_live', 'bi-broadcast'), 'logs' => array('nav_logs', 'bi-list-ul'), 'identity' => array('id_title', 'bi-person-bounding-box')),
	'nav_g_protection' => array('rules' => array('nav_rules', 'bi-funnel'), 'iplists' => array('nav_iplists', 'bi-card-list'), 'overrides' => array('nav_overrides', 'bi-hourglass-split'),
		'exempt' => array('nav_exempt', 'bi-check2-circle', 'settings', 'index.php?r=settings#set-paths'), 'geo' => array('nav_geo', 'bi-globe2')),
	'nav_g_learning'   => array('models' => array('nav_models', 'bi-cpu'), 'replay' => array('nav_replay', 'bi-shuffle'), 'labels' => array('nav_labels', 'bi-tags')),
	'nav_g_settings'   => array('settings' => array('nav_settings', 'bi-gear'), 'config_file' => array('nav_config_file', 'bi-file-earmark-code', null, null, 'gp-nav-sub')),
	'nav_g_system'     => array('jobs' => array('nav_jobs', 'bi-heart-pulse'), 'update' => array('nav_update', 'bi-arrow-up-circle'), 'audit' => array('nav_audit', 'bi-clock-history'), 'export' => array('nav_export', 'bi-download')),
	'nav_g_people'     => array('users' => array('nav_users', 'bi-people'), 'account' => array('nav_account', 'bi-person-circle')),
);
// The groups as this role sees them (an empty group is left out), the flat list (the error pages link to a few of them) and the group of
// the current page (the header's breadcrumb).
$gp_menu = array();
$gp_nav = array();
$gp_here = null;
if (!empty($user)) {
	foreach ($gp_groups as $gp_g => $gp_items) {
		foreach ($gp_items as $gp_key => $gp_item) {
			$gp_acl = !empty($gp_item[2]) ? $gp_item[2] : $gp_key;
			if (!gp_acl_allows($role ?? '', $gp_acl, 'GET')) { continue; }
			$gp_item[3] = !empty($gp_item[3]) ? $gp_item[3] : 'index.php?r=' . $gp_key;
			$gp_menu[$gp_g][$gp_key] = $gp_item;
			$gp_nav[$gp_key] = $gp_item;
			if ($gp_key === ($route ?? '')) { $gp_here = array($gp_g, $gp_item[0]); }
		}
	}
}
$gp_icon = function ($name) { return '<i class="bi ' . gp_e($name) . ' gp-nav-icon" aria-hidden="true"></i>'; };
// The view first, before the shell (2026.12.17): it draws the messages of its own sections (gp_msg), and a page under another one (a rule,
// a list, a job) hands its breadcrumbs to the header, which shows the whole trail (gp_page_header with 'crumbs'): one breadcrumb, as in Metis.
$GLOBALS['gp_crumbs_in_header'] = !$gp_bare && $gp_here !== null;
$GLOBALS['gp_page_crumbs'] = array();
ob_start();
require $view_file;
$gp_view_html = ob_get_clean();
$GLOBALS['gp_crumbs_in_header'] = false;
?>
<?php if (!$gp_bare): ?>
<div class="admin-wrapper gp-shell" id="admin-wrapper">
<script>
// The desktop sidebar's state (icons only, or full), remembered in this browser (localStorage gp_sidebar), applied before the first paint.
(function () { try { if (window.localStorage.getItem('gp_sidebar') === 'mini' && window.matchMedia('(min-width: 992px)').matches) { document.getElementById('admin-wrapper').classList.add('sidebar-collapsed'); } } catch (e) {} })();
</script>
	<?php // The Metis header: brand, the sidebar button, where you are, the theme menu and the user menu. ?>
	<header class="admin-header gp-topbar">
		<div class="navbar navbar-expand-lg navbar-light bg-white border-bottom gp-navbar">
			<div class="container-fluid gp-topbar-inner">
				<a class="navbar-brand d-flex align-items-center gp-brand" href="index.php?r=dashboard">
					<span class="gp-brand-mark me-2" aria-hidden="true"><i class="bi bi-shield-check"></i></span>
					<span class="h4 mb-0 fw-bold text-primary-emphasis gp-brand-text"><?= gp_e(gp_t('app_name')) ?></span>
				</a>
				<?php // Below 992 px it opens the sidebar as a panel; from 992 px it switches the sidebar between full and icons only. It needs the script, so it starts hidden. ?>
				<button class="hamburger-menu" type="button" data-gp-sidebar-toggle aria-controls="gp-sidebar" aria-expanded="false" aria-label="<?= gp_e(gp_t('nav_menu')) ?>" hidden>
					<i class="bi bi-list" aria-hidden="true"></i>
				</button>
				<div class="gp-hcrumb flex-grow-1 mx-4">
					<?php if ($gp_here !== null): ?>
					<nav aria-label="<?= gp_e(gp_t('crumbs_label')) ?>"><ol class="breadcrumb mb-0" data-header-crumb>
						<li class="breadcrumb-item"><?= gp_e(gp_t($gp_here[0])) ?></li>
						<?php if (!empty($GLOBALS['gp_page_crumbs'])): $gp_cl = count($GLOBALS['gp_page_crumbs']) - 1; foreach (array_values($GLOBALS['gp_page_crumbs']) as $gp_ci => $gp_c): ?>
						<li class="breadcrumb-item<?= $gp_ci === $gp_cl ? ' active' : '' ?>"<?= $gp_ci === $gp_cl ? ' aria-current="page"' : '' ?>><?php if ($gp_ci !== $gp_cl && !empty($gp_c[1])): ?><a href="<?= gp_e((string)$gp_c[1]) ?>"><?= gp_e((string)$gp_c[0]) ?></a><?php else: ?><?= gp_e((string)$gp_c[0]) ?><?php endif; ?></li>
						<?php endforeach; else: ?>
						<li class="breadcrumb-item active"><?= gp_e(gp_t($gp_here[1])) ?></li>
						<?php endif; ?>
					</ol></nav>
					<?php endif; ?>
				</div>
				<div class="navbar-nav flex-row gp-topbar-actions">
					<?php require __DIR__ . '/theme_switch.php'; ?>
					<details class="dropdown gp-usermenu" data-gp-dropdown>
						<summary class="btn btn-outline-secondary d-flex align-items-center gp-user" aria-label="<?= gp_e($user . ' (' . gp_users_role_label($role ?? '') . ')') ?>">
							<span class="gp-avatar rounded-circle me-md-2" aria-hidden="true"><?= gp_e(strtoupper(substr((string)$user, 0, 1))) ?></span>
							<span class="d-none d-md-inline gp-user-name"><?= gp_e($user) ?></span>
							<i class="bi bi-chevron-down ms-1" aria-hidden="true"></i>
						</summary>
						<ul class="dropdown-menu dropdown-menu-end">
							<li><h6 class="dropdown-header gp-user-head"><span class="gp-user-name"><?= gp_e($user) ?></span> <span class="gp-user-role">(<?= gp_e(gp_users_role_label($role ?? '')) ?>)</span></h6></li>
							<?php if (isset($gp_nav['account'])): ?>
							<li><a class="dropdown-item" href="index.php?r=account"><i class="bi bi-person-circle me-2" aria-hidden="true"></i><?= gp_e(gp_t('nav_account')) ?></a></li>
							<?php endif; ?>
							<li><hr class="dropdown-divider"></li>
							<li><form method="post" action="index.php?r=logout" class="gp-logout-form">
								<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
								<button type="submit" class="dropdown-item gp-logout"><i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i><span class="gp-logout-label"><?= gp_e(gp_t('logout')) ?></span></button>
							</form></li>
						</ul>
					</details>
				</div>
			</div>
		</div>
	</header>

	<?php // The Metis sidebar: the seven groups, each under its section label, an icon per page, the current page marked. ?>
	<aside class="admin-sidebar gp-sidenav" id="gp-sidebar">
		<div class="sidebar-content">
			<nav class="sidebar-nav" aria-label="<?= gp_e(gp_t('app_sub')) ?>">
			<?php foreach ($gp_menu as $gp_g => $gp_items): $gp_gid = substr($gp_g, 6); ?>
				<div class="gp-nav-group" role="group" aria-labelledby="gp-ng-<?= gp_e($gp_gid) ?>" data-nav-group="<?= gp_e($gp_gid) ?>">
					<ul class="nav flex-column">
						<li class="nav-item gp-nav-label-item<?= $gp_gid === 'overview' ? ' visually-hidden' : '' ?>"><small class="gp-nav-heading text-uppercase fw-bold" id="gp-ng-<?= gp_e($gp_gid) ?>"><?= gp_e(gp_t($gp_g)) ?></small></li>
					<?php foreach ($gp_items as $gp_key => $gp_item):
						$gp_on = (($route ?? '') === $gp_key); ?>
						<li class="nav-item"><a class="nav-link gp-nav-item<?= $gp_on ? ' active gp-nav-active' : '' ?><?= !empty($gp_item[4]) ? ' ' . gp_e($gp_item[4]) : '' ?>" href="<?= gp_e($gp_item[3]) ?>" data-nav="<?= gp_e($gp_key) ?>"<?= $gp_on ? ' aria-current="page"' : '' ?>>
							<?= $gp_icon($gp_item[1]) ?><span class="gp-nav-label"><?= gp_e(gp_t($gp_item[0])) ?></span>
						</a></li>
					<?php endforeach; ?>
					</ul>
				</div>
			<?php endforeach; ?>
			</nav>
		</div>
	</aside>
	<div class="sidebar-backdrop gp-sidebar-backdrop" data-gp-sidebar-backdrop hidden></div>

	<main class="gp-main admin-main" id="main" tabindex="-1">
		<div class="container-fluid p-4 p-lg-4 gp-content">
<?php else: ?>
<div class="gp-shell gp-shell-bare">
<?php endif; ?>

		<?php
		// The role banner goes AFTER the page header (ui-audit UX-14): gp_page_header() leaves a marker for it; a view without the
		// helper gets it after its first header block (the element that holds the h1), or at the top when there is no h1.
		$gp_banner = '';
		if (!empty($user) && !$gp_bare && ($role ?? '') === 'demo') {
			$gp_banner = '<div class="gp-note gp-note-strong alert alert-warning" role="status" data-demo-banner><i class="bi bi-eye me-2" aria-hidden="true"></i>' . gp_e(gp_t('demo_banner')) . '</div>';
		} elseif (!empty($user) && !$gp_bare && ($role ?? '') === 'operator') {
			$gp_banner = '<div class="gp-note alert alert-secondary" role="status" data-role-banner><i class="bi bi-info-circle me-2" aria-hidden="true"></i>' . gp_e(gp_t('operator_banner')) . '</div>';
		}
		?>

		<?php
		// The view first: it draws the messages of its own sections (gp_msg). What is left (no section, or a section this page
		// does not show) is drawn here at the top, so a message is never lost. A page drawn without the sidebar (sign-in, the error pages)
		// places them itself with the marker <!--gp-msg-top-->.
		$gp_top = '';
		foreach (($flash ?? array()) as $gp_m) {
			if (!empty($gp_m['section']) && !empty($GLOBALS['gp_msg_drawn'][$gp_m['section']])) { continue; }
			$gp_top .= '<div class="gp-flash gp-flash-' . gp_e($gp_m['kind']) . ' alert ' . gp_e(gp_alert_class($gp_m['kind'])) . '" role="' . ($gp_m['kind'] === 'error' ? 'alert' : 'status') . '">' . gp_e($gp_m['message']) . '</div>';
		}
		$gp_top = $gp_top !== '' ? '<div class="gp-msg" id="msg-top" tabindex="-1" data-gp-msg>' . $gp_top . '</div>' : '';
		if (strpos($gp_view_html, '<!--gp-msg-top-->') !== false) { $gp_view_html = str_replace('<!--gp-msg-top-->', $gp_top, $gp_view_html); }
		else { echo $gp_top; }
		// A page that shows a country flag loads the flag stylesheet (one versioned file, cached for a year); the others never fetch it.
		if (!empty($GLOBALS['gp_flags_used']) && function_exists('gp_flags_css_url')): ?>
		<link rel="stylesheet" href="<?= gp_e(gp_flags_css_url()) ?>" data-flags>
		<?php endif;
		if ($gp_banner !== '') {
			if (strpos($gp_view_html, '<!--gp-after-header-->') !== false) {
				$gp_mk = strpos($gp_view_html, '<!--gp-after-header-->');
				$gp_view_html = substr_replace($gp_view_html, $gp_banner, $gp_mk, strlen('<!--gp-after-header-->'));
			} elseif (preg_match('/<h1\b.*?<\/h1>.*?<\/div>/s', $gp_view_html, $gp_hm, PREG_OFFSET_CAPTURE)) {
				$gp_at = $gp_hm[0][1] + strlen($gp_hm[0][0]);
				$gp_view_html = substr($gp_view_html, 0, $gp_at) . $gp_banner . substr($gp_view_html, $gp_at);
			} else {
				$gp_view_html = $gp_banner . $gp_view_html;
			}
		}
		echo $gp_view_html;
		?>

<?php if (!$gp_bare): $gp_ver = function_exists('gp_upd_version') ? gp_upd_version() : ''; ?>
		</div>
	</main>
	<footer class="admin-footer gp-footer">
		<div class="container-fluid"><p class="gp-help mb-0 text-muted"><?= gp_e(gp_t('footer_version')) ?>: <span class="gp-mono"><?= gp_e($gp_ver !== '' ? $gp_ver : gp_t('unknown')) ?></span></p></div>
	</footer>
</div>
<?php else: ?>
</div>
<?php endif; ?>

<script>
// Progressive enhancement only: every action on every page works with this
// block removed (the theme then simply follows the system setting). No framework, no bundler, no network call.
(function () {
	'use strict';
	// Theme switcher: light, dark, or follow the system (Auto). The choice lives in this browser (localStorage gp_theme) and is applied
	// before first paint by the head script; Metis' dark mode is data-bs-theme on <html> (2026.12.17). In Auto the page follows a
	// change of the system setting while it is open.
	(function () {
		var buttons = document.querySelectorAll('[data-theme-set]');
		var root = document.documentElement;
		var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
		var current = function () {
			try {
				var t = window.localStorage.getItem('gp_theme');
				return (t === 'light' || t === 'dark') ? t : 'system';
			} catch (e) { return 'system'; }
		};
		var apply = function (value) {
			if (value === 'system') { root.removeAttribute('data-theme'); root.setAttribute('data-bs-theme', mq && mq.matches ? 'dark' : 'light'); }
			else { root.setAttribute('data-theme', value); root.setAttribute('data-bs-theme', value); }
		};
		var show = function (value) {
			buttons.forEach(function (b) {
				var on = b.getAttribute('data-theme-set') === value;
				b.setAttribute('aria-pressed', on ? 'true' : 'false');
				b.classList.toggle('active', on);
			});
		};
		show(current());
		if (mq) {
			var follow = function () { if (current() === 'system') { apply('system'); } };
			if (mq.addEventListener) { mq.addEventListener('change', follow); } else if (mq.addListener) { mq.addListener(follow); }
		}
		buttons.forEach(function (button) {
			button.addEventListener('click', function () {
				var value = button.getAttribute('data-theme-set');
				try {
					if (value === 'system') { window.localStorage.removeItem('gp_theme'); }
					else { window.localStorage.setItem('gp_theme', value); }
				} catch (e) {}
				apply(value);
				show(value);
				var dd = button.closest ? button.closest('[data-gp-dropdown]') : null;
				if (dd) { dd.removeAttribute('open'); var sm = dd.querySelector('summary'); if (sm) { sm.focus(); } }
			});
		});
	})();
	// The sidebar button (Metis). Below 992 px the sidebar is a panel that slides in from the start edge: a modal while open (the focus
	// moves into it; Esc, the backdrop or a followed link closes it; the focus returns to the button). From 992 px the button switches the
	// sidebar between full and icons only (Metis .sidebar-collapsed), remembered in this browser (localStorage gp_sidebar). Without this
	// script the button stays hidden and the sidebar is drawn above the page on a phone (CSS: html:not(.gp-js)).
	(function () {
		var btn = document.querySelector('[data-gp-sidebar-toggle]'), side = document.getElementById('gp-sidebar'), back = document.querySelector('[data-gp-sidebar-backdrop]');
		var wrap = document.getElementById('admin-wrapper');
		if (!btn || !side || !back || !wrap) { return; }
		btn.hidden = false;
		var mq = window.matchMedia ? window.matchMedia('(max-width: 991.98px)') : null;
		var phone = function () { return !!(mq && mq.matches); };
		var isOpen = function () { return side.classList.contains('show'); };
		// Icons only: each link keeps its name as a tooltip (the label is hidden).
		var titles = function (mini) {
			side.querySelectorAll('.nav-link').forEach(function (a) {
				var l = a.querySelector('.gp-nav-label');
				if (mini && l) { a.setAttribute('title', l.textContent); } else { a.removeAttribute('title'); }
			});
		};
		var mini = function (on, save) {
			wrap.classList.toggle('sidebar-collapsed', on);
			btn.setAttribute('aria-expanded', on ? 'false' : 'true');
			titles(on);
			if (save) { try { if (on) { window.localStorage.setItem('gp_sidebar', 'mini'); } else { window.localStorage.removeItem('gp_sidebar'); } } catch (e) {} }
		};
		var set = function (on, refocus) {
			side.classList.toggle('show', on);
			back.classList.toggle('show', on);
			back.hidden = !on;
			btn.setAttribute('aria-expanded', on ? 'true' : 'false');
			document.documentElement.classList.toggle('gp-sidebar-open', on);
			if (on) { side.setAttribute('role', 'dialog'); side.setAttribute('aria-modal', 'true'); var f = side.querySelector('a[aria-current], a'); if (f) { f.focus(); } }
			else { side.removeAttribute('role'); side.removeAttribute('aria-modal'); if (refocus) { btn.focus(); } }
		};
		if (phone()) { btn.setAttribute('aria-expanded', 'false'); } else { mini(wrap.classList.contains('sidebar-collapsed'), false); }
		btn.addEventListener('click', function () {
			if (phone()) { set(!isOpen(), false); } else { mini(!wrap.classList.contains('sidebar-collapsed'), true); }
		});
		back.addEventListener('click', function () { set(false, true); });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && isOpen()) { e.preventDefault(); set(false, true); } });
		side.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('a') && isOpen()) { set(false, false); } });
		if (mq && mq.addEventListener) {
			mq.addEventListener('change', function (e) {
				if (e.matches) { wrap.classList.remove('sidebar-collapsed'); titles(false); btn.setAttribute('aria-expanded', 'false'); }
				else {
					if (isOpen()) { set(false, false); }
					var m = false; try { m = window.localStorage.getItem('gp_sidebar') === 'mini'; } catch (x) {}
					mini(m, false);
				}
			});
		}
	})();
	// The header menus (theme, user) are <details>: they open and close without this. The script closes an open one on a click outside
	// it, on Esc (the focus goes back to its button) and when another opens.
	(function () {
		var menus = document.querySelectorAll('[data-gp-dropdown]');
		if (!menus.length) { return; }
		var closeAll = function (except) { menus.forEach(function (m) { if (m !== except) { m.removeAttribute('open'); } }); };
		menus.forEach(function (m) { m.addEventListener('toggle', function () { if (m.open) { closeAll(m); } }); });
		document.addEventListener('click', function (e) { if (!(e.target.closest && e.target.closest('[data-gp-dropdown]'))) { closeAll(null); } });
		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Escape') { return; }
			menus.forEach(function (m) { if (m.open) { m.removeAttribute('open'); var s = m.querySelector('summary'); if (s) { s.focus(); } } });
		});
	})();
	// Row menus (2026.12.20): the "…" menu of a table row (gp_row_menu() in ui.php, <details data-gp-dropdown data-row-menu>). The script
	// above closes it like the header menus (Esc, a click outside, another menu opening). While one is open, this one:
	//  - places its list with position: fixed next to its button (its end edge under the button's, below it or above it when there is no
	//    room, kept inside the window): a table scrolls sideways in its own box, which would cut off a list placed inside it. The list
	//    follows the button when the page or the table scrolls, and the menu closes once the button is out of sight;
	//  - ArrowDown / ArrowUp move through the entries (on the button they open the menu at the first / last one), Home / End go to the
	//    first / last entry, and moving the focus out of the menu (Tab) closes it.
	// Without the script the list opens under its button, inside the table's box.
	(function () {
		var menus = Array.prototype.slice.call(document.querySelectorAll('[data-row-menu]'));
		if (!menus.length) { return; }
		var head = document.querySelector('header.admin-header');
		var parts = function (d) { return { s: d.querySelector(':scope > summary'), m: d.querySelector(':scope > .dropdown-menu') }; };
		var place = function (d) {
			var p = parts(d);
			if (!p.s || !p.m) { return; }
			if (!d.open) { ['position', 'top', 'left', 'right', 'margin'].forEach(function (k) { p.m.style.removeProperty(k); }); return; }
			// The <details> box, not the button: it is the button's box at rest. A Metis button lifts 1 px on hover (a transform with a
			// 0.2 s transition), so the button's own rectangle moves while the menu opens under the pointer.
			var b = d.getBoundingClientRect();
			var vw = document.documentElement.clientWidth, vh = window.innerHeight || document.documentElement.clientHeight;
			var top0 = head ? Math.max(0, head.getBoundingClientRect().bottom) : 0;
			var box = d.closest('.table-responsive, .gp-table-wrap'), bb = box ? box.getBoundingClientRect() : null;
			if (b.bottom <= top0 || b.top >= vh || (bb && (b.right <= bb.left || b.left >= bb.right))) { d.removeAttribute('open'); return; }
			p.m.style.position = 'fixed'; p.m.style.margin = '0'; p.m.style.right = 'auto';
			var w = p.m.offsetWidth, h = p.m.offsetHeight;
			var left = getComputedStyle(d).direction === 'rtl' ? b.left : b.right - w;
			left = Math.min(Math.max(8, left), Math.max(8, vw - w - 8));
			var top = b.bottom + 4;
			if (top + h > vh - 8 && b.top - 4 - h >= top0 + 8) { top = b.top - 4 - h; }
			p.m.style.left = Math.round(left) + 'px';
			p.m.style.top = Math.round(top) + 'px';
		};
		var entries = function (d) {
			return Array.prototype.filter.call(d.querySelectorAll(':scope > .dropdown-menu .dropdown-item'), function (e) { return !e.disabled && e.getClientRects().length > 0; });
		};
		menus.forEach(function (d) {
			d.addEventListener('toggle', function () { place(d); });
			d.addEventListener('keydown', function (e) {
				if (['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(e.key) < 0 || e.altKey || e.ctrlKey || e.metaKey) { return; }
				var onBtn = e.target === parts(d).s;
				if (!d.open) {
					if (!onBtn || (e.key !== 'ArrowDown' && e.key !== 'ArrowUp')) { return; }
					d.setAttribute('open', '');
					place(d);
				}
				var list = entries(d);
				if (!list.length) { return; }
				e.preventDefault();
				var i = list.indexOf(document.activeElement), n;
				if (e.key === 'Home') { n = 0; } else if (e.key === 'End') { n = list.length - 1; }
				else if (e.key === 'ArrowDown') { n = i < 0 ? 0 : (i + 1) % list.length; }
				else { n = i < 0 ? list.length - 1 : (i - 1 + list.length) % list.length; }
				list[n].focus();
			});
			// The focus went to something outside the menu (Tab, Shift+Tab): close it. A click on the page is the outside click above.
			d.addEventListener('focusout', function (e) { if (d.open && e.relatedTarget && !d.contains(e.relatedTarget)) { d.removeAttribute('open'); } });
		});
		var again = function () { menus.forEach(function (d) { if (d.open) { place(d); } }); };
		window.addEventListener('scroll', again, true);
		window.addEventListener('resize', again);
	})();
	// Read-only roles: a form that the server would answer with 403 gets its buttons disabled. This is only courtesy:
	// the permission map in panel/acl.php is what protects, and it is checked on the server for every request.
	if (document.body.hasAttribute('data-readonly')) {
		document.querySelectorAll('main form[method=post], main form[method=POST]').forEach(function (form) {
			if (form.hasAttribute('data-allow')) { return; }
			form.querySelectorAll('button, input[type=submit], input[type=file]').forEach(function (b) { b.disabled = true; });
			form.setAttribute('aria-disabled', 'true');
		});
	}
	// Confirm dialogs for anything destructive or site-wide.
	// Settings > CAPTCHA: redraw the sample image with the values typed in the form (nothing is saved).
	(function () {
		var img = document.getElementById('cap-preview'), btn = document.getElementById('cap-preview-btn');
		if (!img || !btn) { return; }
		var keys = ['level', 'length', 'charset', 'warp', 'noise', 'overlap'];
		btn.addEventListener('click', function () {
			var q = ['r=captcha_preview', '_=' + Date.now()], i, el;
			for (i = 0; i < keys.length; i++) {
				el = document.querySelector('[name="f[captcha.' + keys[i] + ']"]');
				if (el && el.value !== '') { q.push(keys[i] + '=' + encodeURIComponent(el.value)); }
			}
			img.src = 'index.php?' + q.join('&');
		});
	})();
	// Delegated (2026.11.54): a form that arrives later (a Request log Details panel) asks the same way.
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (form && form.hasAttribute && form.hasAttribute('data-confirm') && !window.confirm(form.getAttribute('data-confirm'))) {
			event.preventDefault();
		}
	});
	// One form behaviour everywhere (2026.11.51, Round 8 P2). Every POST form in the page body:
	//  - locks while it is being sent (ui-audit F-13): the pressed button is disabled and a second press is ignored. A form a confirm
	//    dialog stopped is not locked. Back / forward from the cache unlocks it.
	//  - a form marked data-gp-form warns before the page is left with unsaved changes (F-12): its fields are compared with what they
	//    were when the page opened; sending the form itself never warns.
	// The server stays the authority: it validates everything again and answers a repeated POST like any other.
	(function () {
		var forms = Array.prototype.slice.call(document.querySelectorAll('main form'));
		var post = forms.filter(function (f) { return (f.getAttribute('method') || '').toLowerCase() === 'post'; });
		var sending = false;
		var snap = function (f) {
			var out = [];
			Array.prototype.forEach.call(f.elements, function (el) {
				if (!el.name || el.type === 'hidden' || el.type === 'submit' || el.type === 'button' || el.type === 'file' || el.type === 'password') { return; }
				out.push(el.name + '=' + ((el.type === 'checkbox' || el.type === 'radio') ? (el.checked ? '1' : '0') : el.value));
			});
			return out.join('\n');
		};
		var watched = forms.filter(function (f) { return f.hasAttribute('data-gp-form') && f.getAttribute('aria-disabled') !== 'true'; }).map(function (f) { return [f, snap(f)]; });
		// Delegated (2026.11.54): forms that arrive later (a Request log Details panel) lock the same way.
		var isPost = function (f) { return !!f && f.tagName === 'FORM' && (f.getAttribute('method') || '').toLowerCase() === 'post' && !!f.closest('main'); };
		document.addEventListener('submit', function (e) {
			var form = e.target;
			if (!isPost(form) || form.hasAttribute('data-no-lock')) { return; }
			(function () {
				if (e.defaultPrevented) { return; }
				if (form.getAttribute('data-gp-sending') === '1') { e.preventDefault(); return; }   // a second press while the first is on its way
				sending = true;
				var b = e.submitter || null;
				// After every other submit handler had its say (a confirm dialog may still cancel it): lock only a submit that goes ahead.
				// The form data is already built at that point, so the disabled button's name and value are sent.
				window.setTimeout(function () {
					if (e.defaultPrevented) { sending = false; return; }
					form.setAttribute('data-gp-sending', '1');
					form.setAttribute('aria-busy', 'true');
					if (b) { b.disabled = true; b.classList.add('gp-btn-busy'); }
				}, 0);
			})();
		});
		window.addEventListener('pageshow', function (e) {
			if (!e.persisted) { return; }
			sending = false;
			Array.prototype.filter.call(document.querySelectorAll('main form'), isPost).forEach(function (form) {
				form.removeAttribute('data-gp-sending'); form.removeAttribute('aria-busy');
				form.querySelectorAll('.gp-btn-busy').forEach(function (b) { b.disabled = false; b.classList.remove('gp-btn-busy'); });
			});
		});
		window.addEventListener('beforeunload', function (e) {
			if (sending) { return; }
			for (var i = 0; i < watched.length; i++) {
				if (snap(watched[i][0]) !== watched[i][1]) { e.preventDefault(); e.returnValue = ''; return ''; }
			}
		});
		// A refused save: the summary at the top of the form takes the focus, so a screen reader reads it and Tab continues into the form.
		var sum = document.querySelector('main [data-error-summary]');
		if (sum && !window.location.hash) { sum.focus(); }
	})();
	// A link to a place inside a closed <details> (UX-16: a dashboard alert pointing at the Redis card in Details): open every closed
	// <details> around the target, then bring it into view. Runs on load and when only the #part of the address changes.
	(function () {
		var openTo = function () {
			var id = decodeURIComponent(window.location.hash.replace(/^#/, ''));
			if (!/^[A-Za-z][A-Za-z0-9_-]{0,63}$/.test(id)) { return; }
			var t = document.getElementById(id), d = t, opened = false;
			while (d && d !== document.body) {
				if (d.tagName === 'DETAILS' && !d.open) { d.open = true; opened = true; }
				d = d.parentElement;
			}
			if (t && opened) { t.scrollIntoView(); }
		};
		openTo();
		window.addEventListener('hashchange', openTo);
	})();
	// Clean filter URLs (2026.11.47): a GET form leaves its empty fields out of the address, and an operator (<key>_op) goes only with a
	// value in its field and not when it is the default (the first choice). The fields are disabled for the moment of the submit (a
	// disabled field is not sent) and enabled again right after. Without this script the server ignores empty fields the same way.
	(function () {
		var valOf = function (x) { return x && typeof x.value === 'string' ? x.value : ''; };
		document.querySelectorAll('form').forEach(function (form) {
			if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get' || form.hasAttribute('data-keep-empty')) { return; }
			form.addEventListener('submit', function (event) {
				if (event.defaultPrevented) { return; }
				var off = [];
				Array.prototype.forEach.call(form.elements, function (el) {
					if (!el.name || el.disabled || /^(submit|button|reset|checkbox|radio|file)$/.test(el.type || '')) { return; }
					var drop;
					if (/_op$/.test(el.name)) {
						var field = form.elements[el.name.slice(0, -3)];
						drop = valOf(field).trim() === '' || (el.options && el.options.length > 0 && el.options[0].value === el.value);
					} else {
						drop = String(el.value).trim() === '';
					}
					if (drop) { el.disabled = true; off.push(el); }
				});
				setTimeout(function () { off.forEach(function (el) { el.disabled = false; }); }, 0);
			});
		});
	})();
	// Expandable log rows.
	document.querySelectorAll('[data-toggle]').forEach(function (button) {
		button.addEventListener('click', function () {
			var target = document.getElementById(button.getAttribute('data-toggle'));
			if (!target) { return; }
			var hidden = target.hasAttribute('hidden');
			if (hidden) { target.removeAttribute('hidden'); }
			else { target.setAttribute('hidden', ''); }
			button.setAttribute('aria-expanded', hidden ? 'true' : 'false');
		});
	});
	// Request log Details (2026.11.54, ui-roadmap D5): the panel is not in the page. The link (which opens the row on a page of its own
	// without this script) becomes a button that fetches the panel once (frag=1, same origin, the session cookie), shows it in place and
	// then only toggles it. A redirect (the session ended) or an error says so in the panel and is tried again on the next press.
	// window.gpLogDetails(root) (2026.12.18): also for the rows the index search adds without a page load (Apply, Load more).
	var gpDetailFetch = function (src) {
		return fetch(src, { credentials: 'same-origin', headers: { 'Accept': 'text/html' }, redirect: 'follow' }).then(function (r) {
			return r.text().then(function (t) { return { ok: r.ok || r.status === 404, status: r.status, redirected: r.redirected, t: t }; });
		});
	};
	window.gpLogDetails = function (root) { (root || document).querySelectorAll('a[data-log-detail]').forEach(function (a) {
		var panel = document.getElementById(a.getAttribute('data-log-detail'));
		if (!panel) { return; }
		var b = document.createElement('button');
		b.type = 'button';
		b.className = a.className;
		b.innerHTML = a.innerHTML;
		b.setAttribute('aria-expanded', 'false');
		b.setAttribute('aria-controls', panel.id);
		b.setAttribute('data-log-detail', panel.id);
		var src = a.getAttribute('data-src'), loaded = false, busy = false;
		var L = document.getElementById('gp-logs-l10n');
		var say = function (k) { var t = L ? L.getAttribute('data-' + k) : ''; panel.innerHTML = ''; var p = document.createElement('p'); p.className = 'gp-help'; p.setAttribute('role', k === 'error' ? 'alert' : 'status'); p.textContent = t || ''; panel.appendChild(p); };
		b.addEventListener('click', function () {
			var open = panel.hasAttribute('hidden');
			if (open) { panel.removeAttribute('hidden'); } else { panel.setAttribute('hidden', ''); }
			b.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (!open || loaded || busy) { return; }
			busy = true;
			panel.setAttribute('aria-busy', 'true');
			say('loading');
			gpDetailFetch(src).then(function (r) {
				busy = false; panel.removeAttribute('aria-busy');
				if (!r.ok || r.redirected) { say('error'); return; }
				panel.innerHTML = r.t;               // the panel's own markup, rendered (and escaped) by the server like the page
				loaded = true;
				if (window.gpTips) { window.gpTips(panel); }
			}).catch(function () { busy = false; panel.removeAttribute('aria-busy'); say('error'); });
		});
		a.parentNode.replaceChild(b, a);
	}); };
	window.gpLogDetails(document);
	// The index search's Details panel is built from the index; "Load the full original line" (data-lx-raw) replaces it in place with the
	// panel of the original JSONL line. Without this script the link opens that panel on a page of its own.
	document.addEventListener('click', function (e) {
		var a = e.target.closest ? e.target.closest('a[data-lx-raw]') : null;
		var panel = a ? a.closest('[data-logs="detail"]') : null;
		if (!a || !panel || a.getAttribute('aria-disabled') === 'true') { return; }
		e.preventDefault();
		a.setAttribute('aria-disabled', 'true');
		panel.setAttribute('aria-busy', 'true');
		var L = document.getElementById('gp-logs-l10n');
		var fail = function () {
			panel.removeAttribute('aria-busy'); a.removeAttribute('aria-disabled');
			var p = document.createElement('p'); p.className = 'gp-help'; p.setAttribute('role', 'alert'); p.textContent = L ? L.getAttribute('data-error') : '';
			a.parentNode.appendChild(p);
		};
		gpDetailFetch(a.getAttribute('data-lx-raw')).then(function (r) {
			if (!r.ok || r.redirected) { fail(); return; }
			panel.removeAttribute('aria-busy');
			// The line is gone (its day was removed or changed): the server's message goes under the link, the index panel stays.
			if (r.status === 404) { var w = document.createElement('div'); w.innerHTML = r.t; a.parentNode.appendChild(w); a.remove(); return; }
			panel.innerHTML = r.t;                     // rendered and escaped by the server, like the panel it replaces
			if (window.gpTips) { window.gpTips(panel); }
			var h = panel.querySelector('[data-lx="raw"] h3');
			if (h) { h.setAttribute('tabindex', '-1'); try { h.focus({ preventScroll: true }); } catch (x) { h.focus(); } }
		}).catch(fail);
	});
	// A cut value in a table (gp_trunc): a tap or Enter shows the full value, a second one cuts it again. aria-label always has it whole.
	document.addEventListener('click', function (e) {
		var t = e.target.closest ? e.target.closest('[data-gp-trunc]') : null;
		if (!t) { return; }
		if (!t.hasAttribute('data-gp-cut')) { t.setAttribute('data-gp-cut', t.textContent); }
		var full = t.getAttribute('aria-expanded') !== 'true';
		t.textContent = full ? t.getAttribute('data-gp-trunc') : t.getAttribute('data-gp-cut');
		t.setAttribute('aria-expanded', full ? 'true' : 'false');
	});
	// A one-line cell cut by CSS (gp_route_query_html, Live's Route / query): a tap or Enter shows it whole, a second one cuts it again.
	document.addEventListener('click', function (e) {
		var t = e.target.closest ? e.target.closest('[data-gp-wrap]') : null;
		if (!t) { return; }
		e.stopPropagation();
		t.setAttribute('aria-expanded', t.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
	}, true);
	// Collapsible lists that start open on wide screens and closed on a phone (the dashboard's alert list).
	document.querySelectorAll('details[data-open-wide]').forEach(function (d) {
		if (window.matchMedia && window.matchMedia('(min-width: 768px)').matches) { d.setAttribute('open', ''); }
	});
	// Tabs: the markup already contains every panel, stacked. With the script the
	// strip appears, only the active panel shows, the arrow keys move between tabs
	// (role=tablist), and the URL hash (#group-tab) remembers the tab. A server-side
	// error opens the tab that holds the first error (data-open) over the hash.
	document.querySelectorAll('[data-tabs]').forEach(function (box) {
		var group = box.getAttribute('data-tabs');
		var tabs = Array.prototype.slice.call(box.querySelectorAll(':scope > .gp-tablist > [role=tab]'));
		var panels = Array.prototype.slice.call(box.querySelectorAll(':scope > [role=tabpanel]'));
		if (!tabs.length) { return; }
		box.classList.add('gp-tabs-on');
		var picker = box.querySelector(':scope > [data-tabselect]');      // the phone's <select> of a side menu (NAV-3)
		var select = function (id, focus, remember) {
			var found = false;
			tabs.forEach(function (t) { if (t.getAttribute('data-tab') === id) { found = true; } });
			if (!found) { id = tabs[0].getAttribute('data-tab'); }
			tabs.forEach(function (t) {
				var on = t.getAttribute('data-tab') === id;
				t.setAttribute('aria-selected', on ? 'true' : 'false');
				t.setAttribute('tabindex', on ? '0' : '-1');
				t.classList.toggle('active', on);                  // Bootstrap's nav-link look follows the selection
				if (on && focus) { t.focus(); }
			});
			panels.forEach(function (p) {
				if (p.getAttribute('data-panel') === id) {
					// A panel sent as <template data-gp-lazy> (PF-3, the dashboard's 7-day chart) is drawn the first time it opens.
					var lazy = p.querySelector(':scope > template[data-gp-lazy]');
					if (lazy) { lazy.replaceWith(lazy.content); }
					p.removeAttribute('hidden');
				} else { p.setAttribute('hidden', ''); }
			});
			if (picker) { picker.value = id; }
			if (remember) { try { window.history.replaceState(null, '', '#' + group + '-' + id); } catch (e) {} }
			document.dispatchEvent(new CustomEvent('gp-tabchange', { detail: { group: group, tab: id } }));
		};
		// The hash names a tab (#<group>-<tab>), or an element inside one of the panels (#f-challenge-observe_tokens): then that panel
		// opens and the element is scrolled into view (ui-audit NAV-2).
		var deep = null;
		var fromHash = function () {
			var h = window.location.hash.replace(/^#/, '');
			deep = null;
			if (h.indexOf(group + '-') === 0) { return h.slice(group.length + 1); }
			var el = h ? document.getElementById(h) : null;
			var p = el && el.closest ? el.closest('[role=tabpanel]') : null;
			if (p && p.parentElement === box) { deep = el; return p.getAttribute('data-panel'); }
			return '';
		};
		var reveal = function () { if (deep) { deep.scrollIntoView({ block: 'center' }); } };
		var msg = box.querySelector(':scope > [role=tabpanel] [data-gp-msg]');       // a message in context: show its tab
		var first = box.getAttribute('data-open') || (msg ? msg.closest('[role=tabpanel]').getAttribute('data-panel') : '') || fromHash() || tabs[0].getAttribute('data-tab');
		select(first, false, false);
		if (!box.getAttribute('data-open') && !msg) { reveal(); }
		if (picker) { picker.addEventListener('change', function () { select(picker.value, false, true); }); }
		tabs.forEach(function (t, i) {
			t.addEventListener('click', function () { select(t.getAttribute('data-tab'), false, true); });
			t.addEventListener('keydown', function (e) {
				var to = -1;
				if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { to = (i + 1) % tabs.length; }
				else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') { to = (i + tabs.length - 1) % tabs.length; }
				else if (e.key === 'Home') { to = 0; }
				else if (e.key === 'End') { to = tabs.length - 1; }
				if (to >= 0) { e.preventDefault(); select(tabs[to].getAttribute('data-tab'), true, true); }
			});
		});
		window.addEventListener('hashchange', function () { var id = fromHash(); if (id) { select(id, false, false); reveal(); } });
	});
	// "Never-check list" is a shortcut to Settings > Never-check list and honeypot (#set-paths): while that section is open it is the
	// highlighted menu item, not Settings (ui-audit NAV-1). The route stays settings.
	(function () {
		var items = function (key) {
			return Array.prototype.filter.call(document.querySelectorAll('.gp-nav-item'), function (a) { return a.getAttribute('data-nav') === key; });
		};
		var ex = items('exempt'), st = items('settings');
		if (!ex.length || !document.querySelector('[data-tabs=set]')) { return; }
		var mark = function (list, on) {
			list.forEach(function (a) {
				a.classList.toggle('gp-nav-active', on);
				if (a.classList.contains('nav-link')) { a.classList.toggle('active', on); }
				if (on) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); }
			});
		};
		var sync = function () {
			var t = document.querySelector('[data-tabs=set] > .gp-tablist > [aria-selected=true]');
			var on = !!t && t.getAttribute('data-tab') === 'paths';
			mark(ex, on); mark(st, !on);
		};
		sync();
		document.addEventListener('gp-tabchange', sync);
	})();
	// Help tooltips: hover and keyboard focus work in CSS alone. A tap toggles the
	// bubble, Esc or a tap anywhere else closes it, and the bubble is nudged back
	// inside the screen when it would be cut off at an edge.
	(function () {
		var tips = document.querySelectorAll('.gp-tip');            // refreshed by window.gpTips() when a block of markup arrives later
		// The bubble is position:fixed and placed from the button's rectangle, so a scrolling table or a card with overflow can never
		// clip it: below the button, flipped above when there is no room, and kept inside the screen sideways.
		var place = function (tip) {
			var box = tip.querySelector('.gp-tip-box');
			var btn = tip.querySelector('.gp-tip-btn');
			if (!box || !btn) { return; }
			var b = btn.getBoundingClientRect();
			var vw = document.documentElement.clientWidth, vh = window.innerHeight || document.documentElement.clientHeight;
			var w = box.offsetWidth, h = box.offsetHeight;
			var left = Math.min(Math.max(8, b.left), Math.max(8, vw - w - 8));
			var top = b.bottom + 4;
			if (top + h > vh - 8 && b.top - 4 - h >= 8) { top = b.top - 4 - h; }
			box.style.left = Math.round(left) + 'px';
			box.style.top = Math.round(top) + 'px';
		};
		var closeAll = function (except) {
			tips.forEach(function (t) { if (t !== except) { t.classList.remove('gp-open'); } });
		};
		var bindTip = function (tip) {
			if (tip.hasAttribute('data-gp-tip-on')) { return; }
			tip.setAttribute('data-gp-tip-on', '1');
			var btn = tip.querySelector('.gp-tip-btn');
			if (!btn) { return; }
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				e.stopPropagation();
				closeAll(tip);
				tip.classList.toggle('gp-open');
				place(tip);
			});
			tip.addEventListener('mouseenter', function () { place(tip); });
			btn.addEventListener('focus', function () { place(tip); });
			tip.addEventListener('mouseleave', function () { tip.classList.remove('gp-esc'); });
			tip.addEventListener('mouseenter', function () { tip.classList.remove('gp-esc'); });
			tip.addEventListener('focusin', function () { tip.classList.remove('gp-esc'); });
		};
		tips.forEach(bindTip);
		window.gpTips = function (root) { (root || document).querySelectorAll('.gp-tip').forEach(bindTip); tips = document.querySelectorAll('.gp-tip'); };
		document.addEventListener('click', function (e) { if (!e.target.closest || !e.target.closest('.gp-tip')) { closeAll(null); } });
		window.addEventListener('scroll', function () { closeAll(null); }, true);     // a fixed bubble would stay behind a scrolled button
		window.addEventListener('resize', function () { closeAll(null); });
		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Escape') { return; }
			closeAll(null);
			tips.forEach(function (t) { t.classList.add('gp-esc'); });
			// RA-17: the bubble hides (gp-esc) and focus STAYS on the help button; blurring it dropped focus to <body>.
		});
	})();
	// "Share link": copy the absolute filter URL; without clipboard access the link
	// simply opens as a normal link.
	document.querySelectorAll('[data-copy-link]').forEach(function (a) {
		a.addEventListener('click', function (e) {
			if (!navigator.clipboard || !navigator.clipboard.writeText) { return; }
			e.preventDefault();
			navigator.clipboard.writeText(new URL(a.getAttribute('href'), window.location.href).href).then(function () {
				var t = a.textContent; a.textContent = '\u2713'; window.setTimeout(function () { a.textContent = t; }, 1200);
			}, function () { window.location.href = a.href; });
		});
	});
	// A message in context: bring the first one into view and move focus to it (also when the page was not reached through the
	// #msg-... fragment, e.g. a form re-drawn with its errors after a refused save). Without JS the fragment still scrolls.
	(function () {
		var m = document.querySelector('[data-gp-msg]');
		if (!m) { return; }
		var r = m.getBoundingClientRect();
		if (r.top < 0 || r.bottom > (window.innerHeight || document.documentElement.clientHeight)) { m.scrollIntoView({ block: 'center' }); }
		try { m.focus({ preventScroll: true }); } catch (e) { m.focus(); }
	})();
	// Multi-select pick lists (data-gp-ms): the text input stays the source of truth (it is what the form submits and what works
	// without JavaScript); the checkboxes mirror its comma list and write back to it. Esc or a click outside closes the list.
	(function () {
		var boxes = document.querySelectorAll('[data-gp-ms]');
		var split = function (t) { return t.split(',').map(function (x) { return x.trim(); }).filter(function (x) { return x !== ''; }); };
		var closeAll = function (except) {
			boxes.forEach(function (b) {
				if (b === except) { return; }
				var p = b.querySelector('[data-gp-ms-panel]'), t = b.querySelector('[data-gp-ms-toggle]');
				if (p && !p.hidden) { p.hidden = true; if (t) { t.setAttribute('aria-expanded', 'false'); } }
			});
		};
		boxes.forEach(function (box) {
			var input = box.querySelector('input[type=text]');
			var toggle = box.querySelector('[data-gp-ms-toggle]');
			var panel = box.querySelector('[data-gp-ms-panel]');
			if (!input || !toggle || !panel) { return; }
			var checks = panel.querySelectorAll('input[type=checkbox]');
			var fromInput = function () {
				var have = split(input.value).map(function (x) { return x.toLowerCase(); });
				checks.forEach(function (c) { c.checked = have.indexOf(c.value.toLowerCase()) !== -1; });
			};
			var toInput = function () {
				var keep = split(input.value).filter(function (x) {
					return !Array.prototype.some.call(checks, function (c) { return c.value.toLowerCase() === x.toLowerCase(); });
				});
				var picked = [];
				checks.forEach(function (c) { if (c.checked) { picked.push(c.value); } });
				input.value = picked.concat(keep).join(',');
			};
			var setOpen = function (open) {
				panel.hidden = !open;
				toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
				if (open) { closeAll(box); fromInput(); }
			};
			// A long list has a search box: it hides the options whose text does not contain what is typed.
			var search = panel.querySelector('[data-gp-ms-search]');
			if (search) {
				search.addEventListener('input', function () {
					var t = search.value.trim().toLowerCase();
					panel.querySelectorAll('.gp-ms-opt').forEach(function (o) { o.hidden = t !== '' && o.textContent.toLowerCase().indexOf(t) === -1; });
				});
			}
			toggle.hidden = false;
			box.classList.add('gp-ms-on');                  // the button sits inside the text box; leave room for it
			toggle.addEventListener('click', function () { setOpen(panel.hidden); });
			checks.forEach(function (c) { c.addEventListener('change', toInput); });
			input.addEventListener('input', fromInput);
			box.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && !panel.hidden) { e.preventDefault(); setOpen(false); toggle.focus(); }
			});
			fromInput();
		});
		document.addEventListener('click', function (e) {
			var own = e.target && e.target.closest ? e.target.closest('[data-gp-ms]') : null;
			closeAll(own);                                   // every list except the one that was clicked in
		});
	})();
	// The filter bar (form[data-fbar], panel/filters.php gp_fbar_html): on a phone the fields open in a full-screen drawer from the
	// "Filters (N)" button, with Apply and Clear pinned to its foot; Esc, Close or Apply closes it. Wider screens never see the button
	// (CSS), and without JavaScript the fields simply stay in the page.
	document.querySelectorAll('form[data-fbar]').forEach(function (form) {
		var sheet = form.querySelector('[data-fbar-sheet]'), open = form.querySelector('[data-fbar-open]'), close = form.querySelector('[data-fbar-close]');
		if (!sheet || !open || !close) { return; }
		form.classList.add('gp-fbar-js');
		open.hidden = false;
		var isOpen = function () { return sheet.classList.contains('is-open'); };
		var set = function (on, refocus) {
			sheet.classList.toggle('is-open', on);
			open.setAttribute('aria-expanded', on ? 'true' : 'false');
			document.documentElement.classList.toggle('gp-fbar-locked', on);
			if (on) { sheet.setAttribute('role', 'dialog'); sheet.setAttribute('aria-modal', 'true'); close.focus(); }
			else { sheet.setAttribute('role', 'group'); sheet.removeAttribute('aria-modal'); if (refocus) { open.focus(); } }
		};
		open.addEventListener('click', function () { set(true); });
		close.addEventListener('click', function () { set(false, true); });
		sheet.addEventListener('keydown', function (e) { if (e.key === 'Escape' && isOpen() && !e.defaultPrevented) { e.preventDefault(); set(false, true); } });
		form.addEventListener('submit', function () { if (isOpen()) { set(false, false); } });
		var mq = window.matchMedia ? window.matchMedia('(max-width: 639px)') : null;
		if (mq && mq.addEventListener) { mq.addEventListener('change', function (e) { if (!e.matches && isOpen()) { set(false, false); } }); }
	});
	// Saved filters (data-sf-form): the filter saved is the one in the address bar at the moment of the click (Live traffic changes
	// it without reloading the page); the server keeps only that page's filter keys.
	document.querySelectorAll('form[data-sf-form]').forEach(function (form) {
		form.addEventListener('submit', function () {
			var q = form.querySelector('[data-sf-q]');
			if (q && window.location.search) { q.value = window.location.search.replace(/^\?/, ''); }
		});
	});
	// Upload size check (data-gp-max-bytes on a file input): the web server answers a body over ITS limit with its own error page,
	// which the panel never sees, so the size is checked here before anything is sent. The message text comes from the page
	// (data-gp-too-big, with {size} and {max} placeholders); without JavaScript the server-side checks still apply.
	document.querySelectorAll('input[type=file][data-gp-max-bytes]').forEach(function (input) {
		var max = parseInt(input.getAttribute('data-gp-max-bytes'), 10);
		var form = input.form;
		var msg = form ? form.querySelector('[data-gp-upload-msg]') : null;
		var send = form ? form.querySelector('[data-gp-upload-send]') : null;
		var mib = function (n) { return (n / 1048576).toFixed(1) + ' MiB'; };
		var check = function () {
			var f = input.files && input.files[0];
			var big = !!(f && max > 0 && f.size > max);
			if (msg) {
				msg.hidden = !big;
				msg.textContent = big ? (input.getAttribute('data-gp-too-big') || '').replace('{size}', mib(f.size)).replace('{max}', mib(max)) : '';
			}
			if (send) { send.disabled = big; }
			if (big) { input.value = ''; if (msg) { msg.setAttribute('role', 'alert'); } }
		};
		input.addEventListener('change', check);
		if (form) { form.addEventListener('submit', function (e) { check(); if (send && send.disabled) { e.preventDefault(); } }); }
	});
	// Live slider read-outs on the replay page.
	document.querySelectorAll('input[type=range][data-output]').forEach(function (input) {
		var out = document.getElementById(input.getAttribute('data-output'));
		if (!out) { return; }
		var sync = function () { out.textContent = input.value; };
		input.addEventListener('input', sync);
		sync();
	});
})();
</script>
</body>
</html>
