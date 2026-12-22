#!/usr/bin/env node
// The panel's shell on every page, and nothing fetched from anywhere else (2026.12.17; the shell of the redesign since 2026.12.22).
//
//   node scripts/panel-metis-test.js <BASE_URL> <panel-path> <user> <password> [operator-user operator-password [demo-user demo-password]]
//
// Every page of the menu, its sub-pages, the 404 page and the sign-in page, at 1440 and 390 px, in the light and the dark theme
// (the stored choice) and once in Auto (following the system), are opened in Chromium. For each view:
//   - the page answers 200 and is drawn in the shell: the sticky top bar (header.g-top), the sidebar (aside.g-side#gp-sidebar, beside
//     the content from 1024 px, an off-canvas panel opened by the menu button below), main.g-main#main, and below 1024 px the bottom bar
//     (nav.g-bnav); the unknown route answers 404 with the Metis error page (.error-layout, no sidebar);
//   - a redesigned page (Overview, Cases, Traffic with Live, Visitor, Rules, IP lists, Decisions, the Health and jobs pages) loads assets/panel.css alone; a page not converted yet (and the sign-in and error pages)
//     assets/metis/metis.css, assets/app.css, then assets/panel.css; all versioned (a page that shows a country flag adds
//     assets/flags.css after them);
//   - html[data-bs-theme] is the chosen theme, and Auto follows the system setting;
//   - the fonts are loaded from the panel: Outfit on a redesigned page, Inter and (where drawn) the icon font on the others;
//     Vazirmatn is used for Arabic script only;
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
const PAGES = ['dashboard', 'dashboard&view=details', 'dashboard&view=cases', 'live&minutes=60', 'logs', 'logs&act=403,429&act_op=not&ua=curl&ua_op=not&cc=ir', 'identity&id=203.0.113.5', 'overrides',
	'rules', 'rules&new=1', 'iplists', 'iplists&new=1&type=block', 'iplists&test=1&ip=203.0.113.7', 'iplists&new_feed=1&preset=cloudflare', 'geo',
	'models', 'replay', 'labels', 'jobs', 'jobs&job=verify', 'update', 'settings', 'config_file', 'users', 'audit', 'export', 'account', 'no-such-page'];
