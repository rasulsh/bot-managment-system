#!/usr/bin/env node
// The Metis layout on every page, and nothing fetched from anywhere else (2026.12.17, the Metis / Bootstrap 5.3 migration).
//
//   node scripts/panel-metis-test.js <BASE_URL> <panel-path> <user> <password> [operator-user operator-password [demo-user demo-password]]
//
// Every page of the menu, its sub-pages, the 404 page and the sign-in page, at 1440 and 390 px, in the light and the dark theme
// (the stored choice) and once in Auto (following the system), are opened in Chromium. For each view:
//   - the page answers 200 and is drawn in the Metis layout: the fixed top bar (header.admin-header), the sidebar
//     (aside.admin-sidebar#gp-sidebar, beside the content from 992 px, an off-canvas panel opened by the menu button below; no bottom
//     bar), main.admin-main#main; the unknown route answers 404 with the Metis error page (.error-layout, no sidebar); the two stylesheets in order (assets/metis/metis.css, then assets/app.css), both versioned (a page that
//     shows a country flag adds assets/flags.css after them);
//   - html[data-bs-theme] is the chosen theme (Bootstrap's dark mode), and Auto follows the system setting;
//   - Inter and, where an icon is drawn, the icon font are loaded from the panel; Vazirmatn is used for Arabic script only;
//   - no console error, no uncaught exception, no Content-Security-Policy violation, no failed request;
//   - every request goes to the panel's own origin (no CDN, no Google Fonts, nothing third-party), and the page refers to no outside
//     resource (src, srcset, action, <link href>, url(), @import, <base>). Links a person may follow (<a href>) and values shown in a
//     form are not resources and are allowed.
// Every stylesheet the pages loaded is then read again: its url() values are data: URIs or the panel's own relative files, no @import.
// With LAYOUT_LOG_FILE set (scripts/panel-layout-test.sh), a request with a Persian path is written to the day's log first and the
// Request log must show it as text, as its own left-to-right bidi island, in Vazirmatn.
// Exit code 1 when any check fails.
const fs = require('fs');
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, OP_USER, OP_PASS, DM_USER, DM_PASS] = process.argv.slice(2);
if (!BASE || !USER || !PASS) { console.error('Usage: node panel-metis-test.js BASE_URL PANEL_PATH USER PASSWORD [OP_USER OP_PASS [DEMO_USER DEMO_PASS]]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const ORIGIN = new URL(BASE).origin;
// Every page of the menu, the sub-pages and the filtered views the other browser tests open, and an unknown route (404).
const PAGES = ['dashboard', 'live&minutes=60', 'logs', 'logs&act=403,429&act_op=not&ua=curl&ua_op=not&cc=ir', 'identity&id=203.0.113.5', 'overrides',
	'rules', 'rules&new=1', 'iplists', 'iplists&new=1&type=block', 'iplists&test=1&ip=203.0.113.7', 'iplists&new_feed=1&preset=cloudflare', 'geo',
	'models', 'replay', 'labels', 'jobs', 'jobs&job=verify', 'update', 'settings', 'config_file', 'users', 'audit', 'export', 'account', 'no-such-page'];
const VIEWS = [{ w: 1440, h: 900 }, { w: 390, h: 844 }];
const THEMES = ['light', 'dark'];
let failed = 0, passed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

// A resource reference to anything but the panel itself, in the HTML of a page.
const OUTSIDE = [
	[/\b(?:src|srcset|action|formaction|poster|data|background)\s*=\s*["']?\s*(?:[a-z][a-z0-9+.-]*:)?\/\//i, 'src / action to an absolute URL'],
	[/<link\b[^>]*\bhref\s*=\s*["']?\s*(?:[a-z][a-z0-9+.-]*:)?\/\//i, '<link href> to an absolute URL'],
	[/url\(\s*["']?\s*(?:https?:)?\/\//i, 'url() to an absolute URL'],
	[/@import\b/i, '@import'],
	[/<base\b/i, '<base>'],
	[/fonts\.(?:googleapis|gstatic)\.com|cdn\.jsdelivr|cdnjs\.|unpkg\.com/i, 'a CDN or Google Fonts host'],
];
const outsideRefs = (html) => OUTSIDE.filter(([rx]) => rx.test(html)).map(([, what]) => what);

const login = async (page, user, pass) => {
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', user);
	await page.fill('input[name=password]', pass);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
};

// Per-context watchers: requests, failures, console errors, CSP violations (collected in the page by an init script).
const watch = (ctx) => {
	const st = { foreign: [], failed: [], errors: [], css: new Set() };
	ctx.on('request', (r) => { const u = r.url(); if (!/^(data|blob|about):/.test(u) && new URL(u).origin !== ORIGIN) { st.foreign.push(u); } });
	ctx.on('requestfailed', (r) => { const e = (r.failure() || {}).errorText || ''; if (!/ERR_ABORTED/.test(e)) { st.failed.push(r.url() + ' ' + e); } });
	ctx.on('response', (r) => {
		const u = r.url(); if (r.request().resourceType() !== 'document' && r.status() >= 400) { st.failed.push(u + ' ' + r.status()); }
		if (r.request().resourceType() === 'stylesheet') { st.css.add(u); }
	});
	ctx.on('page', (p) => {
		// The unknown route answers 404 on purpose, and a page the operator may not open answers 403 (the "not allowed" page): Chromium
		// reports that document's status as a console error, which is not one.
		p.on('console', (m) => {
			const at = (m.location() || {}).url || '';
			const meant = (/status of 404/.test(m.text()) && /[?&]r=no-such-page\b/.test(at)) || (/status of 403/.test(m.text()) && /[?&]r=config_file\b/.test(at));
			if (m.type() === 'error' && !meant) { st.errors.push(m.text()); }
		});
		p.on('pageerror', (e) => st.errors.push(String(e)));
	});
	return st;
};

const layoutProbe = () => {
	const q = (s) => document.querySelector(s);
	const cs = (el) => el ? getComputedStyle(el) : null;
	const links = Array.from(document.querySelectorAll('link[rel=stylesheet]:not([data-flags])')).map((l) => l.getAttribute('href'));   // a page with a country flag adds the flag sheet
	const side = q('aside.admin-sidebar#gp-sidebar'), head = q('header.admin-header'), main = q('main#main'), menu = q('[data-gp-sidebar-toggle]');
	return {
		theme: document.documentElement.getAttribute('data-bs-theme'), links,
		body: document.body.className, head: !!head, headFixed: head ? cs(head).position === 'fixed' : false,
		side: !!side, sideShown: side ? cs(side).display !== 'none' && side.getBoundingClientRect().width > 0 && side.getBoundingClientRect().left >= 0 : false,
		mainCls: main ? main.className : '', mainLeft: main ? Math.round(main.getBoundingClientRect().left) : -1,
		sideW: side ? Math.round(side.getBoundingClientRect().width) : 0, menuShown: !!menu && !menu.hidden && cs(menu).display !== 'none',
		bar: !!q('.gp-bottomnav, .gp-bottom, [data-bar-item], [data-more-item]'), err: !!q('.error-layout'),
		icons: !!q('.bi'), font: cs(document.body).fontFamily, over: document.documentElement.scrollWidth - window.innerWidth,
		csp: (window.__gpCsp || []).slice(0, 5),
	};
};
const fontProbe = async () => {
	await document.fonts.ready;
	const ar = await document.fonts.load('16px Vazirmatn', '\u0633\u0644\u0627\u0645');
	const lat = await document.fonts.load('16px Vazirmatn', 'abc');
	return { inter: document.fonts.check('14px Inter'), icons: document.querySelector('.bi') ? document.fonts.check('16px bootstrap-icons') : true, vazAr: ar.length > 0, vazLatin: lat.length };
};

(async () => {
	const browser = await chromium.launch();
	const cssSeen = new Set();
	// A request with a Persian path in today's log (as the guard writes it: percent-encoded), for the Request log check below.
	const FA_PATH = '/\u0645\u062d\u0635\u0648\u0644\u0627\u062a/\u06a9\u0641\u0634-\u0648\u0631\u0632\u0634\u06cc';
	if (process.env.LAYOUT_LOG_FILE) {
		const enc = FA_PATH.split('/').map(encodeURIComponent).join('/');
		fs.appendFileSync(process.env.LAYOUT_LOG_FILE, JSON.stringify({ v: 5, rid: 'fa' + Date.now().toString(16).slice(-10), ts: Date.now() / 1000, ip: '203.0.113.88', ua: 'metis-test', uah: 'c'.repeat(12),
			m: 'GET', p: enc, q: '', aj: 0, nav: 1, gate: 1, tok: 'v', dev: 'devmetis1', sf: 'navigate', al: 1, hc: 8, sc: 0, esc: 0, rs: [], rd: 0, hp: 0, bot: '', ref: '', botv: '',
			rep: 0, ml: -1, clf: -1, hold: 0, ovr: '', act: 'allow', sh: 0, ms: 1 }) + '\n');
	}

	for (const v of VIEWS) {
		for (const theme of THEMES) {
			const tag = v.w + ' px ' + theme;
			const ctx = await browser.newContext({ viewport: { width: v.w, height: v.h }, colorScheme: theme === 'dark' ? 'light' : 'dark' });  // the stored choice wins over the system
			await ctx.addInitScript((t) => {
				window.__gpCsp = []; document.addEventListener('securitypolicyviolation', (e) => window.__gpCsp.push(e.violatedDirective + ' ' + e.blockedURI));
				try { localStorage.setItem('gp_theme', t); } catch (e) { /* the sign-in page sets it too */ }
			}, theme);
			const st = watch(ctx);
			const page = await ctx.newPage();
			// The sign-in page (logged out): the same stylesheets and theme, the Metis sign-in card.
			const lr = await page.goto(ROOT + '?r=login');
			const lp = await page.evaluate(layoutProbe);
			const lhtml = await page.content();
			check(tag + ' login: 200, the Metis sign-in page (.auth-layout, .auth-body.gp-login-card, auth-form), the two stylesheets in order and versioned, data-bs-theme=' + theme,
				lr.status() === 200 && (await page.locator('.auth-layout .auth-body.gp-login-card .auth-form input[name=username]').count()) === 1 && lp.theme === theme
				&& lp.links.length === 2 && /^assets\/metis\/metis\.css\?v=/.test(lp.links[0]) && /^assets\/app\.css\?v=/.test(lp.links[1]) && lp.over <= 1, JSON.stringify(lp));
			check(tag + ' login: no outside resource in the page', outsideRefs(lhtml).length === 0, outsideRefs(lhtml).join(', '));
			await login(page, USER, PASS);
			for (const p of PAGES) {
				const resp = await page.goto(ROOT + '?r=' + p);
				await page.waitForLoadState('networkidle').catch(() => {});
				const lo = await page.evaluate(layoutProbe);
				const fo = await page.evaluate(fontProbe);
				const html = await page.content();
				const want = p === 'no-such-page' ? 404 : 200;
				const wide = v.w >= 992;
				if (want === 404) {
					check(tag + ' ' + p + ': answers 404 with the Metis error page (.error-layout, main.error-body#main, no sidebar, no bottom bar), data-bs-theme=' + theme,
						resp.status() === 404 && /\badmin-layout\b/.test(lo.body) && lo.err && !lo.side && !lo.head && !lo.bar && /\berror-body\b/.test(lo.mainCls) && lo.theme === theme && lo.over <= 1, JSON.stringify(lo));
				} else {
					check(tag + ' ' + p + ': answers 200 in the Metis layout (fixed admin-header with the menu button, admin-sidebar ' + (wide ? 'beside the content (the button folds it to icons)' : 'off-canvas, opened by the menu button') + ', admin-main, no bottom bar), data-bs-theme=' + theme,
						resp.status() === want && /\badmin-layout\b/.test(lo.body) && /\bgp-signed-in\b/.test(lo.body) && lo.head && lo.headFixed && lo.side && !lo.err && /\badmin-main\b/.test(lo.mainCls) && lo.theme === theme
						&& !lo.bar && lo.menuShown && (wide ? lo.sideShown && lo.mainLeft >= lo.sideW - 1 : !lo.sideShown) && lo.over <= 1, JSON.stringify(lo));
				}
				check(tag + ' ' + p + ': the Metis stylesheet then app.css, both versioned; Inter loaded' + (lo.icons ? ', the icon font loaded' : '') + '; Vazirmatn for Arabic script only',
					lo.links.length === 2 && /^assets\/metis\/metis\.css\?v=[^"]+-[0-9a-f]{8}$/.test(lo.links[0]) && /^assets\/app\.css\?v=[^"]+-[0-9a-f]{8}$/.test(lo.links[1])
					&& fo.inter && fo.icons && fo.vazAr && fo.vazLatin === 0 && /^"?Vazirmatn"?, "?Inter"?/.test(lo.font), JSON.stringify(fo) + ' ' + lo.font);
				const refs = outsideRefs(html);
				check(tag + ' ' + p + ': no CSP violation, and no outside resource in the page', !lo.csp.length && !refs.length, lo.csp.concat(refs).join(', '));
			}
			// The phone menu: the button opens the sidebar over the page and Escape closes it again.
			if (v.w < 992) {
				await page.goto(ROOT + '?r=dashboard');
				await page.click('[data-gp-sidebar-toggle]');
				await page.waitForTimeout(400);   // the slide-in transition (.3 s)
				const open = await page.evaluate(() => { const s = document.getElementById('gp-sidebar'); return { shown: s.classList.contains('show') && s.getBoundingClientRect().left >= 0, cls: s.className, exp: document.querySelector('[data-gp-sidebar-toggle]').getAttribute('aria-expanded') }; });
				await page.keyboard.press('Escape');
				await page.waitForTimeout(400);
				const shut = await page.evaluate(() => { const s = document.getElementById('gp-sidebar'); return !s.classList.contains('show') && s.getBoundingClientRect().right <= 0; });
				check(tag + ' phone menu: the menu button opens the off-canvas sidebar (aria-expanded=true) and Escape closes it', open.shown && open.exp === 'true' && shut, JSON.stringify(open));
			}
			check(tag + ': every request went to the panel itself (no CDN, no Google Fonts, nothing third-party)', st.foreign.length === 0, st.foreign.slice(0, 5).join(' '));
			check(tag + ': no failed request', st.failed.length === 0, st.failed.slice(0, 5).join(' '));
			check(tag + ': no console error and no uncaught exception', st.errors.length === 0, st.errors.slice(0, 5).join(' | '));
			st.css.forEach((u) => cssSeen.add(u));
			await ctx.close();
		}
	}

	// Auto: no stored choice, the theme follows the system (Bootstrap's data-bs-theme set by the head script, and live when it changes).
	{
		const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, colorScheme: 'dark' });
		const page = await ctx.newPage();
		await login(page, USER, PASS);
		await page.evaluate(() => localStorage.removeItem('gp_theme'));
		await page.goto(ROOT + '?r=dashboard');
		const a1 = await page.evaluate(() => [document.documentElement.getAttribute('data-bs-theme'), document.documentElement.hasAttribute('data-theme'), (document.querySelector('[data-theme-set=system]') || {}).getAttribute && document.querySelector('[data-theme-set=system]').getAttribute('aria-pressed')]);
		await page.emulateMedia({ colorScheme: 'light' });
		await page.waitForTimeout(100);
		const a2 = await page.evaluate(() => document.documentElement.getAttribute('data-bs-theme'));
		check('Auto: with no stored choice the page follows the system (dark, then light when the system changes), Auto is the pressed button', a1[0] === 'dark' && a1[1] === false && a1[2] === 'true' && a2 === 'light', JSON.stringify([a1, a2]));
		// The desktop menu button folds the sidebar to its icons (Metis .sidebar-collapsed), remembered in this browser (gp_sidebar=mini)
		// and applied again on the next page; a second press unfolds it.
		await page.click('header [data-gp-sidebar-toggle]');
		await page.waitForTimeout(400);
		const f1 = await page.evaluate(() => ({ cls: document.getElementById('admin-wrapper').classList.contains('sidebar-collapsed'), w: Math.round(document.getElementById('gp-sidebar').getBoundingClientRect().width),
			saved: localStorage.getItem('gp_sidebar'), exp: document.querySelector('[data-gp-sidebar-toggle]').getAttribute('aria-expanded'), labels: Array.from(document.querySelectorAll('#gp-sidebar .gp-nav-label')).filter((l) => l.getClientRects().length && getComputedStyle(l).display !== 'none').length }));
		await page.goto(ROOT + '?r=rules');
		const f2 = await page.evaluate(() => document.getElementById('admin-wrapper').classList.contains('sidebar-collapsed'));
		await page.click('header [data-gp-sidebar-toggle]');
		await page.waitForTimeout(400);
		const f3 = await page.evaluate(() => ({ cls: document.getElementById('admin-wrapper').classList.contains('sidebar-collapsed'), w: Math.round(document.getElementById('gp-sidebar').getBoundingClientRect().width), saved: localStorage.getItem('gp_sidebar') }));
		check('desktop menu button: folds the sidebar to icons (narrow, no labels, gp_sidebar=mini, aria-expanded=false), kept on the next page, unfolded by a second press',
			f1.cls && f1.w <= 90 && f1.labels === 0 && f1.saved === 'mini' && f1.exp === 'false' && f2 && !f3.cls && f3.w >= 200 && f3.saved === null, JSON.stringify([f1, f2, f3]));
		await page.goto(ROOT + '?r=dashboard');
		// The switch is a menu in the header (Metis): open it, then pick.
		await page.click('header details.gp-theme > summary');
		await page.click('[data-theme-set=dark]');
		const a3 = await page.evaluate(() => [document.documentElement.getAttribute('data-bs-theme'), localStorage.getItem('gp_theme')]);
		await page.click('header details.gp-theme > summary');
		await page.click('[data-theme-set=system]');
		const a4 = await page.evaluate(() => [document.documentElement.getAttribute('data-bs-theme'), localStorage.getItem('gp_theme')]);
		check('theme switch: Dark is stored as gp_theme=dark and applied at once; Auto removes the stored choice and follows the system again', a3[0] === 'dark' && a3[1] === 'dark' && a4[0] === 'light' && a4[1] === null, JSON.stringify([a3, a4]));
		// The Persian path on the Request log: text, an isolated left-to-right island, drawn in Vazirmatn.
		if (process.env.LAYOUT_LOG_FILE) {
			await page.goto(ROOT + '?r=logs&ip=203.0.113.88');
			const fa = await page.evaluate(async (want) => {
				const el = Array.from(document.querySelectorAll('.gp-log-path')).find((e) => e.textContent.indexOf(want.split('/')[1]) >= 0);
				if (!el) { return { found: false }; }
				await document.fonts.ready;
				const cs = getComputedStyle(el), cell = getComputedStyle(el.closest('.gp-ltr'));
				return { found: true, text: el.textContent, bidi: cs.unicodeBidi, cellBidi: cell.unicodeBidi, dir: cs.direction, font: document.fonts.check('12px Vazirmatn', want), kids: el.children.length };
			}, FA_PATH);
			check('Request log: a Persian path is shown decoded, as text, as its own left-to-right bidi island, with Vazirmatn loaded for it',
				fa.found && fa.text === FA_PATH && fa.bidi === 'isolate' && fa.cellBidi === 'isolate' && fa.dir === 'ltr' && fa.font && fa.kids === 0, JSON.stringify(fa));
		}
		await ctx.close();
	}

	// Read-only roles: the same layout, the role banner after the page header.
	const roles = [[OP_USER, OP_PASS, ['dashboard', 'logs', 'settings', 'rules']], [DM_USER, DM_PASS, ['dashboard', 'account']]];
	for (const [u, pw, pages] of roles) {
		if (!u) { continue; }
		const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
		const st = watch(ctx);
		const page = await ctx.newPage();
		await login(page, u, pw);
		for (const p of pages) {
			const resp = await page.goto(ROOT + '?r=' + p);
			const lo = await page.evaluate(layoutProbe);
			check(u + ' ' + p + ': 200 in the Metis layout, read-only (data-readonly=1), the role banner shown', resp.status() === 200 && /\badmin-layout\b/.test(lo.body) && lo.sideShown
				&& (await page.evaluate(() => document.body.getAttribute('data-readonly'))) === '1' && (await page.locator('[data-role-banner], [data-demo-banner]').count()) === 1, JSON.stringify(lo));
		}
		if (u === OP_USER) {
			// A page this role may not open: 403, the "not allowed" page (views/forbidden.php), the Metis error page, with its way back.
			const resp = await page.goto(ROOT + '?r=config_file');
			const lo = await page.evaluate(layoutProbe);
			const back = await page.locator('main a[href="index.php?r=dashboard"]').count();
			check(u + ' config_file: 403, the "not allowed" page as the Metis error page with a link to the Dashboard', resp.status() === 403 && /\badmin-layout\b/.test(lo.body) && lo.err && !lo.side && back >= 1, JSON.stringify(lo));
		}
		check(u + ': nothing fetched from outside, no failed request, no console error', !st.foreign.length && !st.failed.length && !st.errors.length, st.foreign.concat(st.failed, st.errors).slice(0, 5).join(' | '));
		await ctx.close();
	}

	// Every stylesheet the pages loaded: url() only to data: or to the panel's own relative files, no @import, no absolute URL left
	// once the data: URIs (whose SVG carries the w3.org namespace, a name, not a request) are taken out.
	const ctx = await browser.newContext();
	for (const u of cssSeen) {
		const r = await ctx.request.get(u);
		const css = await r.text();
		const urls = (css.match(/url\(\s*(['"]?)([^'")]*)\1\s*\)/g) || []).map((m) => m.replace(/^url\(\s*['"]?|['"]?\s*\)$/g, ''));
		const bad = urls.filter((x) => !/^data:/.test(x) && /^(?:[a-z][a-z0-9+.-]*:|\/\/)/i.test(x));
		const rest = css.replace(/url\(\s*(['"]?)data:[^)]*\)/g, '');
		check('stylesheet ' + u.replace(ORIGIN, '') + ': answers 200, url() only to data: or the panel\'s own files, no @import, no absolute URL',
			r.status() === 200 && !bad.length && !/@import/i.test(css) && !/(?:https?:)?\/\/[a-z0-9-]+\.[a-z]/i.test(rest), bad.slice(0, 3).join(' '));
	}
	check('the pages loaded the panel stylesheets only (Metis, app.css and, where a country flag is shown, flags.css)', Array.from(cssSeen).map((u) => new URL(u).pathname.replace(/^.*\/assets\//, '')).sort().join(',') === 'app.css,flags.css,metis/metis.css', Array.from(cssSeen).join(' '));
	await ctx.close();
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' check(s), ' + passed + ' passed' : 'OK: ' + passed + ' checks');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
