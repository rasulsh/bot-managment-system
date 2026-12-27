<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<!doctype html>
<html lang="en" dir="ltr" data-mode="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
<meta name="color-scheme" content="light dark">
<script>
// Apply the saved theme before the first paint, so there is no flash: data-mode on <html> is light or dark. The choice is stored
// as (localStorage gp_theme: light | dark; nothing saved = Auto). Auto follows the system setting; the script at the end of the
// page keeps following it when the system setting changes. data-theme stays set for a saved choice, as before.
(function () {
	var d = document.documentElement, t = null;
	try { t = window.localStorage.getItem('gp_theme'); } catch (e) {}
	d.className += ' gp-js';
	if (t === 'light' || t === 'dark') { d.setAttribute('data-theme', t); }
	else { t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light'; }
	d.setAttribute('data-mode', t);
})();
</script>
<title><?= gp_e(gp_t('app_name')) ?> — <?= gp_e(gp_t('app_sub')) ?></title>
<?php $gp_view = isset($view_file) ? basename((string)$view_file, '.php') : ''; ?>
<link rel="stylesheet" href="<?= gp_e(gp_asset_url('panel.css')) ?>">
<style>
/* The fonts are declared here, not in the stylesheets: their URLs carry the same version query string as the stylesheets.
 * Outfit for Latin; Vazirmatn only for Arabic script (unicode-range), so Persian text in paths, product names and User-Agents renders in it
 * inside any table. */
@font-face { font-family: 'Outfit'; src: url('<?= gp_e(gp_asset_url('outfit-latin.woff2')) ?>') format('woff2'); font-weight: 100 900; font-style: normal; font-display: swap; unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }
@font-face { font-family: 'Outfit'; src: url('<?= gp_e(gp_asset_url('outfit-latin-ext.woff2')) ?>') format('woff2'); font-weight: 100 900; font-style: normal; font-display: swap; unicode-range: U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF; }
@font-face { font-family: 'Vazirmatn'; src: url('<?= gp_e(gp_asset_url('vazirmatn-regular.woff2')) ?>') format('woff2'); font-weight: 400; font-style: normal; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-08FF, U+200C-200F, U+FB50-FDFF, U+FE70-FEFE; }
@font-face { font-family: 'Vazirmatn'; src: url('<?= gp_e(gp_asset_url('vazirmatn-bold.woff2')) ?>') format('woff2'); font-weight: 500 900; font-style: normal; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-08FF, U+200C-200F, U+FB50-FDFF, U+FE70-FEFE; }
</style>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'><text y='14' font-size='14'>&#128737;</text></svg>">
</head>
<body class="g-new<?= !empty($user) ? ' gp-signed-in' : '' ?>"<?= (!empty($user) && ($role ?? '') !== 'admin') ? ' data-readonly="1"' : '' ?><?= ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ' data-posted' : '' ?>>
<a class="g-skip gp-skip skip-link" href="#main"><?= gp_e(gp_t('skip_to_content')) ?></a>

<?php
// notfound, forbidden and login are drawn without the shell.
$gp_bare = empty($user) || in_array($gp_view, array('notfound', 'forbidden'), true);
// The menu (2026.12.22, direction: ten entries; the routes and hashes are unchanged, shell.php maps them).
// The Cases view is served by the dashboard route and a visitor is a view under Traffic; the menu marks the entry they belong to.
$gp_at = array('cases' => 'cases', 'identity' => 'logs');
$gp_menu = !empty($user) ? gp_nav_for($role ?? '', $gp_at[isset($view_file) ? basename((string)$view_file, '.php') : ''] ?? ($route ?? '')) : array();
$gp_here = null;
foreach ($gp_menu as $gp_id => $gp_e_) { if ($gp_e_['on']) { $gp_here = $gp_id; } }
// The view first, before the shell: it draws the messages of its own sections (gp_msg).
ob_start();
require $view_file;
$gp_view_html = ob_get_clean();
?>
<?php if (!$gp_bare):
	$gp_cases_n = gp_cases_count($role ?? '');
	$gp_can_logs = gp_acl_allows($role ?? '', 'logs', 'GET');
	$gp_ver = function_exists('gp_upd_version') ? gp_upd_version() : '';
	$gp_prot = gp_protection_now();
	$gp_paused = $gp_prot['state'] === 'paused';
?>
<div class="g-shell gp-shell" id="gp-shell">
<script>
// The sidebar's state (icons only, or full), remembered in this browser (localStorage gp_sidebar), applied before the first paint.
(function () { try { if (window.localStorage.getItem('gp_sidebar') === 'mini' && window.matchMedia('(min-width: 1024px)').matches) { document.getElementById('gp-shell').classList.add('g-mini'); } } catch (e) {} })();
</script>
	<div class="g-side" id="gp-sidebar" role="complementary" aria-label="<?= gp_e(gp_t('nav_side')) ?>">
		<a class="g-logo" href="index.php?r=dashboard"><span class="g-mark"><?= gp_icon('shield-check') ?></span><span><?= gp_e(gp_t('app_name')) ?></span></a>
		<nav aria-label="<?= gp_e(gp_t('app_sub')) ?>">
		<?php foreach (array('protect' => 'nav_g_protect', 'manage' => 'nav_g_manage') as $gp_s => $gp_sl):
			$gp_in = array_filter($gp_menu, function ($e) use ($gp_s) { return $e['section'] === $gp_s; });
			if (!$gp_in) { continue; } ?>
			<div role="group" aria-labelledby="gp-ng-<?= $gp_s ?>" data-nav-group="<?= $gp_s ?>">
				<h6 class="g-h6" id="gp-ng-<?= $gp_s ?>"><?= gp_e(gp_t($gp_sl)) ?></h6>
				<ul>
				<?php foreach ($gp_in as $gp_id => $gp_en): ?>
					<li><a class="g-nav" href="<?= gp_e($gp_en['href']) ?>" data-nav="<?= gp_e($gp_id) ?>"<?= $gp_en['on'] ? ' aria-current="page"' : '' ?>><?= gp_icon($gp_en['icon']) ?><span><?= gp_e($gp_en['label']) ?></span><?php if ($gp_id === 'cases' && $gp_cases_n > 0): ?><em><?= gp_e(gp_num($gp_cases_n)) ?></em><?php endif; ?></a></li>
				<?php endforeach; ?>
				</ul>
			</div>
		<?php endforeach; ?>
		</nav>
		<?php if (($role ?? '') !== 'demo'): ?>
		<div class="g-prot" data-shell="protection" data-state="<?= gp_e($gp_prot['state']) ?>">
			<div><i class="g-lamp g-lamp-<?= gp_e($gp_prot['state']) ?>" aria-hidden="true"></i><span><?= gp_e(gp_protection_title($gp_prot)) ?></span></div>
			<p><?= gp_e(gp_protection_note($gp_prot)) ?></p>
			<?php if (gp_acl_allows($role ?? '', 'dashboard', 'POST')): ?>
			<form method="post" action="index.php?r=dashboard" data-allow>
				<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
				<button type="submit" class="g-btn g-s g-w" name="killswitch" value="<?= $gp_paused ? 'start' : 'stop' ?>"><?= gp_icon($gp_paused ? 'play' : 'pause') ?><?= gp_e(gp_t($gp_paused ? 'prot_resume' : 'prot_pause')) ?></button>
			</form>
			<?php endif; ?>
		</div>
		<?php endif; ?>
	</div>
	<div class="g-scrim" data-gp-sidebar-backdrop hidden></div>

	<div class="g-col">
		<header class="g-top">
			<button class="g-ib" type="button" data-gp-sidebar-toggle aria-controls="gp-sidebar" aria-expanded="false" aria-label="<?= gp_e(gp_t('nav_menu')) ?>" hidden><?= gp_icon('menu') ?></button>
			<?php if ($gp_can_logs): ?>
			<form class="g-srch" method="get" action="index.php" role="search" aria-label="<?= gp_e(gp_t('find_ph')) ?>">
				<input type="hidden" name="r" value="logs">
				<?= gp_icon('search') ?>
				<input class="g-inp" type="search" name="find" maxlength="200" placeholder="<?= gp_e(gp_t('find_ph')) ?>" data-short="<?= gp_e(gp_t('find_ph_short')) ?>" aria-label="<?= gp_e(gp_t('find_ph')) ?>" autocomplete="off" data-shell="find" value="<?= gp_e(is_string($_GET['find'] ?? null) ? substr($_GET['find'], 0, 200) : '') ?>">
				<kbd aria-hidden="true">Ctrl K</kbd>
			</form>
			<?php endif; ?>
			<div class="g-top-end">
				<?php if (($role ?? '') === 'operator'): ?>
				<span class="g-bd g-warn" role="status" title="<?= gp_e(gp_t('operator_banner')) ?>" data-role-banner><?= gp_e(gp_t('read_only')) ?><span class="sr-only">: <?= gp_e(gp_t('operator_banner')) ?></span></span>
				<?php endif; ?>
				<?php require __DIR__ . '/theme_switch.php'; ?>
				<?php if (gp_acl_allows($role ?? '', 'jobs', 'GET')): ?>
				<a class="g-ib g-hp" href="index.php?r=dashboard&amp;view=cases" aria-label="<?= gp_e(sprintf(gp_t('bell_label'), gp_num($gp_cases_n))) ?>" title="<?= gp_e(gp_t('nav_cases')) ?>"><?= gp_icon('bell') ?><?php if ($gp_cases_n > 0): ?><u></u><?php endif; ?></a>
				<?php endif; ?>
				<details class="g-drop gp-usermenu" data-gp-dropdown>
					<summary class="g-usr gp-user" aria-label="<?= gp_e($user . ' (' . gp_users_role_label($role ?? '') . ')') ?>"><span class="g-av" aria-hidden="true" data-letter="<?= gp_e(strtoupper(substr((string)$user, 0, 1))) ?>"></span><span class="g-uname gp-user-name"><?= gp_e($user) ?></span></summary>
					<div class="g-menu">
						<div class="g-menu-head"><b class="gp-user-name"><?= gp_e($user) ?></b><span class="gp-user-role"><?= gp_e(gp_users_role_label($role ?? '')) ?></span></div>
						<?php if (gp_acl_allows($role ?? '', 'account', 'GET')): ?>
						<a href="index.php?r=account"><?= gp_icon('user') ?><?= gp_e(gp_t('nav_account')) ?></a>
						<?php endif; ?>
						<form method="post" action="index.php?r=logout" class="gp-logout-form" data-allow>
							<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
							<button type="submit" class="gp-logout"><?= gp_icon('log-out') ?><span class="gp-logout-label"><?= gp_e(gp_t('logout')) ?></span></button>
						</form>
					</div>
				</details>
			</div>
		</header>
		<?php // The pages under one menu entry, where the pages have no links to each other: a strip under the top bar.
		if (($gp_here === 'health' || $gp_here === 'learning') && count($gp_menu[$gp_here]['pages']) > 1): ?>
		<nav class="g-subtabs" aria-label="<?= gp_e($gp_menu[$gp_here]['label']) ?>" data-shell="subtabs">
			<?php foreach ($gp_menu[$gp_here]['pages'] as $gp_r_ => $gp_p): ?>
			<a href="<?= gp_e($gp_p['href']) ?>" data-nav="<?= gp_e($gp_r_) ?>"<?= $gp_p['on'] ? ' aria-current="page"' : '' ?>><?= gp_e($gp_p['label']) ?></a>
			<?php endforeach; ?>
		</nav>
		<?php endif; ?>

		<main class="g-main gp-main" id="main" tabindex="-1">
			<div class="gp-content">
<?php else: ?>
<div class="gp-shell gp-shell-bare">
<?php endif; ?>

		<?php
		// The demo banner goes after the page's title (the view marks the place with <!--gp-after-header-->; without the mark, after the
		// first block that holds the h1, or at the top). An operator sees a short word in the top bar instead.
		$gp_banner = (!empty($user) && !$gp_bare && ($role ?? '') === 'demo')
			? '<div class="g-note g-warn" role="status" data-demo-banner>' . gp_icon('info') . gp_e(gp_t('demo_banner')) . '</div>' : '';
		?>

		<?php
		// The view first: it draws the messages of its own sections (gp_msg). What is left (no section, or a section this page
		// does not show) is drawn here at the top, so a message is never lost. A page drawn without the sidebar (sign-in, the error pages)
		// places them itself with the marker <!--gp-msg-top-->.
		$gp_top = '';
		foreach (($flash ?? array()) as $gp_m) {
			if (!empty($gp_m['section']) && !empty($GLOBALS['gp_msg_drawn'][$gp_m['section']])) { continue; }
			$gp_cls = 'g-note g-' . ($gp_m['kind'] === 'error' ? 'bad' : ($gp_m['kind'] === 'warn' ? 'warn' : 'ok'));
			$gp_top .= '<div class="gp-flash gp-flash-' . gp_e($gp_m['kind']) . ' ' . gp_e($gp_cls) . '" role="' . ($gp_m['kind'] === 'error' ? 'alert' : 'status') . '">' . gp_e($gp_m['message']) . gp_undo_html($gp_m) . '</div>';
		}
		$gp_top = $gp_top !== '' ? '<div class="gp-msg" id="msg-top" tabindex="-1" data-gp-msg>' . $gp_top . '</div>' : '';
		if (strpos($gp_view_html, '<!--gp-msg-top-->') !== false) { $gp_view_html = str_replace('<!--gp-msg-top-->', $gp_top, $gp_view_html); }
		else { echo $gp_top; }
		// A page that shows a country flag loads the flag stylesheet (one versioned file, cached for a year); the others never fetch it.
		if (!empty($GLOBALS['gp_flags_used']) && function_exists('gp_flags_css_url')): ?>
		<link rel="stylesheet" href="<?= gp_e(gp_flags_css_url()) ?>" data-flags>
		<?php endif;
		if (strpos($gp_view_html, '<!--gp-after-header-->') !== false) {
			$gp_view_html = str_replace('<!--gp-after-header-->', $gp_banner, $gp_view_html);
		} elseif ($gp_banner !== '') {
			if (preg_match('/<h1\b.*?<\/h1>.*?<\/div>/s', $gp_view_html, $gp_hm, PREG_OFFSET_CAPTURE)) {
				$gp_at = $gp_hm[0][1] + strlen($gp_hm[0][0]);
				$gp_view_html = substr($gp_view_html, 0, $gp_at) . $gp_banner . substr($gp_view_html, $gp_at);
			} else {
				$gp_view_html = $gp_banner . $gp_view_html;
			}
		}
		echo $gp_view_html;
		?>

<?php if (!$gp_bare): ?>
			</div>
		</main>
		<footer class="g-foot gp-footer"><p class="gp-help"><?= gp_e(gp_t('footer_version')) ?>: <span class="gp-mono"><?= gp_e($gp_ver !== '' ? $gp_ver : gp_t('unknown')) ?></span></p></footer>
	</div>
	<?php $gp_bn = array_intersect_key($gp_menu, array_flip(array('overview', 'cases', 'traffic', 'rules'))); if (count($gp_bn) > 1): ?>
	<nav class="g-bnav" aria-label="<?= gp_e(gp_t('nav_main')) ?>" data-shell="bottom">
		<?php foreach ($gp_bn as $gp_id => $gp_en): ?>
		<a href="<?= gp_e($gp_en['href']) ?>"<?= $gp_en['on'] ? ' aria-current="page"' : '' ?>><?= gp_icon($gp_en['icon']) ?><?= gp_e($gp_en['label']) ?><?php if ($gp_id === 'cases' && $gp_cases_n > 0): ?><em><?= gp_e(gp_num($gp_cases_n)) ?></em><?php endif; ?></a>
		<?php endforeach; ?>
	</nav>
	<?php endif; ?>
</div>
<?php else: ?>
</div>
<?php endif; ?>
<?php if (!$gp_bare): ?>
<dialog class="g-confirm" id="g-confirm" aria-labelledby="g-confirm-t" aria-describedby="g-confirm-m" data-title="<?= gp_e(gp_t('dlg_title')) ?>">
	<h2 id="g-confirm-t"></h2>
	<p id="g-confirm-m"></p>
	<div class="g-confirm-b">
		<button type="button" class="g-btn" data-no autofocus><?= gp_e(gp_t('cancel')) ?></button>
		<button type="button" class="g-btn g-p" data-yes></button>
	</div>
</dialog>
<?php if (gp_acl_allows($role ?? '', 'overrides', 'POST')): ?>
<dialog class="g-qmd" id="g-qm" aria-labelledby="g-qm-t" data-err="<?= gp_e(gp_t('qm_err')) ?>" data-page="<?= gp_e(gp_t('qm_err_page')) ?>">
	<button type="button" class="g-qm-x" data-qm-close aria-label="<?= gp_e(gp_t('close')) ?>"><?= gp_icon('x') ?></button>
	<div class="g-qm-b" data-qm-body></div>
</dialog>
<?php endif; ?>
<?php endif; ?>

<script>
// Progressive enhancement only: every action on every page works with this
// block removed (the theme then simply follows the system setting). No framework, no bundler, no network call.
(function () {
	'use strict';
	// Theme switcher: light, dark, or follow the system (Auto). The choice lives in this browser (localStorage gp_theme) and is applied
	// before first paint by the head script; dark mode is data-mode on <html>. In Auto the page follows a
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
			if (value === 'system') { root.removeAttribute('data-theme'); root.setAttribute('data-mode', mq && mq.matches ? 'dark' : 'light'); }
			else { root.setAttribute('data-theme', value); root.setAttribute('data-mode', value); }
		};
		var show = function (value) {
			buttons.forEach(function (b) {
				var on = b.getAttribute('data-theme-set') === value;
				b.setAttribute('aria-pressed', on ? 'true' : 'false');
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
	// The menu button. Below 1024 px the sidebar is a panel that slides in: a modal while open (the focus moves into it; Esc, the backdrop
	// or a followed link closes it; the focus returns to the button). From 1024 px it switches between full and icons only, remembered in
	// this browser (localStorage gp_sidebar). Without this script the button stays hidden and the menu is part of the page on a phone.
	(function () {
		var btn = document.querySelector('[data-gp-sidebar-toggle]'), side = document.getElementById('gp-sidebar'), back = document.querySelector('[data-gp-sidebar-backdrop]');
		var wrap = document.getElementById('gp-shell');
		if (!btn || !side || !back || !wrap) { return; }
		btn.hidden = false;
		var mq = window.matchMedia ? window.matchMedia('(max-width: 1023.98px)') : null;
		var phone = function () { return !!(mq && mq.matches); };
		var isOpen = function () { return side.classList.contains('show'); };
		var titles = function (mini) {
			side.querySelectorAll('.g-nav').forEach(function (a) {
				var l = a.querySelector('span');
				if (mini && l) { a.setAttribute('title', l.textContent); } else { a.removeAttribute('title'); }
			});
		};
		var mini = function (on, save) {
			wrap.classList.toggle('g-mini', on);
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
			var label = side.getAttribute('data-label') || side.getAttribute('aria-label');
			side.setAttribute('data-label', label);
			if (on) { side.setAttribute('role', 'dialog'); side.setAttribute('aria-modal', 'true'); side.setAttribute('aria-label', btn.getAttribute('aria-label')); var f = side.querySelector('a[aria-current], a.g-nav'); if (f) { f.focus(); } }
			else { side.setAttribute('role', 'complementary'); side.removeAttribute('aria-modal'); side.setAttribute('aria-label', label); if (refocus) { btn.focus(); } }
		};
		if (phone()) { btn.setAttribute('aria-expanded', 'false'); } else { mini(wrap.classList.contains('g-mini'), false); }
		btn.addEventListener('click', function () {
			if (phone()) { set(!isOpen(), false); } else { mini(!wrap.classList.contains('g-mini'), true); }
		});
		back.addEventListener('click', function () { set(false, true); });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && isOpen()) { e.preventDefault(); set(false, true); } });
		// The open menu is a dialog: Tab stays in it.
		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab' || !isOpen()) { return; }
			var list = Array.prototype.filter.call(side.querySelectorAll('a[href], button, input:not([type=hidden]), summary'), function (x) { return !x.disabled && x.getClientRects().length > 0; });
			if (!list.length) { return; }
			var first = list[0], last = list[list.length - 1], a = document.activeElement;
			if (e.shiftKey && (a === first || !side.contains(a))) { e.preventDefault(); last.focus(); }
			else if (!e.shiftKey && (a === last || !side.contains(a))) { e.preventDefault(); first.focus(); }
		});
		side.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('a') && isOpen()) { set(false, false); } });
		if (mq && mq.addEventListener) {
			mq.addEventListener('change', function (e) {
				if (e.matches) { wrap.classList.remove('g-mini'); titles(false); btn.setAttribute('aria-expanded', 'false'); }
				else {
					if (isOpen()) { set(false, false); }
					var m = false; try { m = window.localStorage.getItem('gp_sidebar') === 'mini'; } catch (x) {}
					mini(m, false);
				}
			});
		}
	})();
	// A table row of the redesigned pages with no panel of its own opens its link (the link stays the control for keyboard and reader).
	document.addEventListener('click', function (e) {
		if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || !e.target.closest) { return; }
		var tr = e.target.closest('.g-t tr[data-row]:not([data-src])');
		if (!tr || e.target.closest('a, button, input, select, textarea, label, summary, details, .gp-rowmenu-list') || (window.getSelection && String(window.getSelection()))) { return; }
		var a = tr.querySelector('a.g-rb');
		if (a) { window.location.href = a.href; }
	});
	// Ctrl K (Cmd K) goes to the search in the top bar.
	document.addEventListener('keydown', function (e) {
		if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && (e.key === 'k' || e.key === 'K')) {
			var f = document.querySelector('[data-shell="find"]');
			if (f) { e.preventDefault(); f.focus(); f.select(); }
		}
	});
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
		var head = document.querySelector('header.g-top');
		var parts = function (d) { return { s: d.querySelector(':scope > summary'), m: d.querySelector(':scope > .gp-rowmenu-list') }; };
		var place = function (d) {
			var p = parts(d);
			if (!p.s || !p.m) { return; }
			if (!d.open) { ['position', 'top', 'left', 'right', 'margin'].forEach(function (k) { p.m.style.removeProperty(k); }); return; }
			// The <details> box, not the button: it is the button's box at rest. A button that lifts 1 px on hover (a transform with a
			// 0.2 s transition), so the button's own rectangle moves while the menu opens under the pointer.
			var b = d.getBoundingClientRect();
			var vw = document.documentElement.clientWidth, vh = window.innerHeight || document.documentElement.clientHeight;
			var top0 = head ? Math.max(0, head.getBoundingClientRect().bottom) : 0;
			var box = d.closest('.gp-table-wrap'), bb = box ? box.getBoundingClientRect() : null;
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
			return Array.prototype.filter.call(d.querySelectorAll(':scope > .gp-rowmenu-list .gp-menu-item'), function (e) { return !e.disabled && e.getClientRects().length > 0; });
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
	// A form with data-confirm is asked about in the panel's own dialog (2026.12.24): its title names the action and the item (the
	// button's label), its text the effect. Esc and Cancel close it and nothing is sent. Delegated, so a form that arrives later asks too.
	(function () {
		var dlg = document.getElementById('g-confirm');
		if (!dlg || typeof dlg.showModal !== 'function') { return; }
		document.documentElement.classList.add('gp-dlg');
		Array.prototype.forEach.call(document.querySelectorAll('details.g-sure'), function (d) { d.open = true; });
		var yes = dlg.querySelector('[data-yes]'), title = document.getElementById('g-confirm-t'), text = document.getElementById('g-confirm-m');
		var form = null, button = null, opener = null;
		document.addEventListener('submit', function (e) {          // this listener comes before the one that locks a sending form
			var f = e.target;
			// A button may carry its own question (a form shared by several buttons, such as the Reset of each setting).
			var own = e.submitter ? e.submitter.getAttribute('data-confirm') : null;
			if (!f || !f.hasAttribute || (!f.hasAttribute('data-confirm') && !own) || f.gpSure) { return; }
			if (e.submitter && e.submitter.hasAttribute('data-no-confirm')) { return; }          // a second, harmless button of the same form
			e.preventDefault();
			form = f;
			button = e.submitter || null;
			// Where the focus goes when the dialog is cancelled (2026.12.25): the button of the row menu the question came from (that menu closes
			// while the dialog is open, so the browser cannot give the focus back to its entry), else the pressed button.
			var menu = button && button.closest ? button.closest('[data-gp-dropdown]') : null;
			opener = menu ? menu.querySelector(':scope > summary') : button;
			var label = button ? (button.getAttribute('aria-label') || button.textContent).trim() : '';
			title.textContent = button && button.getAttribute('data-title') ? button.getAttribute('data-title') : label || dlg.getAttribute('data-title');
			text.textContent = own || f.getAttribute('data-confirm');
			yes.textContent = button ? button.textContent.trim() : dlg.getAttribute('data-title');
			yes.classList.toggle('g-danger', !!button && /danger/.test(button.className));
			dlg.showModal();
		});
		dlg.addEventListener('close', function () {
			var o = opener;
			opener = null;
			if (o) { window.setTimeout(function () { if (document.contains(o) && !dlg.open) { o.focus(); } }, 0); }
		});
		dlg.querySelector('[data-no]').addEventListener('click', function () { dlg.close(); });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } });
		yes.addEventListener('click', function () {
			var f = form, b = button;
			opener = null;                       // the form goes: the next page places the focus
			dlg.close();
			if (!f) { return; }
			f.gpSure = true;
			if (f.requestSubmit) { f.requestSubmit(b || undefined); } else { HTMLFormElement.prototype.submit.call(f); }
			f.gpSure = false;
		});
	})();
	// The "Block / allow" menu (2026.12.36, panel/quickmenu.php). The button is a link to the menu as a page; here the same menu opens over the
	// page: next to its row on a wide screen, from the bottom on a phone. It is a modal <dialog>, so nothing can cut it off, Tab stays in
	// it, Esc closes it and the focus goes back to the button. It never covers the row it belongs to. An action is sent from here and its
	// answer (the message with Undo) replaces the menu, so the page neither reloads nor moves.
	(function () {
		var dlg = document.getElementById('g-qm');
		if (!dlg || typeof dlg.showModal !== 'function' || !window.fetch) { return; }
		var body = dlg.querySelector('[data-qm-body]'), opener = null, side = '', moved = null, turn = 0;
		var sheet = window.matchMedia('(max-width: 767px)');
		var GAP = 6, EDGE = 8;
		var anchor = function () { return (opener.closest && opener.closest('tr')) || opener; };
		var limit = function (px) { dlg.style.setProperty('--qm-max', Math.max(180, Math.floor(px)) + 'px'); };
		var place = function () {
			if (!dlg.open || !opener) { return; }
			var a = anchor().getBoundingClientRect(), H = window.innerHeight, W = document.documentElement.clientWidth, top = document.querySelector('.g-top');
			dlg.classList.toggle('g-qmd-sheet', sheet.matches);
			dlg.style.top = dlg.style.left = '';
			if (sheet.matches) {
				// The row stays in view above the sheet. Near the end of the page there is nothing left to scroll: room is added, and all of
				// it is put back when the menu closes.
				var bar = top ? top.getBoundingClientRect().bottom : 0, tall = Math.min(a.height, H * 0.35);
				limit(H - bar - tall - 2 * EDGE);
				var end = H - dlg.offsetHeight - EDGE;
				if (a.top + tall > end || a.top < bar) {
					if (!moved) { moved = [window.pageYOffset, document.body.style.paddingBottom]; }
					var by = a.top < bar ? a.top - bar - EDGE : a.top + tall - end;
					var room = document.documentElement.scrollHeight - H - window.pageYOffset;
					if (by > room) { document.body.style.paddingBottom = (parseFloat(window.getComputedStyle(document.body).paddingBottom) + by - room) + 'px'; }
					window.scrollBy({ top: by, left: 0, behavior: 'instant' });
				}
				return;
			}
			var at = opener.getBoundingClientRect();
			var up = Math.min(Math.max(a.top, 0), H) - GAP - EDGE, down = H - Math.min(Math.max(a.bottom, 0), H) - GAP - EDGE;
			limit(H);
			var h = dlg.offsetHeight;
			if (!side || h > (side === 'up' ? up : down)) { side = h <= down ? 'down' : (h <= up ? 'up' : (down >= up ? 'down' : 'up')); }
			limit(side === 'up' ? up : down);
			h = dlg.offsetHeight;
			dlg.style.left = Math.max(EDGE, Math.min(at.right - dlg.offsetWidth, W - dlg.offsetWidth - EDGE)) + 'px';
			dlg.style.top = (side === 'up' ? a.top - GAP - h : Math.max(EDGE, a.bottom + GAP)) + 'px';
		};
		var picker = function () {                 // the name of a new list is asked for only when "a new list" is picked
			var pick = body.querySelector('[data-qm-pick]'), name = body.querySelector('[data-qm-new]');
			if (!pick || !name) { return; }
			var show = function () { name.hidden = pick.value !== '+'; place(); };
			pick.addEventListener('change', function () { show(); if (!name.hidden) { name.querySelector('input').focus(); } });
			show();
		};
		var fill = function (html, focus) {
			body.innerHTML = html;
			body.scrollTop = 0;
			picker();
			place();
			var t = body.querySelector(focus) || body.querySelector('#g-qm-t');
			if (t) { t.focus({ preventScroll: true }); }
		};
		// Text of our own in place of an answer that did not come: with a link to the same menu as a page.
		var failed = function () {
			body.textContent = '';
			var p = document.createElement('p'), a = document.createElement('a');
			p.className = 'g-qm-w'; p.setAttribute('role', 'alert'); p.id = 'g-qm-t'; p.tabIndex = -1; p.textContent = dlg.getAttribute('data-err') + ' ';
			a.href = opener.href; a.className = 'g-lnk'; a.textContent = dlg.getAttribute('data-page');
			p.appendChild(a); body.appendChild(p); place(); p.focus({ preventScroll: true });
		};
		var load = function (url, opt, focus) {
			var mine = ++turn, page = opener.href;
			opt.credentials = 'same-origin';
			dlg.setAttribute('aria-busy', 'true');
			fetch(url, opt).then(function (r) { return r.text(); }).then(function (html) {
				if (mine !== turn || !dlg.open) { return; }
				if (html.indexOf('<div class="g-qm" data-qm-root=') !== 0) { window.location.href = page; return; }      // signed out, or another page: go there
				fill(html, focus);
			}).catch(function () { if (mine === turn && dlg.open) { failed(); } }).then(function () { if (mine === turn) { dlg.removeAttribute('aria-busy'); } });
		};
		document.addEventListener('click', function (e) {
			var b = e.target.closest ? e.target.closest('a[data-qm]') : null;
			if (!b || e.ctrlKey || e.metaKey || e.shiftKey || e.button) { return; }
			e.preventDefault();
			opener = b; side = ''; moved = null;
			dlg.removeAttribute('inert');              // the Live drawer makes the rest of the page inert while it covers it
			body.innerHTML = '<div class="g-qm-wait"><h2 id="g-qm-t" class="gp-mono gp-ltr" tabindex="-1"></h2><span></span><span></span><span></span></div>';
			document.getElementById('g-qm-t').textContent = b.getAttribute('data-qm');
			anchor().classList.add('g-qm-row');
			dlg.showModal();
			place();
			document.getElementById('g-qm-t').focus({ preventScroll: true });
			load(b.href + '&part=1', {}, '#g-qm-t');
		});
		document.addEventListener('keydown', function (e) {       // the button is a link: Space opens it too
			if (e.key === ' ' && e.target.matches && e.target.matches('a[data-qm]')) { e.preventDefault(); e.target.click(); }
		});
		dlg.addEventListener('submit', function (e) {
			var f = e.target, b = e.submitter;
			e.preventDefault();
			if (dlg.getAttribute('aria-busy') === 'true') { return; }
			var data = new URLSearchParams();
			new FormData(f).forEach(function (v, k) { data.append(k, v); });
			if (b && b.name) { data.append(b.name, b.value); }
			data.append('part', '1');
			load(f.getAttribute('action'), { method: 'POST', body: data }, '[data-qm-msg]');
		});
		dlg.addEventListener('keydown', function (e) {
			if (['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(e.key) < 0 || /^(INPUT|SELECT)$/.test(e.target.tagName)) { return; }
			var all = Array.prototype.filter.call(body.querySelectorAll('.g-qm-o, .g-qm-is .g-btn, .g-qm-more > summary, .gp-undo .g-btn, .g-qm-go'), function (x) { return x.getClientRects().length && !x.disabled; });
			if (!all.length) { return; }
			var i = all.indexOf(document.activeElement);
			i = e.key === 'Home' ? 0 : (e.key === 'End' ? all.length - 1 : (e.key === 'ArrowDown' ? Math.min(all.length - 1, i + 1) : Math.max(0, i - 1)));
			e.preventDefault();
			all[i].focus();
		});
		body.addEventListener('toggle', function (e) {
			place();
			if (e.target.open && e.target.scrollIntoView) { e.target.scrollIntoView({ block: 'nearest' }); }
		}, true);
		dlg.querySelector('[data-qm-close]').addEventListener('click', function () { dlg.close(); });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } });
		dlg.addEventListener('close', function () {
			turn++;
			dlg.removeAttribute('aria-busy');
			body.textContent = '';
			if (moved) { document.body.style.paddingBottom = moved[1]; window.scrollTo({ top: moved[0], left: window.pageXOffset, behavior: 'instant' }); moved = null; }
			if (opener) { anchor().classList.remove('g-qm-row'); }
			if (opener && document.contains(opener)) { opener.focus({ preventScroll: true }); }
		});
		window.addEventListener('resize', place);
		window.addEventListener('scroll', function () { if (!sheet.matches) { place(); } }, { passive: true });
	})();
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
	// The side panel of a converted page (gp_drawer_begin, and the rule editor): the page behind it does not scroll, focus moves into
	// it and Tab stays in it. Closing it goes back to the list as it was left: its filters, its scroll position, focus on what opened
	// it. Escape closes it (the same link as the close button; the rule editor has its own), but never over typed work: not while a
	// tooltip or a list is open, not once a field was changed, not on a page that shows a form that was sent and not saved.
	(function () {
		var ed = document.querySelector('[data-drawer], #rule-editor'), route = new URLSearchParams(location.search).get('r') || '', KEY = 'gp_drawer';
		var opens = function (s) { var p = new URLSearchParams(s); return ['edit', 'list', 'job', 'feed', 'new', 'new_feed', 'edit_feed'].some(function (k) { return p.has(k); }); };
		var put = function (v) { try { if (v === null) { sessionStorage.removeItem(KEY); } else { sessionStorage.setItem(KEY, JSON.stringify(v)); } } catch (x) {} };
		var from = null; try { from = JSON.parse(sessionStorage.getItem(KEY)); } catch (x) {}
		if (from && from.r !== route) { from = null; put(null); }
		if (!ed) {
			if (from && from.closing && from.back === location.search) {
				put(null);
				window.addEventListener('load', function () { setTimeout(function () {
					window.scrollTo(0, from.y);
					Array.prototype.some.call(document.querySelectorAll('a[href]'), function (a) {
						if (a.search !== from.to) { return false; }
						var menu = a.closest('details:not([open])'), t = menu ? menu.querySelector('summary') : a;     // inside a closed menu: its button
						if (!t || t.offsetParent === null) { return false; }
						t.focus({ preventScroll: true }); return true;
					});
				}, 0); });
			}
			document.addEventListener('click', function (e) {
				if (!e.target.closest) { return; }
				var a = e.target.closest('a[href]');
				if (!a) { var tr = e.target.closest('tr[data-row]'); a = tr && tr.querySelector('a.g-rb'); }
				if (a && a.search && new URLSearchParams(a.search).get('r') === route && opens(a.search)) { put({ r: route, back: location.search, y: window.scrollY, to: a.search }); }
			}, true);
			return;
		}
		Array.prototype.forEach.call(document.querySelectorAll('[data-close], .g-rshade'), function (c) {
			if (from && from.back && !opens(from.back)) {
				var h = c.getAttribute('href'), at = h.indexOf('#');
				c.setAttribute('href', 'index.php' + from.back + (at >= 0 ? h.slice(at) : ''));
			}
			c.addEventListener('click', function () { if (from) { from.closing = true; put(from); } });
		});
		if (ed.hasAttribute('data-drawer')) {
			var dirty = document.body.hasAttribute('data-posted');
			var mark = function () { dirty = true; };
			ed.addEventListener('input', mark); ed.addEventListener('change', mark);
			document.addEventListener('keydown', function (e) {          // capture: before the tooltip's own handler closes it
				if (e.key !== 'Escape' || dirty || document.querySelector('dialog[open], .gp-tip.gp-open') || (e.target.closest && e.target.closest('.gp-tip, select, [data-gp-ms], [data-gp-dropdown]'))) { return; }
				var c = ed.querySelector('[data-close]'); if (c) { c.click(); }
			}, true);
		}
		document.documentElement.classList.add('g-dw-open');
		ed.setAttribute('aria-modal', 'true');
		window.addEventListener('load', function () { setTimeout(function () {      // after the #fragment, which would take focus away
			if (ed.contains(document.activeElement) || ed.querySelector('[data-gp-msg], [data-error-summary]')) { return; }
			var f = ed.querySelector('[data-close]'); if (f) { f.focus({ preventScroll: true }); }
		}, 0); });
		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab' || document.querySelector('dialog[open]')) { return; }
			var list = Array.prototype.filter.call(ed.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]:not([tabindex="-1"])'),
				function (x) { return !x.disabled && x.getClientRects().length > 0 && !x.closest('details:not([open]) > :not(summary)'); });
			if (!list.length) { return; }
			var first = list[0], last = list[list.length - 1], a = document.activeElement;
			if (e.shiftKey && (a === first || !ed.contains(a))) { e.preventDefault(); last.focus(); }
			else if (!e.shiftKey && (a === last || !ed.contains(a))) { e.preventDefault(); first.focus(); }
		});
	})();
	// The header's search box on a phone: a placeholder that fits.
	var hf = document.querySelector('.g-top input[data-short]');
	if (hf && window.matchMedia && window.matchMedia('(max-width: 700px)').matches) { hf.setAttribute('placeholder', hf.getAttribute('data-short')); }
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
		// The first one that is drawn (Traffic has a row's message in the table and again in the phone list; one of the two is hidden).
		var m = Array.prototype.filter.call(document.querySelectorAll('[data-gp-msg]'), function (e) { return e.getClientRects().length > 0; })[0] || document.querySelector('[data-gp-msg]');
		if (!m) { return; }
		var r = m.getBoundingClientRect();
		var head = document.querySelector('.g-top'), under = head ? head.getBoundingClientRect().bottom : 0;   // behind the sticky header is not in view
		if (r.top < under || r.bottom > (window.innerHeight || document.documentElement.clientHeight)) { m.scrollIntoView({ block: 'center' }); }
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
	// Settings, progressive: search across every section, "Changed only", what a change does, and the list of changes by the Save button.
	// Without it every section is on the page, the search and the filter are links that the server answers, and nothing is hidden from a save.
	(function () {
		'use strict';
		var form = document.querySelector('form.g-settings'), box = document.querySelector('[data-tabs=set]');
		if (!form || !box) { return; }
		var rows = Array.prototype.slice.call(form.querySelectorAll('[data-set-row]'));
		var panels = Array.prototype.slice.call(box.querySelectorAll(':scope > [role=tabpanel]'));
		var find = document.querySelector('[data-set-find]'), chip = document.querySelector('[data-set-changed]'), none = document.querySelector('[data-set-none]');
		var onlyChanged = chip && chip.getAttribute('aria-pressed') === 'true';
		var filtered = false;
		// The rows that do not matter for the chosen CAPTCHA mode are hidden (data-cap: classic | strong); a search shows them.
		var mode = form.querySelector('[name="f[captcha.mode]"]');
		var capOff = function (el) {
			var need = el.getAttribute('data-cap');
			if (!need || !mode) { return false; }
			var strong = mode.value === 'strong';
			return need === 'strong' ? !strong : strong;
		};
		var capExtras = Array.prototype.slice.call(form.querySelectorAll('[data-cap]:not([data-set-row])'));
		var filter = function () {
			var q = (find.value || '').trim().toLowerCase(), on = q !== '' || onlyChanged, any = 0;
			box.classList.toggle('g-searching', on);
			rows.forEach(function (r) {
				var hit = !on || ((!onlyChanged || r.hasAttribute('data-changed')) && (q === '' || r.getAttribute('data-q').indexOf(q) !== -1));
				r.hidden = !hit || (!on && capOff(r));
			});
			capExtras.forEach(function (x) { x.hidden = capOff(x); });
			var sel = box.querySelector(':scope > .gp-tablist > [aria-selected=true]');
			panels.forEach(function (p) {
				var n = p.querySelectorAll('[data-set-row]:not([hidden])').length;
				p.classList.toggle('g-nomatch', on && !n);
				// A search shows every section with a match; clearing it goes back to the chosen section.
				if (on) { p.removeAttribute('hidden'); } else if (filtered && sel && p.getAttribute('data-panel') !== sel.getAttribute('data-tab')) { p.setAttribute('hidden', ''); }
				any += n;
			});
			filtered = on;
			if (none) { none.hidden = !(on && !any); }
		};
		find.addEventListener('input', filter);
		find.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } if (e.key === 'Escape') { find.value = ''; filter(); } });
		if (chip) {
			chip.addEventListener('click', function (e) {
				e.preventDefault();
				onlyChanged = !onlyChanged;
				chip.setAttribute('aria-pressed', onlyChanged ? 'true' : 'false');
				chip.classList.toggle('g-on', onlyChanged);
				filter();
			});
		}
		var leave = function () { if (find.value !== '' || onlyChanged) { find.value = ''; onlyChanged = false; if (chip) { chip.setAttribute('aria-pressed', 'false'); chip.classList.remove('g-on'); } filter(); } };
		box.querySelectorAll(':scope > .gp-tablist > [role=tab]').forEach(function (t) { t.addEventListener('click', leave); });
		var pick = box.querySelector(':scope > [data-tabselect]');       // the phone's section picker
		if (pick) { pick.addEventListener('change', leave); }
		if (find.value !== '' || onlyChanged) { filter(); }        // the tab script above has shown one section
		if (mode) { mode.addEventListener('change', filter); }

		// The effect of a change, under its row, and the list of changes by the Save button.
		var words = JSON.parse(form.getAttribute('data-set-words'));
		var norm = function (s) { return s.replace(/\r\n/g, '\n').trim(); };
		var current = function (r) {
			var c = r.querySelector('input[role=switch], input.g-inp, select.g-inp, textarea.g-inp');
			if (!c) { return null; }
			return c.type === 'checkbox' ? (c.checked ? '1' : '0') : c.value;
		};
		var shown = function (r, v) {
			var c = r.querySelector('input[role=switch]');
			if (c) { return v === '1' ? words.on : words.off; }
			var s = r.querySelector('select.g-inp');
			if (s) { var o = Array.prototype.filter.call(s.options, function (x) { return x.value === v; })[0]; return o ? o.text : v; }
			v = norm(v).replace(/\n/g, ', ');
			if (v === '') { return words.empty; }
			return v.length > 40 ? v.slice(0, 39) + '…' : v;
		};
		var dirty = document.querySelector('[data-dirty]');
		var review = function () {
			var list = [];
			rows.forEach(function (r) {
				var o = r.querySelector('input[type=hidden][name^="orig["]'), v = current(r), fx = r.querySelector('[data-effect]');
				if (!o || v === null) { return; }
				var diff = norm(v) !== norm(o.value);
				if (fx) {
					fx.hidden = !diff;
					if (diff) {
						var tip = r.querySelector('.gp-tip-box'), help = tip && tip.firstChild ? tip.firstChild.textContent : '', risk = help.indexOf('Risk:');
						// A switch says what turning it this way does. Anything else has no sentence per direction, so its risk is marked as general.
						var more = r.querySelector('input[role=switch]') ? (r.getAttribute(v === '1' ? 'data-on' : 'data-off') || '')
							: (risk >= 0 ? words.risk.replace('%s', help.slice(risk + 5).trim()) : '');
						fx.textContent = words.change.replace('%1$s', shown(r, o.value)).replace('%2$s', shown(r, v)) + (more ? ' ' + more : '');
					}
				}
				if (diff) { list.push([r.querySelector('.gp-set-label').textContent, shown(r, o.value), shown(r, v)]); }
			});
			if (!dirty) { return; }
			dirty.hidden = !list.length;
			dirty.querySelector('[data-dirty-n]').textContent = list.length === 1 ? words.one : words.many.replace('%s', String(list.length));
			var ul = dirty.querySelector('[data-dirty-list]');
			ul.textContent = '';
			list.slice(0, 4).forEach(function (x) { var li = document.createElement('li'); li.textContent = x[0] + ': ' + x[1] + ' → ' + x[2]; ul.appendChild(li); });
			if (list.length > 4) { var li = document.createElement('li'); li.textContent = words.more.replace('%s', String(list.length - 4)); ul.appendChild(li); }
		};
		form.addEventListener('input', review);
		form.addEventListener('change', review);
		review();
	})();
})();
</script>
</body>
</html>
