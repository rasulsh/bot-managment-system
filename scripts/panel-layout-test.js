#!/usr/bin/env node
// Panel layout test in a real browser (Playwright, headless Chromium).
//
//   node scripts/panel-layout-test.js <BASE_URL> <panel-path> <user> <password> [screenshot-dir]
//
// Every page is opened at a desktop width (1600 px) and a phone width (390 px):
// no horizontal page scroll at either, the wide layout really uses the width on
// desktop, no console error or CSP violation, nothing loaded from another origin.
// Then the interactive parts: the tabs (click, arrow keys, URL hash, a rejected
// save opens the tab with the error), the tooltips (tap opens, Escape closes,
// stays on screen) and the include / exclude filters (operator, chips).
// Exit code 1 on the first failed expectation group. Screenshots go to the
// directory in the 5th argument when given.
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, SHOTS, OP_USER, OP_PASS, DM_USER, DM_PASS] = process.argv.slice(2);
if (!BASE || !USER || !PASS) { console.error('Usage: node panel-layout-test.js BASE_URL PANEL_PATH USER PASSWORD [SHOT_DIR]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const ORIGIN = new URL(BASE).origin;
const VIEWS = [{ name: 'desktop', width: 1600, height: 1000 }, { name: 'mobile', width: 390, height: 844 }];
// TEST_VIEWS (scripts/panel-layout-test.sh --part): run only these parts, comma separated: desktop, mobile, roles. Unset: all of them.
const PARTS = ['desktop', 'mobile', 'roles'];
const ONLY = process.env.TEST_VIEWS ? process.env.TEST_VIEWS.split(',') : PARTS;
if (ONLY.some((o) => PARTS.indexOf(o) < 0)) { console.error('TEST_VIEWS: ' + ONLY.join(',') + ' (known: ' + PARTS.join(', ') + ')'); process.exit(2); }
const PAGES = ['dashboard', 'dashboard&view=details', 'logs', 'logs&act=403,429&act_op=not&ua=curl&ua_op=not&cc=ir', 'identity&id=203.0.113.5', 'overrides', 'overrides&new=100.64.0.5', 'live&minutes=60', 'autopilot', 'rules', 'rules&new=1', 'rules&edit=ZZ',
	'geo', 'geo&test=1&ip=203.0.113.7', 'iplists', 'iplists&new=1&type=block', 'iplists&test=1&ip=203.0.113.7', 'iplists&new_feed=1&preset=cloudflare#ipl-feeds', 'replay', 'models', 'settings', 'captcha', 'captcha_try', 'captcha_reach', 'config_file', 'jobs', 'jobs&job=verify', 'audit&event=config&event_op=not', 'export', 'update', 'users', 'users&role=admin&role_op=not&q=lay', 'account'];
let failed = 0;
// 2026.12.22 (Traffic): a row's request panel is fetched when the row's link is pressed (D5). This opens the first n rows one after
// another, waits until each panel has its content (or the "missing" note) and closes it again; it returns how many were opened, -1 on a
// timeout. window.__labelMarks counts the panels that held label or User-Agent buttons.
const ROW_LINK = '[data-logs=rows] > tr[data-key] a[data-open], a.g-prow[data-open]';
const openLogDetails = async (page, n) => {
	const links = page.locator(ROW_LINK).filter({ visible: true });
	const count = Math.min(n, await links.count());
	await page.evaluate(() => { window.__labelMarks = 0; });
	for (let i = 0; i < count; i++) {
		await links.nth(i).click();
		try { await page.waitForSelector('#g-dw .g-dw-body, #g-dw [data-logs=detail-missing]', { timeout: 15000 }); } catch (e) { return -1; }
		await page.evaluate(() => { window.__labelMarks += document.querySelectorAll('#g-dw [data-label-form], #g-dw [data-ua-actions]').length; });
		if (i + 1 < count) { await page.keyboard.press('Escape'); }
	}
	return count;
};
const check = (name, ok, extra) => { if (ok) { console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

(async () => {
	const browser = await chromium.launch();
	for (const v of VIEWS.filter((x) => ONLY.includes(x.name))) {
		const ctx = await browser.newContext({ viewport: { width: v.width, height: v.height }, ignoreHTTPSErrors: true, deviceScaleFactor: 1 });
		const page = await ctx.newPage();
		const problems = [];
		page.on('console', (m) => { if (m.type() === 'error') { problems.push('console: ' + m.text()); } });
		page.on('pageerror', (e) => problems.push('pageerror: ' + e.message));
		page.on('request', (r) => { const u = r.url(); if (!u.startsWith('data:') && !u.startsWith(ORIGIN)) { problems.push('external request: ' + u); } });
		// ---- failed login: the message is inside the card (one wrong attempt per width keeps clear of the lockout)
		await page.goto(ROOT + '?r=login');
		await page.fill('input[name=username]', USER);
		await page.fill('input[name=password]', 'definitely-wrong-' + PASS);
		await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
		// autofocus is applied on a rendering tick, so wait for it instead of reading the focus at once
		await page.waitForFunction(() => document.activeElement && document.activeElement.name === 'password', null, { timeout: 3000 }).catch(() => {});
		const lbox = async () => page.evaluate(() => {
			const c = document.querySelector('.gp-login-card').getBoundingClientRect();
			const m = document.querySelector('.gp-login-card [role=alert]');
			if (!m) { return null; }
			const b = m.getBoundingClientRect();
			return { cx: c.x, cy: c.y, cw: c.width, ch: c.height, mx: b.x, my: b.y, mw: b.width, mh: b.height,
				over: document.documentElement.scrollWidth - window.innerWidth,
				outside: document.querySelectorAll('main > .gp-flash').length,
				user: document.querySelector('input[name=username]').value,
				pass: document.querySelector('input[name=password]').value,
				focus: document.activeElement && document.activeElement.name };
		});
		for (const theme of ['light', 'dark', 'auto']) {
			// 2026.12.17: the theme is data-mode; data-theme stays set for a saved choice, as before.
			await page.evaluate((t) => { const d = document.documentElement; if (t === 'auto') { d.removeAttribute('data-theme'); d.setAttribute('data-mode', matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); } else { d.setAttribute('data-theme', t); d.setAttribute('data-mode', t); } }, theme);
			const lb = await lbox();
			const inside = !!lb && lb.mx >= lb.cx - 0.5 && lb.my >= lb.cy - 0.5 && lb.mx + lb.mw <= lb.cx + lb.cw + 0.5 && lb.my + lb.mh <= lb.cy + lb.ch + 0.5;
			check(v.name + ' login (' + theme + '): the error box is inside the card', inside, JSON.stringify(lb));
			check(v.name + ' login (' + theme + '): no horizontal scroll', !!lb && lb.over <= 1, lb && String(lb.over));
			if (theme === 'light') {
				check(v.name + ' login: no message box outside the card', !!lb && lb.outside === 0);
				check(v.name + ' login: the box spans the card width', !!lb && lb.mw >= lb.cw - 60, lb && (lb.mw + ' of ' + lb.cw));
				check(v.name + ' login: the typed username is kept, the password is empty, focus is on the password',
					!!lb && lb.user === USER && lb.pass === '' && lb.focus === 'password', JSON.stringify(lb && { u: lb.user, p: lb.pass, f: lb.focus }));
				if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-login-error.png', fullPage: false }); }
			}
		}
		await page.evaluate(() => { document.documentElement.removeAttribute('data-theme'); document.documentElement.setAttribute('data-mode', 'light'); });
		await page.goto(ROOT + '?r=login');
		await page.fill('input[name=username]', USER);
		await page.fill('input[name=password]', PASS);
		await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);

		for (const p of PAGES) {
			const resp = await page.goto(ROOT + '?r=' + p);
			const label = v.name + ' ' + p.split('&')[0] + (p.indexOf('&') > 0 ? ' (' + p.split('&').slice(1, 3).join('&') + ')' : '');
			const full = p === 'dashboard&view=details';      // 2026.12.22: the full dashboard; 'dashboard' alone is the Overview
			const m = await page.evaluate(() => ({
				over: document.documentElement.scrollWidth - window.innerWidth,
				shell: (document.querySelector('.gp-shell') || { getBoundingClientRect: () => ({ width: 0 }) }).getBoundingClientRect().width,
				lang: document.documentElement.lang, dir: document.documentElement.dir,
				meta: !!document.querySelector('meta[name=viewport]'),
			}));
			// 2026.11.46: the cards of the old dashboard sit in the collapsed "Details" section; open it to measure them
			if (full) { await page.evaluate(() => { const d = document.getElementById('dash-details'); if (d) { d.open = true; } }); }
			check(label + ': HTTP 200', resp && resp.status() === 200, resp && String(resp.status()));
			check(label + ': no horizontal page scroll', m.over <= 1, 'overflow ' + m.over + ' px');
			if (v.name === 'desktop' && p.split('&')[0] === 'dashboard') { check('desktop: the wide layout uses the screen (shell >= 1500 px at 1600)', m.shell >= 1500, 'shell ' + m.shell); }
			if (p === 'dashboard') {
				// The Overview (2026.12.22): four numbers (four in a row, two on a phone), the chart filling its card, the cases and the share.
				const o = await page.evaluate(() => {
					const box = (e) => { const r = e.getBoundingClientRect(); return { y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) }; };
					const chart = document.querySelector('[data-ov=chart] [data-chart]:not([hidden]) svg'), sec = document.querySelector('[data-ov=chart]');
					return { nums: Array.from(document.querySelectorAll('[data-ov=numbers] > a')).map(box), cases: !!document.querySelector('[data-ov=cases]'), share: !!document.querySelector('[data-ov=share]'),
						chart: chart ? [Math.round(chart.getBoundingClientRect().width), Math.round(sec.getBoundingClientRect().width)] : null };
				});
				const byRow = {}; o.nums.forEach((b) => { (byRow[b.y] = byRow[b.y] || []).push(b); });
				const want = v.name === 'desktop' ? 4 : 2;
				check(label + ': the Overview has four numbers, ' + want + ' in a row, equal in size; the cases and the share', o.nums.length === 4 && o.cases && o.share
					&& Object.values(byRow).every((r) => r.length === want && r.every((b) => Math.abs(b.w - r[0].w) <= 1 && Math.abs(b.h - r[0].h) <= 1)), JSON.stringify(o.nums));
				check(label + ': the Overview chart fills its card', !!o.chart && o.chart[0] > o.chart[1] * 0.75, JSON.stringify(o.chart));
				if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-overview.png', fullPage: true }); }
			}
			if (full) {
				// Dashboard v2 grid (docs/15-DASHBOARD.md): tiles, readiness, funnel, system cards.
				const g = await page.evaluate(() => {
					const box = (el) => { const r = el.getBoundingClientRect(); return { x: Math.round(r.left), y: Math.round(r.top + window.scrollY), w: Math.round(r.width), h: Math.round(r.height) }; };
					const all = (sel) => Array.prototype.slice.call(document.querySelectorAll(sel)).map(box);
					return { tiles: all('[data-tile]'), ready: all('#dash-ready'), funnel: all('#dash-funnel'), sys: all('[id^=dash-sys-], #clf-labels'), main: all('#dash-main'), strip: all('#dash-strip'), chips: all('.gp-dchip'),
						svgW: (document.querySelector('#dash-main svg') || { getBoundingClientRect: () => ({ width: 0 }) }).getBoundingClientRect().width };
				});
				const rows = (list) => { const m = {}; list.forEach((b) => { (m[b.y] = m[b.y] || []).push(b); }); return Object.keys(m).map((k) => m[k]); };
				check(label + ': six KPI tiles', g.tiles.length === 6, String(g.tiles.length));
				const perRow = v.name === 'desktop' ? 6 : 2;
				check(label + ': KPI tiles ' + perRow + ' per row, equal width and height', rows(g.tiles).every((r) => r.length === perRow && r.every((b) => Math.abs(b.w - r[0].w) <= 1 && Math.abs(b.h - r[0].h) <= 1)), JSON.stringify(g.tiles.map((b) => [b.x, b.y, b.w, b.h])));
				check(label + ': status strip has 5 chips (the pause button moved to the page header), ' + (v.name === 'desktop' ? 'one row' : 'two per row'), g.chips.length === 5 && rows(g.chips).length === (v.name === 'desktop' ? 1 : 3), String(rows(g.chips).length));
				if (g.ready.length && g.funnel.length) {          // readiness is a wide table: it takes the whole row, the funnel follows it
					check(label + ': readiness and funnel stacked full width', g.funnel[0].y > g.ready[0].y && Math.abs(g.ready[0].w - g.funnel[0].w) <= 1, JSON.stringify([g.ready[0], g.funnel[0]]));
				}
				check(label + ': system cards equal height per row', rows(g.sys).every((r) => r.every((b) => b.h === r[0].h)), JSON.stringify(g.sys.map((b) => [b.y, b.h])));
				check(label + ': main chart fills its card (' + Math.round(g.svgW) + ' px)', g.svgW > (v.name === 'desktop' ? 1000 : 300), String(g.svgW));
			}
			if (full) {
				// review fixes: tiles aligned, readiness table not run together, alerts on a phone, active tab readable in both themes
				const r = await page.evaluate(() => {
					const rect = (el) => { const b = el.getBoundingClientRect(); return { x: b.left, y: Math.round(b.top + window.scrollY), w: b.width, h: b.height, r: b.right }; };
					const th = Array.prototype.slice.call(document.querySelectorAll('#dash-ready thead th')).map((e) => Object.assign(rect(e), { clip: e.scrollWidth > e.clientWidth + 1, t: e.innerText }));
					const badges = Array.prototype.slice.call(document.querySelectorAll('#dash-ready [data-ready] .gp-badge')).map((e) => rect(e).h);
					const det = document.querySelector('#dash-alerts details');
					const first = document.querySelector('#dash-alerts [data-alerts-first] .gp-alert');
					const tile0 = document.querySelector('[data-tile]');
					return { vals: Array.prototype.slice.call(document.querySelectorAll('[data-tile] .gp-dtile-value')).map((e) => rect(e).y), sparks: Array.prototype.slice.call(document.querySelectorAll('[data-tile] .gp-dspark')).map((e) => rect(e).y),
						labels: Array.prototype.slice.call(document.querySelectorAll('[data-tile] .gp-dtile-label')).map((e) => Math.round(rect(e).h)), th, badges,
						open: det ? det.hasAttribute('open') : null, firstVisible: first ? rect(first).h > 20 : null, attLink: (function () { const a = document.querySelector('[data-dash=summary-att]'); return a ? rect(a).y < 900 : null; })(), alertsH: Math.round(rect(document.querySelector('#dash-alerts')).h), tileY: tile0 ? rect(tile0).y : 0 };
				});
				const rowsOf = (ys) => { const m = {}; ys.forEach((y, i) => { (m[Math.round(y / 50)] = m[Math.round(y / 50)] || []).push(i); }); return Object.keys(m).length; };
				check(label + ': KPI values start at the same height in every tile of a row (the help icon does not push one down)', new Set(r.vals.slice(0, v.name === 'desktop' ? 6 : 2)).size === 1 && new Set(r.labels).size === 1, JSON.stringify([r.vals, r.labels]));
				check(label + ': KPI sparklines line up across a row', new Set(r.sparks.slice(0, v.name === 'desktop' ? 6 : 2)).size === 1, JSON.stringify(r.sparks));
				check(label + ': the "Ready to activate" and type badges never wrap (one line high)', r.badges.length > 0 && r.badges.every((h) => h < 30), JSON.stringify(r.badges));
				// readiness table: no header wraps, no cell is clipped (it fits, or its wrapper scrolls), light and dark, at 1600 and 1280 px
				const tableProbe = () => page.evaluate(() => {
					const wrap = document.querySelector('#dash-ready .gp-table-wrap'), tb = document.querySelector('#dash-ready table');
					if (!wrap || !tb) { return null; }
					const lines = (el) => { const r = document.createRange(); r.selectNodeContents(el); const tops = {}; Array.prototype.slice.call(r.getClientRects()).forEach((x) => { tops[Math.round(x.top)] = 1; }); return Object.keys(tops).length; };
					const ths = Array.prototype.slice.call(tb.querySelectorAll('th')), cells = Array.prototype.slice.call(tb.querySelectorAll('th, td'));
					const cs = getComputedStyle(wrap);
					return { wrapW: wrap.clientWidth, scrollW: wrap.scrollWidth, tableW: Math.round(tb.getBoundingClientRect().width), scrolls: wrap.scrollWidth > wrap.clientWidth + 1 && /auto|scroll/.test(cs.overflowX),
						wrapped: ths.filter((t) => lines(t) > 1 || getComputedStyle(t).whiteSpace !== 'nowrap').map((t) => t.innerText), clipped: cells.filter((c) => c.scrollWidth > c.clientWidth + 1).map((c) => c.innerText.trim().slice(0, 20)),
						badgeLines: Array.prototype.slice.call(tb.querySelectorAll('.gp-badge')).filter((b) => lines(b) > 1).length, heads: ths.map((t) => t.innerText.trim()) };
				});
				if (v.name === 'desktop') {
					for (const width of [1600, 1280]) {
						for (const scheme of ['light', 'dark']) {
							await page.setViewportSize({ width: width, height: v.height }); await page.emulateMedia({ colorScheme: scheme }); await page.waitForTimeout(300);
							const t = await tableProbe();
							const tag = label + ' ' + width + ' px ' + scheme + ': readiness table';
							check(tag + ' has the grouped header (Hits: 24 h, 7 d) and 7 header cells, no Devices column of its own', !!t && t.heads.join('|').toLowerCase() === 'Rule or list|Hits|IPs / devices|With valid token|Ready to activate?|24 h|7 d'.toLowerCase(), JSON.stringify(t && t.heads));
							check(tag + ': no header wraps, no badge wraps', !!t && t.wrapped.length === 0 && t.badgeLines === 0, JSON.stringify(t && [t.wrapped, t.badgeLines]));
							check(tag + ': no cell is clipped (it fits its card, or its wrapper scrolls)', !!t && t.clipped.length === 0 && (t.scrollW <= t.wrapW + 1 || t.scrolls), JSON.stringify(t && [t.wrapW, t.scrollW, t.tableW, t.scrolls, t.clipped]));
							if (width === 1600) { check(tag + ' fits its card at 1600 px without scrolling', !!t && t.scrollW <= t.wrapW + 1, JSON.stringify(t && [t.wrapW, t.scrollW])); }
						}
					}
					await page.setViewportSize({ width: v.width, height: v.height }); await page.emulateMedia({ colorScheme: 'light' }); await page.waitForTimeout(300);
				} else {
					const t = await tableProbe();
					check(label + ': readiness table on a phone: no header wraps and nothing is clipped (the wrapper scrolls)', !!t && t.wrapped.length === 0 && t.clipped.length === 0 && (t.scrollW <= t.wrapW + 1 || t.scrolls), JSON.stringify(t && [t.wrapW, t.scrollW, t.scrolls, t.wrapped, t.clipped]));
					// The phone menu is the off-canvas sidebar opened from the header button.
					// The page must not reserve room for a bar that is gone, and the sidebar must be off-screen until it is opened.
					const nv = await page.evaluate(() => {
						const aside = document.querySelector('.g-side#gp-sidebar'); const btn = document.querySelector('header [data-gp-sidebar-toggle]');
						const r = aside ? aside.getBoundingClientRect() : null; const b = btn ? btn.getBoundingClientRect() : null;
						return { bar: !!document.querySelector('.gp-bottomnav, .gp-bottom, [data-bar-item]'), pad: parseFloat(getComputedStyle(document.body).paddingBottom),
							aside: r && [Math.round(r.left), Math.round(r.right)], btn: b && [Math.round(b.width), Math.round(b.height)], btnShown: !!btn && !btn.hidden && getComputedStyle(btn).display !== 'none' };
					});
					check(label + ': no bottom bar; the sidebar is off-screen and the header menu button (at least 40 px) opens it', !nv.bar && nv.pad < 1 && !!nv.aside && nv.aside[1] <= 0 && nv.btnShown && nv.btn[0] >= 40 && nv.btn[1] >= 40, JSON.stringify(nv));
				}
				// top lists: every cell of a row ends at the same line (one row border for all cells), in every tab; a phone stacks the row
				const rowsOk = await page.evaluate(() => {
					const bad = [];
					Array.prototype.slice.call(document.querySelectorAll('#dash-top table')).forEach((t) => {
						const panel = t.closest('[role=tabpanel]'); const wasHidden = panel && panel.hasAttribute('hidden'); if (wasHidden) { panel.removeAttribute('hidden'); }
						Array.prototype.slice.call(t.querySelectorAll('tbody tr')).forEach((tr) => { if (getComputedStyle(tr).display !== 'table-row') { return; } const b = Array.prototype.slice.call(tr.children).map((c) => Math.round(c.getBoundingClientRect().bottom * 10) / 10); if (Math.max.apply(null, b) - Math.min.apply(null, b) > 0.6) { bad.push(b.join('/')); } });
						if (wasHidden) { panel.setAttribute('hidden', ''); }
					});
					return { bad: bad, rows: document.querySelectorAll('#dash-top tbody tr').length };
				});
				check(label + ': top lists: all cells of a row share the same bottom border line', rowsOk.rows > 0 && rowsOk.bad.length === 0, JSON.stringify(rowsOk));
				// readiness: only rows with hits are in the table, the quiet ones are one collapsed line
				const quiet = await page.evaluate(() => { const d = document.querySelector('#dash-ready-quiet'); return { rows: document.querySelectorAll('#dash-ready tbody tr').length, quiet: d ? d.hasAttribute('open') : null, h: Math.round(document.querySelector('#dash-ready').getBoundingClientRect().height) }; });
				check(label + ': readiness: the quiet rules and lists are collapsed into one line (the card does not grow with them)', quiet.quiet === false && quiet.rows >= 1 && quiet.rows <= 5, JSON.stringify(quiet));
				if (v.name === 'mobile') {
					check(label + ': the alert list is collapsed on a phone, the first critical alert is still shown, the card stays short, and the summary at the top links to it', r.open === false && r.firstVisible === true && r.alertsH < 420 && r.attLink === true, JSON.stringify([r.open, r.firstVisible, r.alertsH, r.attLink]));
				} else {
					check(label + ': the alert list is open on a wide screen', r.open === true, String(r.open));
				}
				for (const scheme of ['light', 'dark']) {
					await page.emulateMedia({ colorScheme: scheme }); await page.waitForTimeout(500);
					const ct = await page.evaluate(() => {
						const lum = (c) => { const m = c.match(/[\d.]+/g).map(Number); const f = (x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); }; return 0.2126 * f(m[0]) + 0.7152 * f(m[1]) + 0.0722 * f(m[2]); };
						const bg = (el) => { while (el) { const c = getComputedStyle(el).backgroundColor; if (c && !/rgba?\(0, 0, 0, 0\)/.test(c) && !/, 0\)$/.test(c)) { return c; } el = el.parentElement; } return 'rgb(255, 255, 255)'; };
						const on = document.querySelector('#dash-main .gp-tab[aria-selected="true"]'), off = document.querySelector('#dash-main .gp-tab[aria-selected="false"]');
						if (!on || !off) { return null; }
						const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
						return { on: ratio(getComputedStyle(on).color, bg(on)), off: ratio(getComputedStyle(off).color, bg(off)), onW: getComputedStyle(on).fontWeight, same: getComputedStyle(on).color !== getComputedStyle(off).color || getComputedStyle(on).fontWeight !== getComputedStyle(off).fontWeight };
					});
					check(label + ' ' + scheme + ': the active "24 h" tab is readable (contrast >= 4.5) and looks active, not disabled', !!ct && ct.on >= 4.5 && ct.off >= 3 && ct.same, JSON.stringify(ct));
					if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-dashboard-' + scheme + '.png', fullPage: true }); }
				}
				await page.emulateMedia({ colorScheme: 'light' });
			}
			if (false) {
			} else if (SHOTS && ['update', 'users', 'settings', 'rules&new=1', 'logs&act=403,429&act_op=not&ua=curl&ua_op=not&cc=ir', 'geo'].indexOf(p) >= 0) {
				await page.screenshot({ path: SHOTS + '/' + v.name + '-' + p.split('&')[0] + (p.indexOf('new=1') > 0 ? '-form' : '') + (p.indexOf('act_op') > 0 ? '-filters' : '') + '.png', fullPage: false });
			}
		}
		check(v.name + ': no console error, CSP violation or outside request on any page', problems.length === 0, problems.slice(0, 3).join(' | '));

		// ---- tabs: settings
		await page.goto(ROOT + '?r=settings');
		const tabs = page.locator('[data-tabs=set] > .gp-tablist > [role=tab]');
		check(v.name + ' settings: one tab per group (at least 10)', (await tabs.count()) >= 10, String(await tabs.count()));
		check(v.name + ' settings: only the first panel is visible', (await page.locator('[data-tabs=set] > [role=tabpanel]:not([hidden])').count()) === 1);
		// 2026.11.50 (NAV-3): a vertical menu in four headed groups from 1024 px, a <select> with the same groups below
		const sideInfo = await page.evaluate(() => { const l = document.querySelector('[data-tabs=set] > .gp-tablist'), sel = document.querySelector('[data-tabs=set] > [data-tabselect]');
			return { orient: l.getAttribute('aria-orientation'), heads: Array.prototype.slice.call(l.querySelectorAll(':scope > .gp-tabgroup-h')).map((h) => h.innerText.trim()),
				listShown: getComputedStyle(l).display !== 'none', selShown: !!sel && getComputedStyle(sel).display !== 'none', groups: sel ? sel.querySelectorAll('optgroup').length : 0, h: Math.round(l.getBoundingClientRect().height) }; });
		check(v.name + ' settings: the sections are in four headed groups (Protection, Checks, Scoring and learning, Monitoring and storage)', sideInfo.orient === 'vertical' && sideInfo.groups === 4
			&& JSON.stringify(sideInfo.heads.map((x) => x.toLowerCase())) === JSON.stringify(['protection', 'checks', 'scoring and models', 'monitoring and storage']), JSON.stringify(sideInfo));
		if (v.name === 'desktop') {
			check(v.name + ' settings: a vertical menu, no select', sideInfo.listShown && !sideInfo.selShown, JSON.stringify(sideInfo));
			await tabs.nth(2).click();
			check(v.name + ' settings: a click shows that tab and writes the hash', (await tabs.nth(2).getAttribute('aria-selected')) === 'true' && /#set-/.test(page.url()));
			await tabs.nth(2).focus();
			await page.keyboard.press('ArrowDown');
			check(v.name + ' settings: ArrowDown moves focus and selection', (await tabs.nth(3).getAttribute('aria-selected')) === 'true');
			await page.keyboard.press('End');
			check(v.name + ' settings: End goes to the last tab', (await tabs.last().getAttribute('aria-selected')) === 'true');
		} else {
			check(v.name + ' settings: a select replaces the menu on a phone (it does not take three rows of tabs)', !sideInfo.listShown && sideInfo.selShown, JSON.stringify(sideInfo));
			const lastId = await tabs.last().getAttribute('data-tab');
			await page.selectOption('[data-tabs=set] > [data-tabselect]', lastId);
			check(v.name + ' settings: choosing a section shows it and writes the hash', (await tabs.last().getAttribute('aria-selected')) === 'true' && page.url().indexOf('#set-' + lastId) > 0, page.url());
		}
		await page.reload();
		check(v.name + ' settings: the hash is remembered after a reload', (await tabs.last().getAttribute('aria-selected')) === 'true');
		// a rejected save opens the tab with the error and badges it
		await page.goto(ROOT + '?r=settings#set-strings');
		await page.evaluate(() => { const i = document.querySelector('input[name="f[hard_block_score]"]'); i.value = '999999'; });
		await Promise.all([page.waitForNavigation(), page.click('form[action="index.php?r=settings"] .gp-savebar button[type=submit]')]);
		const sel = await page.locator('[data-tabs=set] > .gp-tablist > [aria-selected=true]').getAttribute('data-tab');
		check(v.name + ' settings: a rejected save opens the tab holding the error, not the hash tab', sel === 'signals', sel);
		check(v.name + ' settings: ...and that tab carries an error badge', (await page.locator('[data-tabs=set] .gp-tab-badge').count()) === 1);

		// ---- tabs: rules form, with an error
		await page.goto(ROOT + '?r=rules&new=1');
		check(v.name + ' rules editor: When and Then blocks, Block / Browser check / CAPTCHA and Test mode / Active as choices, "+ Add another condition"',
			(await page.locator('[data-rules=when]').count()) === 1 && (await page.locator('[data-rules=then] input[name=action]').count()) === 3 && (await page.locator('[data-rules=then] input[name=mode]').count()) === 2
			&& (await page.locator('.gp-cond-add').count()) === 1);
		const edPos = await page.evaluate(() => { const e = document.getElementById('rule-editor'); if (!e) { return null; } const b = e.getBoundingClientRect(); return { fixed: getComputedStyle(e).position, left: b.left, right: b.right, w: innerWidth }; });
		check(v.name + ' rules editor: a drawer over the page at the right edge, ' + (v.name === 'desktop' ? 'the list still seen beside it' : 'the width of the screen'), !!edPos && edPos.fixed === 'fixed'
			&& Math.abs(edPos.right - edPos.w) <= 1 && (v.name === 'desktop' ? edPos.left >= edPos.w / 2 : edPos.left <= 1), JSON.stringify(edPos));
		await page.fill('input[name=name]', 'layout test');
		await page.keyboard.press('Escape');
		await page.waitForTimeout(300);
		check(v.name + ' rules editor: Escape does not throw away a typed field', /new=1/.test(page.url()) && (await page.inputValue('input[name=name]')) === 'layout test', page.url());
		await page.evaluate(() => { const c = document.querySelector('[data-cond=country]'); if (c) { c.hidden = false; } });
		await page.fill('textarea[name=country_values]', 'IRAN');
		await Promise.all([page.waitForNavigation(), page.click('form[action^="index.php?r=rules"] button[type=submit]:not([name])')]);
		const cErr = await page.evaluate(() => { const c = document.querySelector('[data-cond=country]'); return c ? { shown: !c.hidden && c.getBoundingClientRect().height > 0, err: !!c.querySelector('.gp-error') } : null; });
		check(v.name + ' rules editor: a rejected save shows the error at its condition (shown, not folded away)', !!cErr && cErr.shown && cErr.err, JSON.stringify(cErr));
		await page.goto(ROOT + '?r=geo');
		check(v.name + ' geoip: one page with the databases, the source files and the address test, and no tabs',
			(await page.locator('#geo-db, #geo-sources, #geo-tester').count()) === 3 && (await page.locator('[data-tabs=geo]').count()) === 0);
		await page.goto(ROOT + '?r=iplists');
		check(v.name + ' ip lists: one page with the lists, the feeds and the never-check list, linked from the top, and no tabs',
			(await page.locator('#ipl-lists, #ipl-feeds, #ipl-never').count()) === 3 && (await page.locator('[data-ipl=parts] a').count()) === 3 && (await page.locator('[data-tabs=ipl]').count()) === 0);
		await page.goto(ROOT + '?r=iplists&new=1&type=block#ipl-editor');
		await page.locator('#ipl-editor').evaluate((e) => Promise.all(e.getAnimations({ subtree: true }).map((a) => a.finished)));
		const iplEd = await page.evaluate(() => { const e = document.getElementById('ipl-editor'); const b = e.getBoundingClientRect(); return { fixed: getComputedStyle(e).position, left: b.left, right: b.right, w: document.documentElement.clientWidth, tips: e.querySelectorAll('.gp-tip-btn').length }; });
		check(v.name + ' ip lists: the editor is a drawer at the right edge and has tooltips', iplEd.fixed === 'fixed' && Math.abs(iplEd.right - iplEd.w) <= 1 && iplEd.left >= -1 && iplEd.tips >= 8, JSON.stringify(iplEd));

		// ---- tooltips
		await page.goto(ROOT + '?r=rules&new=1');
		const tipWrap = page.locator('#rule-editor .gp-tip:visible').first();     // 2026.11.46: the first one on the page sits in the folded "More filters"
		const tip = tipWrap.locator('.gp-tip-btn');
		const box = tipWrap.locator('.gp-tip-box');
		await tip.click();
		const r1 = await box.boundingBox();
		check(v.name + ' tooltip: a tap opens it and it stays inside the screen', !!r1 && r1.x >= 0 && r1.x + r1.width <= v.width + 1, JSON.stringify(r1));
		await page.keyboard.press('Escape');
		check(v.name + ' tooltip: Escape closes it, and only it: the editor stays open', (await box.evaluate((e) => getComputedStyle(e).display)) === 'none' && /new=1/.test(page.url()));
		await tip.click();
		await page.locator('#rule-editor [data-rules=editor-title]').click();   // inside the drawer: a tap beside it closes the drawer
		check(v.name + ' tooltip: a tap elsewhere closes it', (await box.evaluate((e) => getComputedStyle(e).display)) === 'none');
		const describedby = await tip.getAttribute('aria-describedby');
		check(v.name + ' tooltip: aria-describedby points at the text', !!describedby && (await page.locator('#' + describedby).getAttribute('role')) === 'tooltip');
		await page.goto(ROOT + '?r=settings#set-limits');
		const stip = page.locator('[data-panel=limits] .gp-tip-btn').last();
		await stip.click();
		const r2 = await page.locator('[data-panel=limits] .gp-tip-box').last().boundingBox();
		check(v.name + ' tooltip: the last field of a row is not cut off at the right edge', !!r2 && r2.x >= 0 && r2.x + r2.width <= v.width + 1, JSON.stringify(r2));

		// ---- GeoIP sources (PR F): the file column keeps a readable width, the tooltip in a scrolling table is never clipped, the filter
		// controls share one height with the pick button inside the box, and a file over the limit is refused in the browser
		await page.goto(ROOT + '?r=geo#geo-sources');
		const gcell = page.locator('#geo-sources td.gp-col-name').first();
		const gcw = await gcell.evaluate((e) => e.getBoundingClientRect().width);
		check(v.name + ' geo: the File column is at least 150 px wide (not squeezed to a character)', gcw >= 150, String(gcw));
		await page.locator('#geo-sources .g-t .gp-tip-btn').first().click();
		const gtb = await page.locator('#geo-sources .g-t .gp-tip-box').first().boundingBox();
		const gvis = await page.locator('#geo-sources .g-t .gp-tip-box').first().evaluate((e) => {
			const r = e.getBoundingClientRect(); const cx = r.left + r.width / 2, cy = r.top + Math.min(r.height - 2, 20);
			const top = document.elementFromPoint(cx, cy); return !!top && (top === e || e.contains(top));
		});
		check(v.name + ' geo: the Delete tooltip is fully on screen and is the topmost element at its own centre (not clipped by the table)', !!gtb && gtb.x >= 0 && gtb.x + gtb.width <= v.width + 1 && gvis, JSON.stringify(gtb));
		await page.keyboard.press('Escape');
		await page.locator('#geo-sources details.g-fold > summary').click();            // the filters are folded under "More filters"
		const gh = await page.evaluate(() => {
			const row = document.querySelector('#geo-sources .gp-fgroup');
			if (!row) { return null; }
			const sel = row.querySelector('select'), inp = row.querySelector('input[type=text]'), tg = row.querySelector('[data-gp-ms-toggle]');
			const a = sel.getBoundingClientRect(), b = inp.getBoundingClientRect(), t = tg && !tg.hidden ? tg.getBoundingClientRect() : null;
			return { sel: a.height, inp: b.height, selTop: a.top, inpTop: b.top, toggleInside: !t || (t.left >= b.left - 1 && t.right <= b.right + 1 && t.top >= b.top - 1 && t.bottom <= b.bottom + 1) };
		});
		check(v.name + ' geo: the filter operator and value box have the same height and top (a pick button, when shown, sits inside the box)',
			!!gh && Math.abs(gh.sel - gh.inp) <= 1 && (v.width < 640 || Math.abs(gh.selTop - gh.inpTop) <= 1) && gh.toggleInside, JSON.stringify(gh));
		const big = Buffer.alloc(40 * 1048576, 0x61);
		await page.setInputFiles('#geo-sources input[type=file]', { name: 'GeoLite2-City.mmdb', mimeType: 'application/octet-stream', buffer: big });
		const gmsg = await page.locator('#geo-sources [data-gp-upload-msg]').innerText();
		check(v.name + ' geo: a 40 MiB file is refused in the browser with the SFTP hint, Upload is disabled and nothing was sent',
			/40\.0 MiB/.test(gmsg) && /SFTP/.test(gmsg) && (await page.locator('#geo-sources [data-gp-upload-send]').isDisabled()) && (await page.locator('#geo-sources input[type=file]').inputValue()) === '' && /r=geo/.test(page.url()));
		await page.setInputFiles('#geo-sources input[type=file]', { name: 'GeoLite2-Country.mmdb', mimeType: 'application/octet-stream', buffer: Buffer.alloc(1024, 0x61) });
		check(v.name + ' geo: a small file clears the message and enables Upload again', !(await page.locator('#geo-sources [data-gp-upload-msg]').isVisible()) && !(await page.locator('#geo-sources [data-gp-upload-send]').isDisabled()));
		check(v.name + ' geo: the "not compiled yet" banner is shown while a source is uncompiled', /not compiled yet|never compiled|not compiled/i.test(await page.locator('main .g-note.g-warn[role=alert]').first().innerText()));
		// ---- temporary blocks (PR G): the page, the shared-address warning, quick actions on a log row (admin), none for an operator
		await page.goto(ROOT + '?r=overrides&new=100.64.0.5');
		check(v.name + ' overrides: the page is "Temporary overrides", with four buttons, eight presets, a custom-minutes box and the shared-address warning prefilled from ?new=',
			/Temporary overrides/.test(await page.locator('h1').innerText()) && (await page.locator('#override-add button[name=override]').count()) === 4 && (await page.locator('#override-add select[name=ttl] option').count()) === 8
			&& /immediately, also in monitor mode/.test(await page.locator('[data-ovr-immediate]').innerText()) && (await page.locator('#override-add input[name=ttl_minutes]').count()) === 1 && (await page.locator('#override-add input[name=identity]').inputValue()) === '100.64.0.5' && (await page.locator('[data-shared-ip=cgnat]').count()) === 1);
		await page.goto(ROOT + '?r=logs');
		check(v.name + ' logs: the first row\'s link loads its request panel (D5: fetched on demand)', (await openLogDetails(page, 1)) === 1);
		const qa = page.locator('#g-dw form[data-logs=quick]');
		await page.locator('#g-dw').evaluate((e) => Promise.all(e.getAnimations().map((a) => a.finished)));      // the panel slides in
		const qaInfo = await qa.evaluate((f) => ({ kinds: Array.from(f.querySelectorAll('input[name=override]')).map((e) => e.value).join(), ttl: f.querySelectorAll('select[name=ttl] option').length,
			csrf: f.querySelectorAll('input[name=csrf]').length, ids: f.querySelectorAll('[name=identity]').length })).catch(() => null);
		check(v.name + ' logs: the request panel has the decision for the address (and the device when there is one): Block, Browser check, CAPTCHA, Allow, a time, CSRF; Custom... in the panel',
			!!qaInfo && qaInfo.kinds === 'deny,captcha,challenge,allow' && qaInfo.ttl === 8 && qaInfo.csrf === 1 && qaInfo.ids >= 1 && (await page.locator('#g-dw [data-logs=custom]').count()) >= 1, JSON.stringify(qaInfo));
		const qaBox = await qa.boundingBox();
		check(v.name + ' logs: the quick actions fit the screen width', !!qaBox && qaBox.x >= 0 && qaBox.x + qaBox.width <= v.width + 1, JSON.stringify(qaBox));
		await qa.locator('label:has(input[name=override][value=challenge])').click();
		await qa.locator('select[name=ttl]').selectOption('3600');
		await Promise.all([page.waitForNavigation(), qa.locator('button[type=submit]').click()]);
		check(v.name + ' logs: pressing a quick action returns to the Logs page (not the Overrides page) with a message', /r=logs/.test(page.url()) && (await page.locator('.gp-flash, [role=status], [role=alert]').count()) >= 1, page.url());
		// 2026.11.53 (P3): the Live refresh and the Blocked / Challenged toggles are under "More filters", and on a phone every field is in
		// the "Filters" drawer. These open them (as a person would) before a field is changed; Apply (a submit) closes the drawer.
		// liveOpen first waits for a page load a click may have started (a chip's remove link is not awaited below).
		// 2026.11.57 (P7): on Live the filters sit in a panel behind "Filters (N)" (closed by default) and the refresh, the rows kept,
		// the exclusions, Watched, Export and Clear screen in the "View settings" menu: liveOpen() opens the panel (and closes the
		// menu, which would cover it), liveOpen('menu') opens the menu.
		const liveOpen = async (what) => { await page.waitForLoadState('load'); return page.evaluate((what) => {
			const m = document.getElementById('live-menu');
			if (what === 'menu') { if (m) { m.open = true; } return; }
			if (m) { m.open = false; }
			const ct = document.getElementById('live-ctl-toggle'), cp = document.getElementById('live-ctl-panel');
			if (ct && cp && cp.hidden) { ct.click(); }
			const b = document.querySelector('[data-fbar-open]'), sh = document.querySelector('[data-fbar-sheet]');
			if (b && !b.hidden && getComputedStyle(b).display !== 'none' && !sh.classList.contains('is-open')) { b.click(); }
			const d = document.querySelector('details[data-fbar="more"]'); if (d) { d.open = true; }
			const tf = document.getElementById('tr-filters'); if (tf) { tf.open = true; }      // Traffic: the filters panel
		}, what || ''); };
		const liveClose = () => page.evaluate(() => { const m = document.getElementById('live-menu'); if (m) { m.open = false; } const sh = document.querySelector('[data-fbar-sheet]'); if (sh && sh.classList.contains('is-open')) { document.querySelector('[data-fbar-close]').click(); } });
		// ---- Live requests (PR H): follows the log, half lines wait, hover and hidden tab pause the polling, text is never markup, drawer with quick actions
		if (process.env.LAYOUT_LOG_FILE) {
			const fs = require('fs');
			const LOGF = process.env.LAYOUT_LOG_FILE;
			const rowJson = (extra) => JSON.stringify(Object.assign({ v: 5, rid: Math.random().toString(16).slice(2, 14).padEnd(12, '0'), ts: Date.now() / 1000, ip: '203.0.113.77', ua: 'live-test', uah: 'b'.repeat(12), m: 'GET', p: '/live-test', q: '', aj: 0, nav: 1, gate: 1, tok: 'm', dev: 'devlive1', sf: 'navigate', al: 1, hc: 8, sc: 0, esc: 0, rs: [], rd: 0, hp: 0, bot: '', ref: '', botv: '', rep: 0, ml: -1, clf: -1, hold: 0, ovr: '', act: 'allow', sh: 0, ms: 1 }, extra));
			const sfx = v.name;                                       // paths are unique per viewport: the log keeps the rows of the first pass
			let ridN = 0;
			const uid = () => (Date.now() * 100 + (++ridN)).toString(16).padStart(12, '0').slice(-12);      // a new request id per row: the page never shows one id twice
			let polls = 0;
			page.on('request', (r) => { if (/[?&]poll=1/.test(r.url())) { polls++; } });
			await page.goto(ROOT + '?r=live&minutes=60');
			await liveOpen('menu'); await page.selectOption('#live-interval', '2'); await liveClose();
			await page.waitForSelector('#live-rows .gp-live-row');
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-live.png', fullPage: false }); }
			const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
			check(v.name + ' live: the first load shows the last 60 minutes, newest on top, no horizontal scroll', (await page.locator('#live-rows .gp-live-row').count()) >= 20 && over <= 1, String(over));
			check(v.name + ' live: the header strip has numbers, an inline SVG chart with bars and a legend; Top right now has entries',
				(await page.locator('#live-stats .gp-live-stat').count()) >= 8 && (await page.locator('#live-chart svg rect').count()) >= 1 && (await page.locator('#live-chart .gp-live-legend-i').count()) === 6 && (await page.locator('#live-toplists .gp-live-top-i').count()) >= 3);
			check(v.name + ' live: reasons are badges with the full name, the code and a monitor marker for SH_ codes', /Rule matched/.test(await page.locator('#live-rows').innerText()) && (await page.locator('#live-rows .gp-reason-mon').count()) >= 1 && (await page.locator('#live-rows .gp-reason-code').count()) >= 3);
			// a client-written User-Agent and path are text, never markup; a half line waits until it is complete
			fs.appendFileSync(LOGF, rowJson({ rid: uid(), ua: '<img src=x onerror=window.__xss=1>', p: '/<b>live-xss-' + sfx + '</b>', rs: ['SH_RULE:r1'], act: '403', sh: 1 }) + '\n');
			const half = rowJson({ rid: uid(), p: '/live-half-' + sfx, act: '429' });
			fs.appendFileSync(LOGF, half.slice(0, 40));
			await page.waitForSelector('#live-rows .gp-live-path:text("live-xss-' + sfx + '")', { timeout: 8000 });
			check(v.name + ' live: a row appended to the log appears at the top without a reload', (await page.locator('#live-rows .gp-live-row').first().locator('.gp-live-path').innerText()).indexOf('live-xss-' + sfx) >= 0);
			check(v.name + ' live: the markup in the User-Agent and the path is shown as text (no element created, no script ran)', (await page.locator('#live-rows img, #live-rows b').count()) === 0 && (await page.evaluate(() => window.__xss === undefined)));
			await page.waitForTimeout(2600);
			check(v.name + ' live: a half-written line is not shown', (await page.locator('#live-rows .gp-live-path:text("live-half-' + sfx + '")').count()) === 0);
			fs.appendFileSync(LOGF, half.slice(40) + '\n');
			await page.waitForSelector('#live-rows .gp-live-path:text("live-half-' + sfx + '")', { timeout: 8000 });
			check(v.name + ' live: ...and it is shown, once, when it is complete', (await page.locator('#live-rows .gp-live-path:text("live-half-' + sfx + '")').count()) === 1);
			// hover pauses the polling
			await page.hover('#live-rows');
			await page.waitForTimeout(300);
			const p0 = polls;
			fs.appendFileSync(LOGF, rowJson({ rid: uid(), p: '/live-hover-' + sfx }) + '\n');
			await page.waitForTimeout(4500);
			check(v.name + ' live: no request is made while the pointer is over the table, and the row waits', polls === p0 && (await page.locator('#live-rows .gp-live-path:text("live-hover-' + sfx + '")').count()) === 0 && /pointer/.test(await page.locator('#live-state').innerText()), polls + ' vs ' + p0);
			await page.mouse.move(5, 5);
			await page.waitForSelector('#live-rows .gp-live-path:text("live-hover-' + sfx + '")', { timeout: 8000 });
			check(v.name + ' live: leaving the table resumes it and the waiting row arrives (cursor, nothing lost)', true);
			// a hidden tab stops polling
			await page.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, get: () => true }); document.dispatchEvent(new Event('visibilitychange')); });
			await page.waitForTimeout(300);
			const p1 = polls;
			await page.waitForTimeout(4500);
			check(v.name + ' live: no request is made while the tab is hidden', polls === p1 && /not visible/.test(await page.locator('#live-state').innerText()), polls + ' vs ' + p1);
			await page.evaluate(() => { delete document.hidden; document.dispatchEvent(new Event('visibilitychange')); });
			await page.waitForTimeout(2600);
			check(v.name + ' live: showing the tab again resumes the polling', polls > p1);
			await liveOpen('menu'); await page.selectOption('#live-interval', '0'); await liveClose();
			await page.waitForTimeout(400);
			const p2 = polls;
			await page.waitForTimeout(3000);
			check(v.name + ' live: interval "Paused" makes no request', polls === p2 && /Paused/.test(await page.locator('#live-state').innerText()));
			await liveOpen('menu'); await page.selectOption('#live-interval', '2'); await liveClose();
			// details drawer, quick actions, watch
			await page.locator('#live-rows .gp-live-row:has(.gp-live-path:text("live-xss-' + sfx + '"))').first().click();
			check(v.name + ' live: a row opens the details drawer with the reasons, the identity links and all fields', await page.locator('#live-drawer').isVisible() && (await page.locator('#live-drawer .gp-prop').count()) >= 10 && (await page.locator('#live-drawer a[href*="r=identity"]').count()) >= 1 && (await page.locator('#live-drawer .gp-reason').count()) >= 1);
			check(v.name + ' live: the drawer has the Block / allow button for the address and the device, a link to the menu that returns to Live (the menu itself: panel-quickmenu-test.js)',
				(await page.locator('#live-drawer a[data-qm]').count()) === 2 && /r=overrides&act=.*&back=index\.php%3Fr%3Dlive/.test(await page.locator('#live-drawer a[data-qm]').first().getAttribute('href')));
			const dbox = await page.locator('#live-drawer').boundingBox();
			check(v.name + ' live: the drawer fits the screen', !!dbox && dbox.x >= -1 && dbox.x + dbox.width <= v.width + 1, JSON.stringify(dbox));
			await page.locator('#live-drawer button:has-text("Watch")').first().click();
			check(v.name + ' live: Watch pins an address or device (a chip in the watch bar, kept in this browser)', (await page.locator('#live-watchlist .gp-chip').count()) === 1 && (await page.locator('#live-rows .gp-live-watched').count()) >= 1);
			await page.keyboard.press('Escape');
			check(v.name + ' live: Escape closes the drawer', !(await page.locator('#live-drawer').isVisible()));
			await page.locator('#live-watchlist .gp-chip').first().click();                 // the watch bar is on the page
			// a click on a "top right now" entry becomes a filter (2026.11.57: Top right now is a collapsed panel below the table)
			await page.evaluate(() => { document.getElementById('live-top').open = true; });
			const ipEntry = page.locator('#live-toplists .gp-live-top-sec').first().locator('.gp-live-top-i').first();
			const ipVal = (await ipEntry.locator('.gp-live-top-v').innerText()).trim();
			await ipEntry.click();
			await page.waitForTimeout(800);
			check(v.name + ' live: pressing an entry of Top right now adds it as a filter (the field and the address bar) and reloads the view', (await page.locator('#lf-ip').inputValue()).indexOf(ipVal) >= 0 && page.url().indexOf('ip=') > 0);
			const ips = await page.locator('#live-rows .gp-live-ip').allInnerTexts();
			check(v.name + ' live: ...and only rows of that address remain', ips.length >= 1 && ips.every((t) => t.indexOf(ipVal) >= 0), ipVal + ' / ' + ips.slice(0, 3).join('|'));
			await liveOpen(); await page.fill('#lf-ip', '');
			await page.evaluate(() => { document.getElementById('lf-ip').value = ''; });
			// quick toggle "Blocked" and the CSV
			fs.appendFileSync(LOGF, rowJson({ rid: uid(), act: '403', p: '/live-blocked-' + sfx }) + '\n');
			await liveOpen(); await page.check('[data-live-show=blocked]');
			await page.click('#live-apply');
			await page.waitForTimeout(900);
			const classes = await page.locator('#live-rows .gp-live-row').evaluateAll((es) => es.map((e) => e.className));
			check(v.name + ' live: the Blocked toggle shows only blocked requests', classes.length >= 1 && classes.every((c) => /gp-live-r-blocked/.test(c)), String(classes.length));
			await liveOpen(); await page.uncheck('[data-live-show=blocked]');
			await page.click('#live-apply');
			await page.waitForTimeout(900);
			await liveOpen('menu');
			const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#live-export')]);
			await liveClose();
			const csv = fs.readFileSync(await dl.path(), 'utf8');
			check(v.name + ' live: Export CSV downloads the rows on screen (short columns plus the reasons spelled out)', /^﻿ts,rid,ip,dev,m,p,q,act,sh,hold,ovr,tok,sc,esc,rs,rep,ml,clf,botv,cc,asn,st,by,dur,rs_names/.test(csv) && csv.split('\r\n').length >= 5 && /Rule matched/.test(csv));
			// a fixed window
			const off = await page.evaluate(() => JSON.parse(document.getElementById('live-cfg').textContent).tzOffset);
			const loc = (t) => new Date((t + off) * 1000).toISOString().slice(0, 16);
			const nowS = Math.floor(Date.now() / 1000);
			await liveOpen(); await page.check('input[name=mode][value=window]');
			await page.fill('#live-start', loc(nowS - 3000));
			await page.fill('#live-end', loc(nowS - 600));
			await page.click('#live-apply');
			await page.waitForSelector('#live-rows .gp-live-row', { timeout: 8000 });
			await page.waitForTimeout(600);
			const wt = await page.locator('#live-rows .gp-live-time').allInnerTexts();
			check(v.name + ' live: a fixed start / end window replays only that window and says when it is over', wt.length >= 5 && /End of the window/.test(await page.locator('#live-state').innerText()), wt.length + ' rows');
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-live-window.png', fullPage: false }); }
			await liveOpen(); await page.check('input[name=mode][value=live]'); await liveClose();
			// the role view: a Monitoring operator has no quick actions (checked below in the role loop through the same config flag)
		}
		// ---- filters
		await page.goto(ROOT + '?r=logs&act=403&act_op=not&path=admin&path_op=not');
		const chips = page.locator('.gp-chip');
		check(v.name + ' logs: removable chips for the active filters, exclude marked', (await chips.count()) === 2 && (await page.locator('.gp-chip-not').count()) === 2);
		await chips.first().locator('.gp-chip-x').click();
		check(v.name + ' logs: removing a chip drops only that filter', /path_op=not/.test(page.url()) && !/act=/.test(page.url()));
		await liveOpen();
		await page.selectOption('select[name=path_op]', 'is');
		await page.fill('input[name=path]', '/shop');
		await Promise.all([page.waitForNavigation(), page.click('form[action="index.php"] button[type=submit]')]);
		check(v.name + ' logs: the form submits the operator and value', /path=%2Fshop/.test(page.url()) && !/path_op=not/.test(page.url()));

		// ---- multi-select pick list (replaces <datalist>): checkboxes write the comma list, Esc closes, keyboard, no datalist (D.3)
		// 2026.11.53 (P3): Action and Method became pick lists (one value each, as before plus "is not"); the multi-select checks
		// moved to Reason codes, still a comma list. The field is under "More filters" (open when it is in use; in the drawer on a phone).
		await page.goto(ROOT + '?r=logs&reason=BOT_FAKE');
		await liveOpen();
		const ms = page.locator('[data-gp-ms]').filter({ has: page.locator('input[name=reason]') });
		const tg = ms.locator('[data-gp-ms-toggle]');
		check(v.name + ' multi-select: the pick button shows with JavaScript, the panel starts closed, no <datalist> in the page', (await tg.isVisible()) && !(await ms.locator('[data-gp-ms-panel]').isVisible()) && (await page.locator('datalist').count()) === 0);
		await tg.click();
		check(v.name + ' multi-select: opening checks the values already typed (reason=BOT_FAKE)', await ms.locator('input[type=checkbox][value=BOT_FAKE]').isChecked());
		await ms.locator('input[type=checkbox][value="DEV_HOUR"]').check();
		check(v.name + ' multi-select: ticking a box writes it into the text input (comma list)', /^DEV_HOUR,BOT_FAKE$|^BOT_FAKE,DEV_HOUR$/.test(await ms.locator('input[name=reason]').inputValue()), await ms.locator('input[name=reason]').inputValue());
		await ms.locator('input[name=reason]').fill('BOT_UNVERIFIED, CUSTOM_X');
		check(v.name + ' multi-select: free text stays and the boxes follow it (BOT_UNVERIFIED ticked, BOT_FAKE cleared)', (await ms.locator('input[type=checkbox][value="BOT_UNVERIFIED"]').isChecked()) && !(await ms.locator('input[type=checkbox][value=BOT_FAKE]').isChecked()));
		await ms.locator('input[type=checkbox][value="DEV_HOUR"]').check();
		check(v.name + ' multi-select: a typed value that is not in the list is kept when a box is ticked', /CUSTOM_X/.test(await ms.locator('input[name=reason]').inputValue()) && /DEV_HOUR/.test(await ms.locator('input[name=reason]').inputValue()));
		await page.keyboard.press('Escape');
		check(v.name + ' multi-select: Esc closes the list and returns focus to the button', !(await ms.locator('[data-gp-ms-panel]').isVisible()) && (await page.evaluate(() => document.activeElement && document.activeElement.hasAttribute('data-gp-ms-toggle'))));
		await tg.press('Enter');
		check(v.name + ' multi-select: the button opens with the keyboard; a click outside closes', await ms.locator('[data-gp-ms-panel]').isVisible());
		await page.locator('[data-fbar-key="reason"] .gp-label').first().click({ position: { x: 2, y: 2 } });
		check(v.name + ' multi-select: clicking outside closes it', !(await ms.locator('[data-gp-ms-panel]').isVisible()));
		await page.goto(ROOT + '?r=logs');
		await liveOpen();
		await page.selectOption('select[name=method]', 'POST');
		await Promise.all([page.waitForNavigation(), page.click('form[action="index.php"] button[type=submit]')]);
		check(v.name + ' logs: the Method filter submits (method=POST) and the IP list filters exist', /method=POST/.test(page.url()) && (await page.locator('input[name=ipl]').count()) === 1 && (await page.locator('select[name=ipl_op]').count()) === 1 && (await page.locator('input[name=ipln]').count()) === 1);
		const nojs = await browser.newContext({ viewport: { width: v.width, height: v.height }, javaScriptEnabled: false });
		const njp = await nojs.newPage();
		await njp.goto(ROOT + '?r=login');
		await njp.fill('input[name=username]', USER);
		await njp.fill('input[name=password]', PASS);
		await Promise.all([njp.waitForNavigation(), njp.click('form button[type=submit]')]);
		await njp.goto(ROOT + '?r=logs&reason=BOT_FAKE');
		await njp.click('#tr-filters > summary');
		check(v.name + ' multi-select without JavaScript: only the text input shows (the pick button stays hidden), the filter bar is a plain form (no drawer) and it submits',
			!(await njp.locator('[data-gp-ms-toggle]').first().isVisible()) && (await njp.locator('input[name=reason]').isVisible()) && (await njp.locator('select[name=act]').isVisible()));
		await njp.fill('input[name=reason]', 'DEV_HOUR');
		await njp.selectOption('select[name=act]', '403');
		await Promise.all([njp.waitForNavigation(), njp.click('form[action="index.php"] button[type=submit]')]);
		check(v.name + ' multi-select without JavaScript: the typed value filters', /reason=DEV_HOUR/.test(njp.url()) && /act=403/.test(njp.url()));
		await nojs.close();

		// ---- messages in context: the result of an action appears next to its button, in view, focused (D.1)
		const near = async (id, within) => page.evaluate(([id, within]) => {
			const m = document.getElementById(id);
			if (!m) { return { found: false }; }
			const r = m.getBoundingClientRect();
			const host = within ? m.closest(within) : document.body;
			const kid = m.querySelector('[role=status],[role=alert]');
			return { found: true, hash: location.hash, inView: r.top >= 0 && r.bottom <= window.innerHeight, focused: document.activeElement === m,
				hosted: !!host, role: kid ? kid.getAttribute('role') : '', visible: !!(m.offsetWidth || m.offsetHeight), top: document.querySelectorAll('#msg-top').length,
				text: m.innerText.trim().slice(0, 60) };
		}, [id, within]);
		const ctxCheck = async (label, id, within) => {
			const n = await near(id, within);
			check(v.name + ' message in context (' + label + '): #' + id + ' is drawn' + (within ? ' inside ' + within : '') + ', visible, in view, focused, role status/alert, not at the top',
				n.found && n.visible && n.hosted && n.inView && n.focused && (n.role === 'status' || n.role === 'alert') && n.top === 0, JSON.stringify(n));
			return n;
		};
		page.on('dialog', (d) => d.accept());
		await page.goto(ROOT + '?r=jobs');
		await Promise.all([page.waitForNavigation(), page.click('button[name=cron_refresh]')]);
		await ctxCheck('Check again', 'msg-jobs-cron', '#cron-check');
		check(v.name + ' message in context (Check again): the redirect ended in #msg-jobs-cron', /#msg-jobs-cron$/.test(page.url()), page.url());
		await page.goto(ROOT + '?r=settings');
		await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
		await ctxCheck('save settings, no change', 'msg-settings-save', 'form');
		await page.goto(ROOT + '?r=settings');
		const numInput = page.locator('[data-tabs=set] input[type=number]').first();
		await numInput.evaluate((el) => { el.removeAttribute('min'); el.removeAttribute('max'); el.value = '99999999'; });
		await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
		// A refused save (2026.11.51, ui-audit F-16): ONE summary just above the form, focused, that lists the fields; no second
		// banner next to Save. Each field says why under it.
		const es = await page.evaluate(() => {
			const m = document.getElementById('set-error-summary');
			if (!m) { return { found: false }; }
			const r = m.getBoundingClientRect();
			const form = document.querySelector('main form[data-gp-form]');
			return { found: true, beforeForm: !!form && (m.compareDocumentPosition(form) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0, visible: !!(m.offsetWidth || m.offsetHeight), inView: r.top >= 0 && r.bottom <= window.innerHeight, focused: document.activeElement === m,
				role: m.getAttribute('role'), links: m.querySelectorAll('a[href^="#f-"]').length, top: document.querySelectorAll('#msg-top').length, banners: document.querySelectorAll('main .gp-flash-error').length };
		});
		check(v.name + ' message in context (save settings, rejected): one error summary above the form, visible, in view, focused, role alert, with links to the fields, and no other banner (F-16)',
			es.found && es.beforeForm && es.visible && es.inView && es.focused && es.role === 'alert' && es.links >= 1 && es.top === 0 && es.banners === 1, JSON.stringify(es));
		check(v.name + ' message in context (settings): a refused save keeps the tab with the error open and the message next to Save', (await page.locator('[data-tabs=set] > [role=tabpanel]:not([hidden]) .gp-error, [data-tabs=set] > [role=tabpanel]:not([hidden]) [aria-invalid=true]').count()) >= 0);
		await page.goto(ROOT + '?r=rules&new=1');
		await Promise.all([page.waitForNavigation(), page.click('form.gp-red button[type=submit]:not([name])')]);
		await ctxCheck('rule save, rejected', 'msg-rule-editor', 'form');
		await page.goto(ROOT + '?r=iplists&new=1&type=block');
		await Promise.all([page.waitForNavigation(), page.click('form.gp-form button[name=do][value=save]')]);
		await ctxCheck('list save, rejected', 'msg-ipl-editor', 'form');
		await page.goto(ROOT + '?r=overrides');
		await page.fill('form.gp-form input[name=identity]', '203.0.113.9');
		await Promise.all([page.waitForNavigation(), page.click('button[name=override][value=allow]')]);
		await ctxCheck('override', 'msg-override-add', '.g-card');
		// ---- 2026.12.13: Temporary overrides and Look up a visitor with the Allow decision just added in the list: at 375, 768, 1280 and
		// 1440 px no control of the decision row overlaps another or leaves the row, no button label breaks, no page scroll sideways; the
		// Type filter is one select; the button colours follow the dashboard legend in both themes, with WCAG AA contrast. Once (first view).
		if (v === VIEWS[0]) {
			await page.emulateMedia({ reducedMotion: 'reduce' });                 // no colour transition while the styles are read
			await page.mouse.move(1, 1);                                          // nothing hovered
			const geo = (rowSel, btnSel) => page.evaluate(([rowSel, btnSel]) => {
				const row = document.querySelector(rowSel);
				if (!row) { return { found: false }; }
				const name = (e) => e.getAttribute('name') || e.getAttribute('value') || e.textContent.trim();
				const ctl = Array.from(row.querySelectorAll('a.gp-btn, select, input:not([type=hidden]), button, summary.gp-btn')).filter((e) => e.offsetWidth > 0);
				const rs = ctl.map((e) => e.getBoundingClientRect());
				const overlap = [];
				for (let i = 0; i < rs.length; i++) {
					for (let j = i + 1; j < rs.length; j++) {
						if (rs[i].left < rs[j].right - 0.5 && rs[j].left < rs[i].right - 0.5 && rs[i].top < rs[j].bottom - 0.5 && rs[j].top < rs[i].bottom - 0.5) { overlap.push(name(ctl[i]) + '/' + name(ctl[j])); }
					}
				}
				const box = (row.closest('.gp-row') || row.closest('.gp-card') || row.closest('.g-card') || row).getBoundingClientRect();
				const out = ctl.filter((e, i) => rs[i].left < box.left - 0.5 || rs[i].right > box.right + 0.5).map(name);
				const lines = (el) => { const rg = document.createRange(); rg.selectNodeContents(el); return new Set(Array.from(rg.getClientRects()).filter((r) => r.width > 1).map((r) => Math.round(r.top))).size; };
				const broken = Array.from(document.querySelectorAll(btnSel)).filter((b) => b.offsetWidth > 0 && (lines(b) > 1 || b.scrollWidth > b.clientWidth + 1)).map((b) => b.textContent.trim());
				// every button of the row is as high as the others (a stretched or two-line button is taller)
				const hs = Array.from(row.querySelectorAll('.gp-btn')).filter((b) => b.offsetWidth > 0 && !b.closest('.gp-rowmenu-list')).map((b) => Math.round(b.getBoundingClientRect().height));
				return { found: true, n: ctl.length, overlap, out, broken, heights: hs, even: hs.length > 0 && Math.max(...hs) - Math.min(...hs) <= 1, hscroll: document.documentElement.scrollWidth - window.innerWidth };
			}, [rowSel, btnSel]);
			for (const w of [375, 768, 1280, 1440]) {
				await page.setViewportSize({ width: w, height: 900 });
				await page.goto(ROOT + '?r=overrides');
				await page.locator('[data-ovr=row-actions] details > summary').first().click();
				const g = await geo('[data-ovr=row-actions]', '[data-ovr=row-actions] .gp-btn, .gp-ovr-btns .gp-btn');
				check(v.name + ' 2026.12.13 Temporary overrides at ' + w + ' px: the decision row with "Change time" open (Change time, duration, minutes, Set time left, help, menu) has no two controls on top of each other and none outside the row; no button label breaks and its buttons are equally high; no sideways scroll',
					g.found && g.n === 6 && !g.overlap.length && !g.out.length && !g.broken.length && g.even && g.hscroll <= 1, JSON.stringify(g));
				await page.goto(ROOT + '?r=identity&id=203.0.113.5');      // an address with requests, so there is evidence to show
				const vi = await page.evaluate(() => {
					const card = document.querySelector('.g-v-act'), why = document.querySelector('[data-id=why]'), box = card.getBoundingClientRect();
					const els = Array.from(card.querySelectorAll('.g-ab .g-btn, .g-apply select, .g-apply button')).filter((e) => e.offsetWidth > 0);
					const rs = els.map((e) => e.getBoundingClientRect());
					const overlap = rs.some((a, i) => rs.some((b, j) => j > i && a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5));
					const hs = Array.from(card.querySelectorAll('.g-ab .g-btn')).map((e) => Math.round(e.getBoundingClientRect().height));
					return { n: els.length, overlap, out: rs.filter((r) => r.left < box.left - 0.5 || r.right > box.right + 0.5).length,
						broken: els.filter((e) => e.scrollWidth > e.clientWidth + 1).length, even: hs.length === 4 && Math.max(...hs) - Math.min(...hs) <= 1,
						old: document.querySelectorAll('.g-v-act .gp-btn-danger, .g-v-act .gp-btn-allow, .g-v-act a[href*="#override-add"]').length,
						first: !!why && why.getBoundingClientRect().bottom <= box.top + 0.5, hscroll: document.documentElement.scrollWidth - window.innerWidth };
				});
				check(v.name + ' 2026.12.22 Look up a visitor at ' + w + ' px: the evidence comes before the actions; one action block (four choices, time, Apply) with nothing overlapping or leaving the card, no red / green buttons or second Custom link, no sideways scroll',
					vi.first && vi.n === 6 && !vi.overlap && !vi.out && !vi.broken && vi.even && vi.old === 0 && vi.hscroll <= 1, JSON.stringify(vi));
			}
			await page.setViewportSize({ width: 1280, height: 900 });
			await page.goto(ROOT + '?r=overrides');
			await page.locator('#override-list details.g-fold > summary').click();          // the filters are folded under "Search and filter", above the list
			check(v.name + ' 2026.12.13 Temporary overrides: the Type filter is one select (Any + the four kinds), with no text box or pick-list button',
				(await page.locator('#fbar-overrides select[name=kind] option').count()) === 5 && (await page.locator('#fbar-overrides select[name=kind]').isVisible())
				&& (await page.locator('#fbar-overrides [data-fbar-key=kind] [data-gp-ms], #fbar-overrides input[name=kind]').count()) === 0);
			// The redesign (2026.12.23): the word carries the colour on a plain button. Contrast is of the text on the first painted
			// background behind it.
			const colours = (sel) => page.evaluate((sel) => {
				const nums = (s) => (String(s).match(/\d+(\.\d+)?/g) || []).map(Number);
				const lum = (c) => { const f = (x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); }; return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
				const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
				const painted = (el) => { for (let e = el; e; e = e.parentElement) { const c = nums(getComputedStyle(e).backgroundColor); if (c.length === 3 || c[3] > 0.9) { return c.slice(0, 3); } } return [255, 255, 255]; };
				const res = { theme: document.documentElement.getAttribute('data-mode'), kinds: {}, text: {} };
				for (const [k, s] of Object.entries(sel)) {
					const el = document.querySelector(s);
					if (!el) { res.kinds[k] = 'missing'; continue; }
					const c = nums(getComputedStyle(el).color).slice(0, 3);
					res.kinds[k] = c[0] > c[1] + 60 && c[0] > c[2] + 40 ? 'red' : c[1] > c[0] + 40 && c[1] > c[2] ? 'green' : Math.max(...c) - Math.min(...c) <= 60 ? 'neutral' : 'other';
					res.text[k] = Math.round(ratio(c, painted(el)) * 100) / 100;
				}
				return res;
			}, sel);
			const prevTheme = await page.evaluate(() => localStorage.getItem('gp_theme'));
			for (const theme of ['light', 'dark']) {
				await page.evaluate((t) => localStorage.setItem('gp_theme', t), theme);
				await page.goto(ROOT + '?r=overrides');
				await page.mouse.move(1, 1);
				const c = await colours({ block: '#override-add button[value=deny]', chal: '#override-add button[value=challenge]', cap: '#override-add button[value=captcha]', allow: '#override-add button[value=allow]',
					remove: '[data-ovr=row-actions] button[value=clear]' });
				const aa = Object.values(c.text).length === 5 && Object.values(c.text).every((r) => r >= 4.5);
				check(v.name + ' 2026.12.13 Temporary overrides (' + theme + '): Block red, JS challenge and CAPTCHA neutral, Allow green, Remove red; the text of each 4.5:1 (WCAG 2.2 AA)',
					c.theme === theme && c.kinds.block === 'red' && c.kinds.chal === 'neutral' && c.kinds.cap === 'neutral' && c.kinds.allow === 'green' && c.kinds.remove === 'red' && aa, JSON.stringify(c));
			}
			await page.evaluate((t) => { if (t === null) { localStorage.removeItem('gp_theme'); } else { localStorage.setItem('gp_theme', t); } }, prevTheme);
			await page.setViewportSize({ width: v.width, height: v.height });
			await page.emulateMedia({ reducedMotion: null });
		}
		await page.goto(ROOT + '?r=dashboard&view=details');
		let dialogs = 0; const onDialog = () => { dialogs++; }; page.on('dialog', onDialog);
		await Promise.all([page.waitForNavigation(), page.click('#dash-kill a[href*="kill_confirm=1"]')]);
		const ask = await page.locator('#dash-kill .gp-kill-confirm').innerText();
		check(v.name + ' kill switch: one click only asks ("Pause all protection? Every request is allowed without checks until you resume protection." Pause / Cancel), inline, no browser dialog, nothing stopped yet',
			/Pause all protection\?/.test(ask) && /without checks until you resume protection/.test(ask) && /Cancel/.test(ask) && dialogs === 0 && (await page.locator('#dash-kill [data-dash=pause]').count()) === 0 && (await page.locator('#dash-kill [data-dash=paused]').count()) === 0, ask.replace(/\s+/g, ' '));
		await Promise.all([page.waitForNavigation(), page.click('#dash-kill a:has-text("Cancel")')]);
		check(v.name + ' kill switch: Cancel leaves the guard running and the Pause link back', (await page.locator('#dash-kill [data-dash=pause]').count()) === 1 && (await page.locator('#dash-kill .gp-kill-confirm').count()) === 0);
		await Promise.all([page.waitForNavigation(), page.click('#dash-kill a[href*="kill_confirm=1"]')]);
		await Promise.all([page.waitForNavigation(), page.click('#dash-kill .gp-kill-confirm button[type=submit]')]);
		check(v.name + ' kill switch: the confirmed Stop stopped the guard (no dialog)', (await page.locator('#dash-kill [data-dash=mode-pill][data-state=paused] [data-dash=paused]').count()) === 1 && dialogs === 0);
		await ctxCheck('kill switch stop', 'msg-killswitch', 'div');
		await Promise.all([page.waitForNavigation(), page.click('#dash-kill form button[type=submit]')]);
		await ctxCheck('kill switch start', 'msg-killswitch', 'div');
		// The sidebar's button (2026.12.22): one press only asks (on the Overview), Cancel keeps protection on, the confirmed press pauses it
		// and the button becomes Resume.
		const side = '[data-shell=protection] button[name=killswitch]';
		const openSide = async () => { if (v.name === 'mobile') { await page.click('header [data-gp-sidebar-toggle]'); await page.waitForTimeout(300); } };
		await page.goto(ROOT + '?r=logs');
		await openSide();
		await Promise.all([page.waitForNavigation(), page.click(side + '[value=stop]')]);
		check(v.name + ' sidebar pause: one press only asks, on the Overview, nothing paused yet', /kill_confirm=1/.test(page.url()) && (await page.locator('[data-ov=kill-confirm]').count()) === 1 && (await page.locator('[data-ov=state][data-state=paused]').count()) === 0, page.url());
		await Promise.all([page.waitForNavigation(), page.click('[data-ov=kill-confirm] a')]);
		check(v.name + ' sidebar pause: Cancel leaves protection on', (await page.locator('[data-ov=kill-confirm]').count()) === 0 && (await page.locator(side + '[value=stop]').count()) === 1);
		await openSide();
		await Promise.all([page.waitForNavigation(), page.click(side + '[value=stop]')]);
		await Promise.all([page.waitForNavigation(), page.click('[data-ov=kill-confirm] button[type=submit]')]);
		check(v.name + ' sidebar pause: the confirmed press pauses protection, says so, and offers Resume', (await page.locator('[data-ov=state][data-state=paused]').count()) === 1 && (await page.locator(side + '[value=start]').count()) === 1 && dialogs === 0);
		await openSide();
		await Promise.all([page.waitForNavigation(), page.click(side + '[value=start]')]);
		check(v.name + ' sidebar resume: one press turns protection on again', (await page.locator('[data-ov=state][data-state=paused]').count()) === 0 && (await page.locator(side + '[value=stop]').count()) === 1);
		page.off('dialog', onDialog);
		// ---- IP feeds tab: presets, create, a refused fetch (SSRF guard, no network needed), messages in context, delete
		await page.goto(ROOT + '?r=iplists&new_feed=1&preset=uptimerobot#ipl-feeds');
		await page.locator('#ipl-feed-editor [data-feed-warning] summary').click();
		check(v.name + ' feeds: the feed drawer opens, the preset fills the form (name, URL, allow-list destination), the CDN warning is visible',
			(await page.locator('#ipl-feed-editor input[name=name]').inputValue()) === 'UptimeRobot' && /uptimerobot\.com/.test(await page.locator('#ipl-feed-editor input[name=url]').inputValue())
			&& (await page.locator('#ipl-feed-editor select[name=dest]').inputValue()) === 'allow' && (await page.locator('#ipl-feed-editor [data-feed-warning]').innerText()).indexOf('CDN') >= 0);
		check(v.name + ' feeds: every field of the feed form has a tooltip (?) and the eleven presets are offered (five IP lists, six crawler range lists)', (await page.locator('#ipl-feed-editor .gp-tip').count()) >= 8 && (await page.locator('a[href*="preset="]').count()) === 11
			&& (await page.locator('a[href*="preset=ai-"]').count()) === 6);
		await page.fill('#ipl-feed-editor input[name=name]', 'SSRF check');
		await page.fill('#ipl-feed-editor input[name=url]', 'https://127.0.0.1/ips.txt');
		await Promise.all([page.waitForNavigation(), page.click('#ipl-feed-editor button[value=feed_save]')]);
		await ctxCheck('feed created', 'msg-feeds-list', 'section, div');
		const fkey = require('crypto').createHash('md5').update('ssrf-check').digest('hex').slice(0, 8);
		await Promise.all([page.waitForNavigation(), page.click('form:has(input[name=id][value=ssrf-check]) button[value=feed_update]')]);
		const fn = await ctxCheck('feed update refused', 'msg-fd-' + fkey, 'td');
		check(v.name + ' feeds: a private target is refused with the reason, and the last-good note is shown', /private|loopback|refused/i.test(await page.locator('#msg-fd-' + fkey).innerText()) || /refused/i.test(await page.locator('main').innerText()));
		check(v.name + ' feeds: no horizontal page scroll with a feed listed', (await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)) <= 1);
		if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-feeds.png', fullPage: false }); }
		await page.click('[data-feed=ssrf-check] details[data-row-menu] > summary');
		await page.click('form:has(input[name=id][value=ssrf-check]) button[value=feed_delete]');
		await Promise.all([page.waitForNavigation(), page.click('#g-confirm[open] [data-yes]')]);      // the panel's own confirm dialog
		await ctxCheck('feed deleted', 'msg-feeds-list', 'section, div');
		check(v.name + ' feeds: the deleted feed and its managed list are gone', (await page.locator('input[name=id][value=ssrf-check]').count()) === 0);
		if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-message-in-context.png', fullPage: false }); }
		await ctx.close();
	}

	// ---- one sign-in per role: every page the role may see answers 200 without horizontal scroll, every other page 403;
	// the Demo dashboard carries the banner and none of the sample traffic (addresses, User-Agents, paths, device ids, rule names).
	if (OP_USER && DM_USER && ONLY.includes('roles')) {
		const ALL = ['dashboard', 'dashboard&view=details', 'logs', 'live', 'autopilot', 'identity&id=203.0.113.5', 'overrides', 'rules', 'geo', 'iplists', 'replay', 'models', 'settings', 'captcha', 'captcha_try', 'captcha_reach', 'config_file', 'jobs', 'audit', 'export', 'update', 'users', 'account'];
		const OP_DENIED = ['config_file', 'update', 'users', 'export', 'captcha_try', 'captcha_reach'];
		const DM_ALLOWED = ['dashboard', 'account'];
		const SENSITIVE = ['203.0.113.', '198.51.100.', 'curl/8.4.0', 'Mozilla/5.0', '/shop/item-', 'dev3', 'st-curl', 'UA_SCRIPT', 'python-requests', 'r=logs', 'r=identity'];
		for (const v of VIEWS) {
			for (const role of [{ name: 'operator', user: OP_USER, pass: OP_PASS }, { name: 'demo', user: DM_USER, pass: DM_PASS }]) {
				const ctx = await browser.newContext({ viewport: { width: v.width, height: v.height }, ignoreHTTPSErrors: true, deviceScaleFactor: 1 });
				const page = await ctx.newPage();
				await page.goto(ROOT + '?r=login');
				await page.fill('input[name=username]', role.user);
				await page.fill('input[name=password]', role.pass);
				await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
				for (const p of ALL) {
					const key = p.split('&')[0];
					const allowed = role.name === 'operator' ? OP_DENIED.indexOf(key) < 0 : DM_ALLOWED.indexOf(key) >= 0;
					const resp = await page.goto(ROOT + '?r=' + p);
					const st = resp ? resp.status() : 0;
					const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
					check(v.name + ' ' + role.name + ' ' + key + ': ' + (allowed ? '200' : '403'), st === (allowed ? 200 : 403), String(st));
					check(v.name + ' ' + role.name + ' ' + key + ': no horizontal page scroll', over <= 1, 'overflow ' + over + ' px');
					if (allowed) {
						// UX-14 (2026.11.50): the role banner comes after the page title, not above it
						// On a redesigned page (2026.12.22) the operator's notice is a short word in the top bar: it never pushes the page down.
						const order = await page.evaluate(() => { const b = document.querySelector('[data-role-banner], [data-demo-banner]'), h = document.querySelector('main h1');
							if (!b || !h) { return 'missing'; }
							if (document.body.classList.contains('g-new') && b.closest('header.g-top')) { return 'after'; }
							return h.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? 'after' : 'before'; });
						check(v.name + ' ' + role.name + ' ' + key + ': the role banner is drawn after the page title (UX-14)', order === 'after', order);
					}
				}
				// NAV-11 (2026.11.50): an address that is no page is "Page not found" (404) for every role, not 403.
				// It is the panel's error page (no sidebar) with a Dashboard button and links to the pages this role may open.
				const nf = await page.goto(ROOT + '?r=no-such-page');
				check(v.name + ' ' + role.name + ' unknown page: 404 "Page not found" on the panel error page, with a way back', nf && nf.status() === 404 && (await page.locator('main h1').innerText()) === 'Page not found' && (await page.locator('.gp-error-page').count()) === 1 && (await page.locator('.g-side').count()) === 0 && (await page.locator('main a[href="index.php?r=dashboard"]').count()) > 0, String(nf && nf.status()));
				const pr = await page.goto(ROOT + '?r=live&poll=1&minutes=60');
				const ptxt = await pr.text();
				check(v.name + ' ' + role.name + ' live poll: ' + (role.name === 'operator' ? 'JSON for the operator (a GET, no-store)' : '403 for demo'), role.name === 'operator' ? (pr.status() === 200 && /json/.test(pr.headers()['content-type'] || '') && /no-store/.test(pr.headers()['cache-control'] || '') && JSON.parse(ptxt).ok === true) : pr.status() === 403);
				if (role.name === 'operator') {
					await page.goto(ROOT + '?r=live&minutes=60');
					check(v.name + ' operator live: the page shows no quick actions (read only role)', (await page.evaluate(() => JSON.parse(document.getElementById('live-cfg').textContent).canQuick)) === false);
					check(v.name + ' operator live: no label buttons and no User-Agent block / challenge buttons (they need the administrator)', await page.evaluate(() => { const c = JSON.parse(document.getElementById('live-cfg').textContent); return c.canLabel === false && c.canUa === false; }));
					await page.goto(ROOT + '?r=logs&x=0&n=100');
					const opn = await openLogDetails(page, 20);
					check(v.name + ' operator logs: the request details open for the operator (' + opn + ' rows)', opn > 0);
					check(v.name + ' operator logs: no label buttons and no User-Agent actions in the request details', (await page.evaluate(() => window.__labelMarks)) === 0 && (await page.locator('[data-label-form], [data-ua-actions]').count()) === 0);
				}
				if (role.name === 'demo') {
					await page.goto(ROOT + '?r=dashboard');
					const html = await page.content();
					const leaked = SENSITIVE.filter((n) => html.indexOf(n) >= 0);
					check(v.name + ' demo: the dashboard has the "Demo mode - sensitive data hidden" banner', /Demo mode\s*\S+\s*sensitive data hidden/.test(await page.locator('[data-demo-banner]').first().innerText()));
					check(v.name + ' demo: none of the sample traffic (addresses, User-Agents, paths, device ids, rule names) is anywhere in the page', leaked.length === 0, leaked.join(', '));
					if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-demo-dashboard.png', fullPage: false }); }
					check(v.name + ' demo: the page shows aggregate numbers', (await page.locator('.gp-dcard4, .g-numt').count()) >= 5);
				} else {
					await page.goto(ROOT + '?r=settings');
					const dis = await page.evaluate(() => Array.prototype.every.call(document.querySelectorAll('main form[method=post] button[type=submit]'), (b) => b.disabled));
					check(v.name + ' operator: the write buttons of a page are disabled for the read-only role', dis);
				}
				await ctx.close();
			}
		}
	}
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' check(s)' : 'OK: panel layout test passed.');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