const VIEWS = [{ w: 1440, h: 900 }, { w: 390, h: 844 }];
// The pages of the redesign (panel.css alone); every other page keeps the Metis stylesheets inside the new shell until it is converted.
const REDESIGNED = (p) => p === 'dashboard' || p === 'dashboard&view=cases' || /^(logs|live|identity|rules|iplists|overrides|jobs|geo|update|audit|export)(&|$)/.test(p);
const METIS_SET = [/^assets\/metis\/metis\.css\?v=[^"]+-[0-9a-f]{8}$/, /^assets\/app\.css\?v=[^"]+-[0-9a-f]{8}$/, /^assets\/panel\.css\?v=[^"]+-[0-9a-f]{8}$/];
const sheetsOk = (links, redesigned) => redesigned ? links.length === 1 && METIS_SET[2].test(links[0]) : links.length === 3 && METIS_SET.every((rx, i) => rx.test(links[i]));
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
	const side = q('aside.g-side#gp-sidebar'), head = q('header.g-top'), main = q('main#main'), menu = q('[data-gp-sidebar-toggle]'), bnav = q('nav.g-bnav');
	return {
		theme: document.documentElement.getAttribute('data-bs-theme'), links,
		body: document.body.className, head: !!head, headSticky: head ? cs(head).position === 'sticky' : false,
		side: !!side, sideShown: side ? cs(side).display !== 'none' && side.getBoundingClientRect().width > 0 && side.getBoundingClientRect().left >= 0 : false,
		mainCls: main ? main.className : '', mainLeft: main ? Math.round(main.getBoundingClientRect().left) : -1,
		sideW: side ? Math.round(side.getBoundingClientRect().width) : 0, menuShown: !!menu && !menu.hidden && cs(menu).display !== 'none',
		bar: !!bnav, barShown: !!bnav && cs(bnav).display !== 'none' && cs(bnav).position === 'fixed' && bnav.getBoundingClientRect().height > 0 && Math.abs(bnav.getBoundingClientRect().bottom - window.innerHeight) <= 1,
		barHidden: !!bnav && cs(bnav).display === 'none', err: !!q('.error-layout'),
		icons: Array.from(document.querySelectorAll('.bi')).some((e) => e.getClientRects().length > 0), font: cs(document.body).fontFamily, over: document.documentElement.scrollWidth - window.innerWidth,
		csp: (window.__gpCsp || []).slice(0, 5),
	};
};
const fontProbe = async () => {
	await document.fonts.ready;
	const ar = await document.fonts.load('16px Vazirmatn', '\u0633\u0644\u0627\u0645');
	const lat = await document.fonts.load('16px Vazirmatn', 'abc');
	return { outfit: (await document.fonts.load('14px Outfit', 'abc')).length > 0, inter: document.fonts.check('14px Inter'), icons: Array.from(document.querySelectorAll('.bi')).some((e) => e.getClientRects().length > 0) ? document.fonts.check('16px bootstrap-icons') : true, vazAr: ar.length > 0, vazLatin: lat.length };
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
			check(tag + ' login: 200, the Metis sign-in page (.auth-layout, .auth-body.gp-login-card, auth-form), the three stylesheets in order and versioned, data-bs-theme=' + theme,
				lr.status() === 200 && (await page.locator('.auth-layout .auth-body.gp-login-card .auth-form input[name=username]').count()) === 1 && lp.theme === theme
				&& sheetsOk(lp.links, false) && lp.over <= 1, JSON.stringify(lp));
			check(tag + ' login: no outside resource in the page', outsideRefs(lhtml).length === 0, outsideRefs(lhtml).join(', '));
			await login(page, USER, PASS);
			for (const p of PAGES) {
				const resp = await page.goto(ROOT + '?r=' + p);
				await page.waitForLoadState('networkidle').catch(() => {});
				const lo = await page.evaluate(layoutProbe);
				const fo = await page.evaluate(fontProbe);
				const html = await page.content();
				const want = p === 'no-such-page' ? 404 : 200;
				const wide = v.w >= 1024, redesigned = REDESIGNED(p);
				if (want === 404) {
					check(tag + ' ' + p + ': answers 404 with the Metis error page (.error-layout, main.error-body#main, no sidebar, no bottom bar), data-bs-theme=' + theme,
						resp.status() === 404 && /\badmin-layout\b/.test(lo.body) && lo.err && !lo.side && !lo.head && !lo.bar && /\berror-body\b/.test(lo.mainCls) && lo.theme === theme && lo.over <= 1, JSON.stringify(lo));
				} else {
					check(tag + ' ' + p + ': answers 200 in the shell (sticky g-top with the menu button, sidebar ' + (wide ? 'beside the content (the button folds it to icons), no bottom bar' : 'off-canvas, opened by the menu button, the bottom bar') + ', g-main), data-bs-theme=' + theme,
						resp.status() === want && (redesigned ? /\bg-new\b/.test(lo.body) : /\badmin-layout\b/.test(lo.body)) && /\bgp-signed-in\b/.test(lo.body) && lo.head && lo.headSticky && lo.side && !lo.err && /\bg-main\b/.test(lo.mainCls) && lo.theme === theme
						&& (wide ? lo.barHidden && lo.sideShown && lo.mainLeft >= lo.sideW - 1 : lo.barShown && !lo.sideShown) && lo.menuShown && lo.over <= 1, JSON.stringify(lo));
				}
				if (redesigned) {
					check(tag + ' ' + p + ': panel.css alone, versioned; Outfit loaded, no Metis icon-font element; Vazirmatn for Arabic script only',
						sheetsOk(lo.links, true) && fo.outfit && !lo.icons && fo.vazAr && fo.vazLatin === 0 && /^"?Outfit"?, "?Vazirmatn"?/.test(lo.font), JSON.stringify(fo) + ' ' + lo.font + ' ' + lo.links.join(' '));
				} else {
					check(tag + ' ' + p + ': the Metis stylesheet, app.css, then panel.css, all versioned; Inter loaded' + (lo.icons ? ', the icon font loaded' : '') + '; Vazirmatn for Arabic script only',
						sheetsOk(lo.links, false) && fo.inter && fo.icons && fo.vazAr && fo.vazLatin === 0 && /^"?Vazirmatn"?, "?Inter"?/.test(lo.font), JSON.stringify(fo) + ' ' + lo.font);
				}
				const refs = outsideRefs(html);
				check(tag + ' ' + p + ': no CSP violation, and no outside resource in the page', !lo.csp.length && !refs.length, lo.csp.concat(refs).join(', '));
			}
			// 2026.12.20: the Bot model card. In the metrics table (Full model / Behaviour only) the row names keep one line and at least
			// 7 rem; it and the gate table each sit in their own named, focusable box that scrolls sideways when the column is narrower than
			// the table (they were squeezed to a letter per line, and on a phone cut off at the screen's edge); the card stays inside the screen.
			// The human false-positive rate is not a column: the table has four, and at 1440 px both tables fit their columns (no sideways
			// scroll; on a phone the metrics table scrolls). Under it one line per row, "Full model: <n> of <m> human identities, at most
			// <x> %", in a list named for the rate, the "?" help next to the first line only; one line each at 1440 px.
			await page.goto(ROOT + '?r=models');
			const mc = await page.evaluate(() => {
				const card = document.getElementById('model-clf'), rem = parseFloat(getComputedStyle(document.documentElement).fontSize);
				const cr = card.getBoundingClientRect();
				const box = (t, sel) => { const b = t.closest(sel); if (!b) { return null; } const r = b.getBoundingClientRect(); return { region: b.getAttribute('role') === 'region' && b.getAttribute('tabindex') === '0' && (b.getAttribute('aria-label') || '') !== '',
					scrolls: /auto|scroll/.test(getComputedStyle(b).overflowX), wide: b.scrollWidth > b.clientWidth + 1, inCard: r.left >= cr.left - 1 && r.right <= cr.right + 1 }; };
				// lines of text (the "?" button's own box is not a line)
				const lines = (el) => {
					const tops = new Set(), w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
					for (let n = w.nextNode(); n; n = w.nextNode()) {
						if (!n.textContent.trim() || n.parentElement.closest('.gp-tip')) { continue; }
						const rg = document.createRange(); rg.selectNodeContents(n);
						Array.from(rg.getClientRects()).filter((r) => r.width > 1).forEach((r) => tops.add(Math.round(r.top)));
					}
					return tops.size;
				};
				const metrics = Array.from(card.querySelectorAll('[data-clf-confusion]')).map((t) => ({ box: box(t, '[data-clf-metrics-scroll]'), cols: t.querySelectorAll('thead th').length,
					names: Array.from(t.querySelectorAll('tbody td.gp-clf-metrics-name')).map((td) => { const rg = document.createRange(); rg.selectNodeContents(td); return { em: +(td.getBoundingClientRect().width / rem).toFixed(1), lines: rg.getClientRects().length }; }) }));
				const gates = Array.from(card.querySelectorAll('[data-clf-gates]')).map((t) => ({ box: box(t, '[data-clf-gates-scroll]'), first: +(t.querySelector('tbody td').getBoundingClientRect().width / rem).toFixed(1) }));
				const fpr = Array.from(card.querySelectorAll('ul[data-clf-fpr-lines]')).map((ul) => ({ name: ul.getAttribute('aria-label'), after: !!(ul.previousElementSibling && ul.previousElementSibling.matches('[data-clf-metrics-scroll]')),
					rows: Array.from(ul.children).map((li) => { const c = li.cloneNode(true); c.querySelectorAll('.gp-tip').forEach((t) => t.remove());
						return { text: c.textContent.trim(), tip: li.querySelectorAll('.gp-tip-btn').length, lines: lines(li) }; }) }));
				return { metrics, gates, fpr, card: [Math.round(cr.left), Math.round(cr.right)], vw: document.documentElement.clientWidth };
			});
			check(tag + ' models: the Bot model card\'s metrics tables name their rows on one line, at least 7 rem wide, each table in a named scroll region inside the card'
				+ (v.w < 992 ? ', the metrics table scrolling sideways (not squeezed)' : ', both tables fitting their columns (no sideways scroll)') + '; the gate tables in theirs; the card inside the screen',
				mc.metrics.length === 2 && mc.metrics.every((m) => m.names.length === 2 && m.names.every((n) => n.em >= 7 && n.lines === 1) && m.box && m.box.region && m.box.scrolls && m.box.inCard && (v.w >= 992 ? !m.box.wide : m.box.wide))
				&& mc.gates.length === 2 && mc.gates.every((g) => g.box && g.box.region && g.box.scrolls && g.box.inCard && g.first >= 8.5 && (v.w < 992 || !g.box.wide)) && mc.card[0] >= 0 && mc.card[1] <= mc.vw + 1, JSON.stringify(mc));
			check(tag + ' models: the metrics table has four columns (no false-positive column); under it "Full model: <n> of <m> human identities, at most <x> %" and "Behaviour only: …", '
				+ 'in a list named "Human false positives (95 % upper bound)", the "?" help next to the first line only' + (v.w >= 992 ? ', each on one line' : ''),
				mc.metrics.every((m) => m.cols === 4) && mc.fpr.length === 2 && mc.fpr.every((f) => f.name === 'Human false positives (95 % upper bound)' && f.after && f.rows.length === 2
					&& /^Full model: \d+ of \d+ human identities, at most [\d.]+ %$/.test(f.rows[0].text) && /^Behaviour only: \d+ of \d+ human identities, at most [\d.]+ %$/.test(f.rows[1].text)
					&& f.rows[0].tip === 1 && f.rows[1].tip === 0 && (v.w < 992 || f.rows.every((r) => r.lines === 1))), JSON.stringify(mc.fpr));
			// 2026.12.20: the IP lists table's row actions. Each row shows its state control (On / Test / Off) and the "…" menu (a <details>
			// named for the list); Edit, Entries, Export and Delete are entries of that menu. Open, the list is drawn above the table's
			// scroll box (fixed, inside the screen, nothing on top of it), Delete last and red.
			await page.goto(ROOT + '?r=iplists');
			const rm = await page.evaluate(() => Array.from(document.querySelectorAll('[data-ipl="lists-table"] tbody tr')).map((tr) => {
				const shown = Array.from(tr.querySelectorAll('button, a.btn, summary')).filter((e) => !e.classList.contains('gp-tip-btn') && !e.closest('details:not([open]) > :not(summary)'));
				const d = tr.querySelector('details[data-row-menu][data-gp-dropdown]');
				const hs = shown.filter((e) => e.tagName !== 'SUMMARY').map((e) => e.getBoundingClientRect().height);
				return { shown: shown.map((e) => e.tagName === 'SUMMARY' ? 'menu' : e.textContent.trim()), even: hs.length === 3 && Math.max(...hs) - Math.min(...hs) <= 1, name: d ? d.querySelector('summary').getAttribute('aria-label') : '',
					links: d ? Array.from(d.querySelectorAll('a.dropdown-item')).map((a) => a.textContent.trim()) : [],
					forms: d ? Array.from(d.querySelectorAll('form[method=post]')).map((f) => Array.from(f.elements).map((e) => e.name + (e.type === 'submit' ? '=' + e.value : '')).join(',') + (f.hasAttribute('data-confirm') ? ' confirm' : '')) : [] };
			}));
			const stateForms = await page.evaluate(() => Array.from(document.querySelectorAll('[data-ipl="lists-table"] form[data-state]')).map((f) => Array.from(f.elements).map((e) => e.name + '=' + (e.name === 'csrf' || e.name === 'id' ? '' : e.value)).join(',')));
			check(tag + ' iplists: every row of the Lists table shows On / Test / Off (equally high) and the "…" menu ("More actions: <list>") only; the menu holds Edit, Entries, Export and Delete (csrf, id, do) with its confirmation; the state control posts mode or enabled with do=set',
				rm.length >= 2 && rm.some((r) => r.name === 'More actions: Hosting ranges') && rm.every((r) => ((JSON.stringify(r.shown) === '["On","Test","Off","menu"]' && r.even) || JSON.stringify(r.shown) === '["menu"]' /* kept by a feed */) && /^More actions: /.test(r.name) && JSON.stringify(r.links) === '["Edit","Entries","Export"]'
					&& JSON.stringify(r.forms) === '["csrf,id,do=delete confirm"]')
				&& stateForms.length === rm.filter((r) => r.shown.length === 4).length && stateForms.every((f) => f === 'csrf=,do=set,id=,enabled=1,mode=enforce,mode=monitor,enabled=0'), JSON.stringify([rm, stateForms]));
			const ms = 'summary[aria-label="More actions: Hosting ranges"]';
			await page.click(ms);
			await page.waitForTimeout(100);
			const op1 = await page.evaluate((sel) => {
				// s: the <details> box, which is the button's box at rest (the Metis button lifts 1 px on hover, a 0.2 s transition)
				const d = document.querySelector(sel).parentElement, m = d.querySelector('.dropdown-menu'), r = m.getBoundingClientRect(), s = d.getBoundingClientRect();
				const del = m.querySelector('.gp-rowmenu-danger'), ed = m.querySelector('a.dropdown-item'), dr = del.getBoundingClientRect();
				const hit = document.elementFromPoint(dr.left + dr.width / 2, dr.top + dr.height / 2);
				const rgb = (c) => (c.match(/\d+(\.\d+)?/g) || []).map(Number);
				const dc = rgb(getComputedStyle(del).color), ec = getComputedStyle(ed).color;
				const items = Array.from(m.querySelectorAll('.dropdown-item'));
				return { open: d.open, fixed: getComputedStyle(m).position === 'fixed', inside: r.left >= 0 && r.right <= document.documentElement.clientWidth && r.top >= 0 && r.bottom <= window.innerHeight,
					endAligned: Math.abs(r.right - s.right) <= 1 || r.right <= document.documentElement.clientWidth - 7, nextTo: Math.abs(r.top - s.bottom - 4) <= 1 || Math.abs(r.bottom - s.top + 4) <= 1,
					onTop: hit === del, last: items[items.length - 1] === del, red: dc[0] > dc[1] + 40 && dc[0] > dc[2] + 40 && getComputedStyle(del).color !== ec,
					tall: [Math.round(s.height), Math.min.apply(null, items.map((i) => Math.round(i.getBoundingClientRect().height)))] };
			}, ms);
			check(tag + ' iplists: the open row menu is placed next to its button, above the table\'s scroll box (fixed, inside the screen, nothing covering it), Delete last and red'
				+ (v.w < 992 ? ', button and entries at least 40 px high' : ''),
				op1.open && op1.fixed && op1.inside && op1.endAligned && op1.nextTo && op1.onTop && op1.last && op1.red && (v.w >= 992 || (op1.tall[0] >= 40 && op1.tall[1] >= 40)), JSON.stringify(op1));
			await page.click('#ipl-lists > .g-ch', { position: { x: 4, y: 4 } });
			const shut1 = await page.evaluate((sel) => document.querySelector(sel).parentElement.open, ms);
			check(tag + ' iplists: a click outside closes the row menu', shut1 === false);
			if (theme === 'light') {
				// The keyboard: Enter opens, ArrowDown goes to the first entry, End to Delete, Escape closes and returns the focus to the
				// button; ArrowDown on the closed button opens it at the first entry, and Shift+Tab out of the menu closes it.
				await page.focus(ms);
				await page.keyboard.press('Enter');
				await page.keyboard.press('ArrowDown');
				const k1 = await page.evaluate(() => (document.activeElement.textContent || '').trim());
				await page.keyboard.press('End');
				const k2 = await page.evaluate(() => (document.activeElement.textContent || '').trim());
				await page.keyboard.press('ArrowDown');
				const k3 = await page.evaluate(() => (document.activeElement.textContent || '').trim());
				await page.keyboard.press('Escape');
				const k4 = await page.evaluate((sel) => ({ open: document.querySelector(sel).parentElement.open, focus: document.activeElement === document.querySelector(sel) }), ms);
				await page.keyboard.press('ArrowDown');
				const k5 = await page.evaluate((sel) => ({ open: document.querySelector(sel).parentElement.open, focus: (document.activeElement.textContent || '').trim() }), ms);
				await page.keyboard.press('Shift+Tab');
				await page.keyboard.press('Shift+Tab');
				const k6 = await page.evaluate((sel) => document.querySelector(sel).parentElement.open, ms);
				check(tag + ' iplists: the row menu works from the keyboard (Enter opens, arrows / End move through the entries, Escape closes and the focus returns to "…", ArrowDown opens it, Tab out closes it)',
					k1 === 'Edit' && k2 === 'Delete' && k3 === 'Edit' && !k4.open && k4.focus && k5.open && k5.focus === 'Edit' && k6 === false, JSON.stringify([k1, k2, k3, k4, k5, k6]));
				// Delete keeps its confirmation: dismissed, nothing is deleted.
				let asked = '';
				const before = await page.evaluate(() => document.querySelectorAll('[data-ipl="lists-table"] tbody tr').length);
				page.once('dialog', (dg) => { asked = dg.message(); dg.dismiss(); });
				await page.click(ms);
				await page.click('details[open] .gp-rowmenu-danger');
				await page.waitForTimeout(300);
				const kept = await page.evaluate(() => ({ url: location.search, rows: document.querySelectorAll('[data-ipl="lists-table"] tbody tr').length }));
				check(tag + ' iplists: Delete in the row menu asks for confirmation first; dismissed, the list stays', asked !== '' && kept.url === '?r=iplists' && kept.rows === before, JSON.stringify([asked, before, kept]));
			}
			// The phone menu: the button opens the sidebar over the page and Escape closes it again.
			if (v.w < 1024) {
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
		const f1 = await page.evaluate(() => ({ cls: document.getElementById('gp-shell').classList.contains('g-mini'), w: Math.round(document.getElementById('gp-sidebar').getBoundingClientRect().width),
			saved: localStorage.getItem('gp_sidebar'), exp: document.querySelector('[data-gp-sidebar-toggle]').getAttribute('aria-expanded'), labels: Array.from(document.querySelectorAll('#gp-sidebar .g-nav > span')).filter((l) => l.getClientRects().length && l.getBoundingClientRect().width > 2 && getComputedStyle(l).display !== 'none').length,
			named: Array.from(document.querySelectorAll('#gp-sidebar .g-nav')).every((a) => (a.getAttribute('title') || '') !== '') }));
		await page.goto(ROOT + '?r=rules');
		const f2 = await page.evaluate(() => document.getElementById('gp-shell').classList.contains('g-mini'));
		await page.click('header [data-gp-sidebar-toggle]');
		await page.waitForTimeout(400);
		const f3 = await page.evaluate(() => ({ cls: document.getElementById('gp-shell').classList.contains('g-mini'), w: Math.round(document.getElementById('gp-sidebar').getBoundingClientRect().width), saved: localStorage.getItem('gp_sidebar') }));
		check('desktop menu button: folds the sidebar to icons (narrow, no labels, gp_sidebar=mini, aria-expanded=false), kept on the next page, unfolded by a second press',
			f1.cls && f1.w <= 90 && f1.labels === 0 && f1.named && f1.saved === 'mini' && f1.exp === 'false' && f2 && !f3.cls && f3.w >= 200 && f3.saved === null, JSON.stringify([f1, f2, f3]));
		await page.goto(ROOT + '?r=dashboard');
		// The switch is a menu in the header: open it, then pick.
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
				const el = Array.from(document.querySelectorAll('[data-logs="rows"] td.g-el > .g-ltr')).find((e) => e.textContent.indexOf(want.split('/')[1]) >= 0);
				if (!el) { return { found: false }; }
				await document.fonts.ready;
				const cs = getComputedStyle(el), cell = cs;   // the island itself: the cell around it keeps the page's direction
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
			check(u + ' ' + p + ': 200 in the shell, read-only (data-readonly=1), the role banner shown', resp.status() === 200 && /\b(admin-layout|g-new)\b/.test(lo.body) && lo.sideShown
				&& (await page.evaluate(() => document.body.getAttribute('data-readonly'))) === '1' && (await page.locator('[data-role-banner], [data-demo-banner]').count()) === 1, JSON.stringify(lo));
		}
		if (u === OP_USER) {
			// A page this role may not open: 403, the "not allowed" page (views/forbidden.php), the Metis error page, with its way back.
			const resp = await page.goto(ROOT + '?r=config_file');
			const lo = await page.evaluate(layoutProbe);
			const back = await page.locator('main a[href="index.php?r=dashboard"]').count();
			check(u + ' config_file: 403, the "not allowed" page as the Metis error page with a link to the Dashboard', resp.status() === 403 && /\badmin-layout\b/.test(lo.body) && lo.err && !lo.side && back >= 1, JSON.stringify(lo));
			// 2026.12.20: the IP lists row menu for a role that may only read: the entry says View, the POST entries are disabled.
			await page.goto(ROOT + '?r=iplists');
			const ro = await page.evaluate(() => { const d = document.querySelector('[data-ipl="lists-table"] details[data-row-menu]'); return d ? { links: Array.from(d.querySelectorAll('a.dropdown-item')).map((a) => a.textContent.trim()),
				posts: Array.from(d.querySelectorAll('form[method=post] button')).map((b) => b.disabled), menu: !d.querySelector('summary').hasAttribute('disabled') } : null; });
			check(u + ' iplists: the row menu opens for a read-only role, with View, Entries and Export, its Delete disabled, and no state control', !!ro && ro.menu && JSON.stringify(ro.links) === '["View","Entries","Export"]' && ro.posts.length === 1 && ro.posts.every(Boolean)
				&& (await page.locator('[data-ipl="lists-table"] form[data-state]').count()) === 0, JSON.stringify(ro));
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
	check('the pages loaded the panel stylesheets only (panel.css, Metis, app.css and, where a country flag is shown, flags.css)', Array.from(cssSeen).map((u) => new URL(u).pathname.replace(/^.*\/assets\//, '')).sort().join(',') === 'app.css,flags.css,metis/metis.css,panel.css', Array.from(cssSeen).join(' '));
	await ctx.close();
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' check(s), ' + passed + ' passed' : 'OK: ' + passed + ' checks');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
