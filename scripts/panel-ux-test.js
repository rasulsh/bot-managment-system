#!/usr/bin/env node
// Panel UX test in a real browser (Playwright, headless Chromium): the 2026.11.42 additions.
//
//   node scripts/panel-ux-test.js <BASE_URL> <panel-path> <user> <password> [screenshot-dir] [operator-user operator-password]
//
// Run by scripts/panel-layout-test.sh after the layout test, against the same throw-away panel. Checks, at 390 px and 360 px (phones) and
// 1600 px (desktop), light and dark:
//   * the menu (2026.12.22): a sidebar with eleven entries (slides in from the header's menu button on a phone, where a bottom bar has the four
//     daily ones), every page of the old menu still reachable from it (tabs under the header, the Traffic filter panel), tap targets of at
//     least 40 px, inside the screen; no page of the menu has horizontal scroll or a clipped button / table;
//   * interactive elements of every page are at least 40 px high on a phone;
//   * country flags: a local image (data URI inside ONE versioned stylesheet), the code as text, the name as title, nothing from another site,
//     the stylesheet only on pages that show a flag;
//   * the monitoring exclusions: the chip with the number and "show" on Logs, Live and the Dashboard, and that "show" shows the rows;
//   * the Logs pager: First / Older / Newer / Last, page size, jump to a time, "rows X-Y of ~N", the position in the URL, a compressed day;
//   * the IP list editor: the entries are in the box, the three modes, the preview with its counts, the Entries tab (add / remove one entry),
//     the renamed safety-caps checkbox with the typed confirmation.
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, SHOTS, OPUSER, OPPASS] = process.argv.slice(2);
if (!BASE || !USER || !PASS) { console.error('Usage: node panel-ux-test.js BASE_URL PANEL_PATH USER PASSWORD [SHOT_DIR]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const ORIGIN = new URL(BASE).origin;
const VIEWS = [{ name: 'phone390', width: 390, height: 844, phone: true }, { name: 'phone360', width: 360, height: 740, phone: true }, { name: 'desktop', width: 1600, height: 1000, phone: false }];
// TEST_VIEWS (scripts/panel-layout-test.sh --part): run only these parts, comma separated: phone390, phone360, desktop, p7. Unset: all of them.
const PARTS = ['phone390', 'phone360', 'desktop', 'p7'];
const ONLY = process.env.TEST_VIEWS ? process.env.TEST_VIEWS.split(',') : PARTS;
if (ONLY.some((o) => PARTS.indexOf(o) < 0)) { console.error('TEST_VIEWS: ' + ONLY.join(',') + ' (known: ' + PARTS.join(', ') + ')'); process.exit(2); }
// The menu (2026.12.22, the redesign; Autopilot 2026.12.36): eleven entries in two groups. A page with more than one tab under it shows the tabs below the header;
// Live and Look up a visitor are links of the Traffic filter panel. Every page of the 2026.11.50 menu must stay reachable.
const MENU = ['overview', 'cases', 'autopilot', 'traffic', 'rules', 'iplists', 'decisions', 'learning', 'health', 'settings', 'users'];
const GROUPS = ['Protect', 'Manage'];
const ALL_PAGES = ['dashboard', 'live', 'logs', 'identity', 'rules', 'iplists', 'overrides', 'exempt', 'geo', 'autopilot', 'models', 'replay', 'labels', 'settings', 'captcha', 'captcha_try', 'captcha_reach', 'config_file', 'jobs', 'update', 'audit', 'export', 'users', 'account'];
const BOTTOM = ['index.php?r=dashboard', 'index.php?r=dashboard&view=cases', 'index.php?r=logs', 'index.php?r=rules'];
const PAGES = ['dashboard', 'logs', 'live&minutes=60', 'identity&id=203.0.113.5', 'overrides', 'rules', 'rules&new=1', 'geo', 'iplists', 'iplists&edit=hosting-ranges', 'iplists&list=hosting-ranges', 'replay', 'autopilot', 'models', 'labels', 'settings', 'captcha', 'captcha_try', 'captcha_reach', 'config_file', 'jobs', 'audit', 'export', 'update', 'users', 'account'];
let failed = 0;
// The rows of Traffic (the request table; a message row after an action is not a request).
const ROWS = '[data-logs=rows] > tr:not(.g-msgrow)';
// Press the request row with this data-key (the table on a wide screen, the two-line list on a phone) and wait for the panel beside it.
const openRow = async (page, key) => {
	await page.locator('[data-key="' + key + '"] a[data-open]:visible, a.g-prow[data-key="' + key + '"]:visible').first().click();
	await page.waitForFunction(() => { const d = document.getElementById('g-dw'); return d && !d.hidden && !!d.querySelector('.g-dw-body, [data-logs=detail-missing]'); }, null, { timeout: 8000 }).catch(() => {});
	await page.locator('#g-dw').evaluate((e) => Promise.all(e.getAnimations().map((a) => a.finished)));      // the panel slides in
};
// What every row's panel holds (each one fetched from the address the row carries), without opening a hundred panels in turn.
const rowPanels = (page) => page.evaluate(async () => {
	const out = { rows: 0, labels: 0, labelIp: 0, labelDev: 0, ua: 0, uaBlock: 0, uaChal: 0, curl: '', devKey: '' };
	for (const tr of document.querySelectorAll('[data-logs=rows] > tr[data-row]')) {
		const doc = new DOMParser().parseFromString(await (await fetch(tr.getAttribute('data-src'), { credentials: 'same-origin' })).text(), 'text/html');
		out.rows++;
		const forms = Array.from(doc.querySelectorAll('[data-label-form]'));
		out.labels += forms.length;
		const dev = forms.filter((f) => !/^[0-9a-f.:]+$/i.test(f.getAttribute('data-label-form')) || !/[.:]/.test(f.getAttribute('data-label-form'))).length;
		out.labelDev += dev; out.labelIp += forms.length - dev;
		if (dev && forms.length > 1 && !out.devKey) { out.devKey = tr.getAttribute('data-key'); }
		out.ua += doc.querySelectorAll('[data-logs=ua-actions]').length;
		out.uaBlock += doc.querySelectorAll('a[data-ua-action=block]').length;
		out.uaChal += doc.querySelectorAll('a[data-ua-action=challenge]').length;
		const c = doc.querySelector('a[data-ua-action=block][href*="curl"]');
		if (c && !out.curl) { out.curl = c.getAttribute('href'); }
	}
	return out;
});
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
		await page.goto(ROOT + '?r=login');
		await page.fill('input[name=username]', USER);
		await page.fill('input[name=password]', PASS);
		await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
		const T = (s) => v.name + ' ' + s;

		// ------------------------------------------------------------------------------------------------ the menu
		await page.goto(ROOT + '?r=dashboard');
		const bar = await page.evaluate(() => {
			const nav = document.querySelector('.g-bnav');
			const vis = !!nav && getComputedStyle(nav).display !== 'none';
			const items = vis ? Array.from(nav.querySelectorAll('a')).map((a) => { const r = a.getBoundingClientRect(); return { href: a.getAttribute('href'), w: Math.round(r.width), h: Math.round(r.height), r: Math.round(r.right), b: Math.round(r.bottom) }; }) : [];
			const side = document.getElementById('gp-sidebar');
			return { vis: vis, items: items, sideVisible: !!side && getComputedStyle(side).display !== 'none' && side.getBoundingClientRect().right > 1,
				sideKeys: Array.from(side.querySelectorAll('a.g-nav')).map((a) => a.getAttribute('data-nav')), sideLinks: Array.from(side.querySelectorAll('a.g-nav')).map((a) => a.getAttribute('href')),
				sideGroups: Array.from(side.querySelectorAll('.g-h6')).map((h) => h.textContent.trim()), vw: window.innerWidth, vh: window.innerHeight };
		});
		if (v.phone) {
			// On a phone the sidebar is off the screen and the hamburger in the header slides it in (with a backdrop); it holds every entry of
			// the menu. The four daily entries are also in a bar at the bottom of the screen (2026.12.22).
			const side0 = await page.evaluate(() => { const s = document.getElementById('gp-sidebar'); const r = s.getBoundingClientRect(); const m = document.querySelector('[data-gp-sidebar-toggle]'); const mr = m.getBoundingClientRect();
				return { off: r.right <= 1 || getComputedStyle(s).visibility === 'hidden', menuShown: !m.hidden && mr.width >= 40 && mr.height >= 40, exp: m.getAttribute('aria-expanded') }; });
			check(T('the sidebar is off the screen and the header has the menu button (at least 40 x 40 px)'), side0.off && side0.menuShown && side0.exp === 'false', JSON.stringify(side0));
			check(T('the bottom bar has Overview, Cases, Traffic and Rules, each at least 40 x 40 px, inside the screen'),
				bar.vis && JSON.stringify(bar.items.map((i) => i.href)) === JSON.stringify(BOTTOM) && bar.items.every((i) => i.h >= 40 && i.w >= 40 && i.r <= v.width + 1 && i.b <= v.height + 1), JSON.stringify(bar.items));
			await page.click('[data-gp-sidebar-toggle]');
			await page.waitForTimeout(400);
			const sh = await page.evaluate(() => {
				const s = document.getElementById('gp-sidebar'); const r = s.getBoundingClientRect(); const bd = document.querySelector('[data-gp-sidebar-backdrop]');
				const links = Array.from(s.querySelectorAll('a.g-nav')).map((a) => { const b = a.getBoundingClientRect(); return { k: a.getAttribute('data-nav'), h: Math.round(b.height), l: Math.round(b.left), r: Math.round(b.right) }; });
				return { open: s.classList.contains('show'), left: Math.round(r.left), right: Math.round(r.right), scroll: document.documentElement.scrollWidth - window.innerWidth, links: links,
					exp: document.querySelector('[data-gp-sidebar-toggle]').getAttribute('aria-expanded'), backdrop: !!bd && !bd.hidden && getComputedStyle(bd).display !== 'none', dialog: s.getAttribute('role') === 'dialog' && s.getAttribute('aria-modal') === 'true',
					groups: Array.from(s.querySelectorAll('.g-h6')).map((h) => h.textContent.trim()) };
			});
			check(T('the menu button slides the sidebar in: inside the screen, a modal dialog over a backdrop, no horizontal page scroll'), sh.open && sh.left >= 0 && sh.right <= v.width + 1 && sh.scroll <= 1 && sh.exp === 'true' && sh.backdrop && sh.dialog, JSON.stringify(Object.assign({}, sh, { links: sh.links.length })));
			check(T('the sliding sidebar holds every entry of the menu, in its order and its two groups'), JSON.stringify(sh.links.map((l) => l.k)) === JSON.stringify(MENU) && JSON.stringify(sh.groups) === JSON.stringify(GROUPS), JSON.stringify([sh.links.map((l) => l.k), sh.groups]));
			check(T('every entry of the sidebar is at least 40 px high and inside the screen'), sh.links.every((l) => l.h >= 40 && l.l >= 0 && l.r <= v.width + 1), JSON.stringify(sh.links.filter((l) => l.h < 40 || l.r > v.width)));
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-sidebar.png' }); }
			await page.keyboard.press('Escape');
			await page.waitForTimeout(300);
			check(T('Esc closes the sidebar and gives the focus back to the menu button'), await page.evaluate(() => !document.getElementById('gp-sidebar').classList.contains('show') && document.activeElement === document.querySelector('[data-gp-sidebar-toggle]')
				&& document.querySelector('[data-gp-sidebar-toggle]').getAttribute('aria-expanded') === 'false'));
			await page.click('[data-gp-sidebar-toggle]'); await page.waitForTimeout(300);
			await Promise.all([page.waitForNavigation(), page.click('#gp-sidebar a[data-nav=rules]')]);
			check(T('Rules is reachable from the sliding sidebar, which is closed on the new page'), /[?&]r=rules/.test(page.url()) && (await page.locator('#rules-list').count()) === 1
				&& !(await page.evaluate(() => document.getElementById('gp-sidebar').classList.contains('show'))), page.url());
			await page.goto(ROOT + '?r=settings');
			check(T('on Settings the sidebar marks Settings (NAV-8)'), await page.evaluate(() => document.querySelector('#gp-sidebar a[data-nav=settings]').getAttribute('aria-current') === 'page'));
		} else {
			check(T('the side menu is shown beside the content (no bottom bar)'), bar.sideVisible && !bar.vis && bar.sideKeys.length === MENU.length);
			check(T('the side menu has two groups with headings, the eleven entries in the agreed order'), JSON.stringify(bar.sideGroups) === JSON.stringify(GROUPS) && JSON.stringify(bar.sideKeys) === JSON.stringify(MENU), JSON.stringify([bar.sideGroups, bar.sideKeys]));
			// every page of the old menu: an entry of the sidebar, a tab under an entry, a link of the Traffic page (its filter panel, the Live
			// button), the user menu (My account), the Settings page (the config file, Try the CAPTCHA) or the IP lists page (the bypass list)
			const reach = new Set();
			for (const l of bar.sideLinks) {
				await page.goto(new URL(l, ROOT).toString());
				const found = await page.evaluate(() => ({ r: new URLSearchParams(location.search).get('r'), tabs: Array.from(document.querySelectorAll('[data-shell=subtabs] a, #tr-filters a[data-nav], main a.g-live[data-nav]')).map((a) => [a.getAttribute('data-nav'), a.getAttribute('href')]) }));
				reach.add(found.r);
				found.tabs.forEach((t) => reach.add(t[0]));
				const more = await page.evaluate(() => [['account', 'a[href="index.php?r=account"]'], ['config_file', 'main a[href="index.php?r=config_file"]'], ['captcha', 'main a[href="index.php?r=captcha"]'], ['captcha_try', 'main a[href="index.php?r=captcha_try"]'], ['captcha_reach', 'main a[href="index.php?r=captcha_reach"]'], ['exempt', 'main a[href="#ipl-never"]']].filter((x) => !!document.querySelector(x[1])).map((x) => x[0]));
				more.forEach((k) => reach.add(k));
			}
			check(T('every page of the menu before the redesign is still reachable from it'), ALL_PAGES.every((k) => reach.has(k)), JSON.stringify(ALL_PAGES.filter((k) => !reach.has(k))));
			await page.goto(ROOT + '?r=iplists');
			await page.click('main a[href="#ipl-never"]');
			const nv1 = await page.locator('#ipl-never').waitFor({ state: 'visible', timeout: 3000 }).then(() => true, () => false);
			await page.goto(ROOT + '?r=settings#set-paths');
			check(T('the bypass list is reached from IP lists, and its settings open at #set-paths'), nv1 && (await page.locator('[data-panel=paths]').isVisible()), String(nv1));
		}

		// ------------------------------------------------------------------------------------------------ every page: no scroll, tap targets
		if (v.phone) {
			for (const p of PAGES) {
				await page.goto(ROOT + '?r=' + p);
				await page.waitForTimeout(120);
				const m = await page.evaluate(() => {
					const vis = (e) => { const r = e.getBoundingClientRect(); const st = getComputedStyle(e); return r.width > 0 && r.height > 0 && st.visibility !== 'hidden' && st.display !== 'none' && !e.closest('[hidden]') && !e.closest('details:not([open]) > :not(summary)') && !e.disabled; };
					const small = [];
					Array.prototype.slice.call(document.querySelectorAll('main button, main a.gp-btn, main a.g-btn, main .g-seg > a, main select, main input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]), main summary, main .gp-tab, main [role=tab], .g-bnav a, .g-top button, .g-top a.g-ib, .g-top summary, .g-subtabs a')).forEach((e) => {
						if (!vis(e) || e.classList.contains('gp-tip-btn')) { return; }
						const r = e.getBoundingClientRect();
						if (r.height < 39.5) { small.push((e.className || e.tagName).toString().slice(0, 40) + ' ' + Math.round(r.width) + 'x' + Math.round(r.height) + ' "' + (e.innerText || e.value || '').trim().slice(0, 20) + '"'); }
					});
					// a button or a table cell that is cut off: its content wider than its box, with no scrolling wrapper
					const clipped = [];
					Array.prototype.slice.call(document.querySelectorAll('main .gp-btn, main .gp-badge, main .g-btn, main .g-bd')).forEach((e) => { if (vis(e) && e.scrollWidth > e.clientWidth + 2 && getComputedStyle(e).overflow !== 'visible') { clipped.push((e.innerText || '').trim().slice(0, 20)); } });
					const tables = [];
					Array.prototype.slice.call(document.querySelectorAll('main table')).forEach((t) => {
						if (!vis(t)) { return; }
						const w = t.closest('.gp-table-wrap'); const fits = t.getBoundingClientRect().right <= window.innerWidth + 1;
						if (!fits && !(w && getComputedStyle(w).overflowX !== 'visible')) { tables.push('table wider than the screen without a scrolling wrapper'); }
					});
					return { over: document.documentElement.scrollWidth - window.innerWidth, small: small.slice(0, 6), nsmall: small.length, clipped: clipped, tables: tables };
				});
				const label = T(p.split('&')[0] + (p.indexOf('&') > 0 ? ' (' + p.split('&')[1] + ')' : ''));
				check(label + ': no horizontal page scroll', m.over <= 1, 'overflow ' + m.over + ' px');
				check(label + ': buttons, fields and menu entries are at least 40 px high', m.nsmall === 0, m.nsmall + ': ' + JSON.stringify(m.small));
				check(label + ': no clipped button, no table wider than the screen outside a scrolling wrapper', m.clipped.length === 0 && m.tables.length === 0, JSON.stringify([m.clipped, m.tables]));
			}
		}

		// ------------------------------------------------------------------------------------------------ flags
		await page.goto(ROOT + '?r=logs&x=0');
		const fl = await page.evaluate(() => {
			const link = document.querySelector('link[data-flags]');
			const f = document.querySelector('.gp-flag.gp-flag-ir');
			const cc = f && f.closest('.gp-cc');
			const st = f ? getComputedStyle(f) : null;
			return { link: link ? link.getAttribute('href') : '', n: document.querySelectorAll('.gp-flag').length, title: cc ? cc.getAttribute('title') : '', code: cc ? cc.innerText.trim() : '',
				bg: st ? st.backgroundImage.slice(0, 40) : '', w: f ? Math.round(f.getBoundingClientRect().width) : 0, hidden: f ? f.getAttribute('aria-hidden') : '' };
		});
		// (the table with the network column is not shown on a phone: there the country is in the row's panel, so only the width is not measured)
		check(T('logs: the flag is a local image: 16 px, a data-URI SVG, decorative, the code stays as text and the name is its title'), fl.n > 0 && fl.w === (v.phone ? 0 : 16) && /^url\("data:image\/svg\+xml/.test(fl.bg) && fl.hidden === 'true' && fl.code === 'IR' && fl.title === 'Iran', JSON.stringify(fl));
		check(T('logs: the flag stylesheet is ONE versioned asset (flags.css?v=<version>-<hash>)'), /^assets\/flags\.css\?v=[0-9][0-9A-Za-z._-]*-[0-9a-f]{8}$/.test(fl.link), fl.link);
		await page.goto(ROOT + '?r=users');
		check(T('a page without a country has no flag stylesheet'), (await page.locator('link[data-flags]').count()) === 0);
		await page.goto(ROOT + '?r=live&minutes=60');
		await page.waitForSelector('#live-rows > *', { timeout: 8000 }).catch(() => {});
		const lv = await page.evaluate(() => ({ link: !!document.querySelector('link[data-flags]'), flags: document.querySelectorAll('#live-rows .gp-flag').length, code: (document.querySelector('#live-rows .gp-cc-code') || {}).innerText || '', title: (document.querySelector('#live-rows .gp-cc') || { title: '' }).title }));
		check(T('live: country flags in the rows, same local stylesheet'), lv.link && lv.flags > 0 && /^[A-Z]{2}$/.test(lv.code) && lv.title.length > 2, JSON.stringify(lv));
		await page.goto(ROOT + '?r=dashboard&view=details');
		await page.click('[role=tab][data-tab=countries]').catch(() => {});
		check(T('dashboard: the countries tab shows flags'), (await page.locator('#dash-top .gp-flag').count()) > 0);
		check(T('flags: nothing was requested from another site and the console is clean'), problems.length === 0, problems.slice(0, 3).join(' | '));

		// ------------------------------------------------------------------------------------------------ exclusions
		await page.goto(ROOT + '?r=logs&n=200&x=1');
		const exRows = () => page.evaluate((sel) => ({ rows: document.querySelectorAll(sel).length, chip: (document.querySelector('[data-logs=hidden-chip]') || { innerText: '' }).innerText.replace(/\s+/g, ' '), panelRows: Array.from(document.querySelectorAll(sel)).filter((e) => /\/panel\/index\.php|\/cron/.test(e.textContent)).length }), ROWS);
		const lg1 = await exRows();
		await page.goto(ROOT + '?r=logs&n=200&x=0');
		const lg0 = await exRows();
		check(T('logs: with the exclusions the panel, allow-list and server requests are hidden and a chip says how many ("N requests hidden ... show")'), lg1.rows > 0 && lg1.panelRows === 0 && /([1-9][0-9]*) requests hidden/.test(lg1.chip) && /show/.test(lg1.chip), JSON.stringify(lg1));
		check(T('logs: "show" (x=0) lists those requests too, and the chip says the exclusions are off (which is also how Logs opens by default)'), lg0.rows === lg1.rows + 6 && lg0.panelRows >= 4 && /are off for this view/.test(lg0.chip), JSON.stringify([lg0.rows, lg1.rows, lg0.chip]));
		await page.goto(ROOT + '?r=live&minutes=60');
		await page.waitForFunction(() => document.querySelectorAll('#live-rows > *').length > 0, null, { timeout: 8000 }).catch(() => {});
		const lv1 = await page.evaluate(() => ({ rows: document.querySelectorAll('#live-rows > *').length, hidden: parseInt((document.getElementById('live-hidden-n') || { textContent: '-1' }).textContent, 10) }));
		await page.evaluate(() => { document.getElementById('live-menu').open = true; });   // 2026.11.57: the box is in View settings
		await page.click('#live-x-chk');
		await page.waitForFunction((n) => document.querySelectorAll('#live-rows > *').length > n, lv1.rows, { timeout: 8000 }).catch(() => {});
		const lv0 = await page.evaluate(() => ({ rows: document.querySelectorAll('#live-rows > *').length, hidden: parseInt((document.getElementById('live-hidden-n') || { textContent: '-1' }).textContent, 10) }));
		check(T('live: the exclusions hide 6 requests and say so; unticking the box shows them'), lv1.hidden === 6 && lv0.rows === lv1.rows + 6 && lv0.hidden === 0, JSON.stringify([lv1, lv0]));
		// The full dashboard (health, funnel, jobs ...) is the details view of the Overview since 2026.12.22.
		await page.goto(ROOT + '?r=dashboard&view=details');
		await page.evaluate(() => { const d = document.getElementById('dash-details'); if (d) { d.open = true; } });   // 2026.11.46: the old cards are under Details
		const dh = await page.evaluate(() => ({ t: (document.querySelector('[data-dash=hidden-chip]') || { innerText: '' }).innerText, link: (document.querySelector('[data-dash=show-hidden]') || { getAttribute: () => '' }).getAttribute('href') }));
		check(T('dashboard: "412 requests hidden by the monitoring exclusions", where they went, a "show" link, and the tiles say they exclude them'), /412 requests hidden/.test(dh.t) && /do NOT include them/.test(dh.t) && /x=0/.test(dh.link), JSON.stringify(dh));
		const id = await page.evaluate(() => { const e = document.querySelector('[data-dash=identify]'); return e ? e.innerText : ''; });
		check(T('dashboard: the Identify hint for the busiest address (address, requests, country, AS, first / last seen, User-Agents, paths)'), /203\.0\.113\.5/.test(id) && /User-Agents/.test(id) && /Top paths/.test(id) && /AS\d+/.test(id), id.slice(0, 200));

		// ------------------------------------------------------------------------------------------------ the 2026.11.46 dashboard
		await page.goto(ROOT + '?r=dashboard&view=details');
		const d2 = await page.evaluate(() => {
			const r = (el) => { const b = el.getBoundingClientRect(); return { x: Math.round(b.left), y: Math.round(b.top + window.scrollY), w: Math.round(b.width), h: Math.round(b.height) }; };
			const cards = Array.prototype.map.call(document.querySelectorAll('[data-card]'), r);
			const wrap = document.querySelector('#dash-main .gp-pchart-wrap:not([hidden])') || document.querySelector('#dash-main .gp-pchart-wrap');
			const order = ['data-dash="mode-pill"', 'id="dash-summary"', 'id="dash-attention"', 'data-card="all"', 'id="dash-main"', 'id="dash-bots"', 'id="dash-networks"', 'id="dash-details"'];   // alerts are open in the test data (UX-1)
			const html = document.querySelector('main').innerHTML;
			let last = -1, inOrder = true; order.forEach((n) => { const p = html.indexOf(n); if (p < last) { inOrder = false; } last = p; });
			return { worst: (document.getElementById('dash-summary') || { getAttribute: () => '' }).getAttribute('data-worst'), sumCls: document.getElementById('dash-summary').className, firstLevel: (document.querySelector('#dash-alerts [data-alerts-first] .gp-alert') || { className: '' }).className, cards, inOrder, details: (document.getElementById('dash-details') || {}).open, summary: (document.querySelector('[data-dash=summary]') || { innerText: '' }).innerText,
				wrapScroll: wrap ? wrap.scrollWidth > wrap.clientWidth + 1 : null, wrapAtEnd: wrap ? Math.abs(wrap.scrollLeft + wrap.clientWidth - wrap.scrollWidth) <= 2 : null, hours: document.querySelectorAll('#dash-main .gp-pc-hour').length,
				pause: !!document.querySelector('[data-dash=pause]'), over: document.documentElement.scrollWidth - window.innerWidth };
		});
		check(T('dashboard: with a Critical alert open the summary card is tinted red, not the accent green, and the first alert is Critical (UX-1)'), d2.worst === 'critical' && /\bgp-dsummary-critical\b/.test(d2.sumCls) && /gp-alert-critical/.test(d2.firstLevel), JSON.stringify([d2.worst, d2.sumCls, d2.firstLevel]));
		const cardRows = {}; d2.cards.forEach((c) => { (cardRows[c.y] = cardRows[c.y] || []).push(c); });
		const perRow = v.width >= 1280 ? 4 : (v.width >= 560 ? 2 : 1);
		check(T('dashboard: header, summary, Needs your attention (alerts are open), four cards, the chart, biggest bots, networks, then Details (collapsed)'), d2.inOrder && d2.details === false && d2.pause && /requests today|No requests/.test(d2.summary), JSON.stringify({ o: d2.inOrder, d: d2.details, s: d2.summary.slice(0, 80) }));
		check(T('dashboard: the four cards ' + perRow + ' per row, equal height'), d2.cards.length === 4 && Object.keys(cardRows).every((k) => cardRows[k].length === perRow && cardRows[k].every((c) => Math.abs(c.h - cardRows[k][0].h) <= 1)), JSON.stringify(d2.cards));
		check(T('dashboard: the chart ' + (v.phone ? 'scrolls inside its box (starting at the newest hour), not the page' : 'fits its card')), d2.over <= 1 && d2.hours >= 24 && (v.phone ? d2.wrapScroll && d2.wrapAtEnd : !d2.wrapScroll), JSON.stringify(d2));
		const lastBar = page.locator('#dash-main [role=tabpanel]:not([hidden]) a.gp-pc-hour').last();
		await lastBar.scrollIntoViewIfNeeded();
		await lastBar.hover();
		const tip = await page.evaluate(() => { const t = document.querySelector('#dash-main .gp-pc-tip:not([hidden])'); return t ? t.innerText : ''; });
		check(T('chart: hovering an hour shows its exact numbers (humans, bots allowed, bots blocked)'), /Humans/.test(tip) && /allowed/.test(tip) && /blocked/.test(tip), tip.slice(0, 160));
		const barHref = await lastBar.getAttribute('href');
		await page.keyboard.press('Escape');
		await Promise.all([page.waitForNavigation(), lastBar.click({ force: true })]);
		check(T('chart: clicking an hour opens the Request log at that hour'), /r=logs/.test(page.url()) && /[?&]date=\d{8}/.test(page.url()) && /[?&]t=\d\d(%3A|:)00/.test(page.url()), page.url() + ' ' + barHref);
		await page.goto(ROOT + '?r=dashboard&view=details');
		await page.click('[data-dash=summary-att]');
		check(T('summary: the attention part jumps to Needs your attention'), /#dash-attention$/.test(page.url()));

		// ------------------------------------------------------------------------------------------------ the Logs pager
		// the number of requests of the day (other tests of the same run may have appended some)
		await page.goto(ROOT + '?r=logs&x=0&n=500');
		const total = await page.locator(ROWS).count();
		await page.goto(ROOT + '?r=logs&x=0&n=50');
		const p1 = await page.evaluate(() => ({ rows: document.querySelectorAll('[data-logs=rows] > tr:not(.g-msgrow)').length, older: !!document.querySelector('[data-logs=older]'), newer: !!document.querySelector('[data-logs=newer]'), range: (document.querySelector('[data-logs=range]') || { innerText: '' }).innerText,
			first: !!document.querySelector('[data-logs=first]'), last: !!document.querySelector('[data-logs=last]'), size: document.querySelector('[data-logs=size]').value, olderHref: (document.querySelector('[data-logs=older]') || { getAttribute: () => '' }).getAttribute('href') }));
		check(T('logs pager: 50 rows, First / Last always, Older but no Newer on the newest page, "rows X-Y of ~N in this day"'), p1.rows === 50 && p1.first && p1.last && p1.older && !p1.newer && /rows 1-50 of ~\d+ in this day/.test(p1.range) && p1.size === '50', JSON.stringify(p1));
		check(T('logs pager: the position is in the link (pos and dir), so the page can be shared'), /[?&]pos=\d+/.test(p1.olderHref) && /dir=back/.test(p1.olderHref), p1.olderHref);
		await page.click('[data-logs=older]');
		await page.waitForLoadState('load');
		const p2 = await page.evaluate(() => ({ rows: document.querySelectorAll('[data-logs=rows] > tr:not(.g-msgrow)').length, newer: !!document.querySelector('[data-logs=newer]'), url: location.search }));
		check(T('logs pager: Older shows the rest of the day (' + (total - 50) + ' rows) and a Newer link; the URL keeps the position'), p2.rows === total - 50 && p2.newer && /pos=\d+/.test(p2.url), JSON.stringify(p2));
		await page.click('[data-logs=newer]');
		await page.waitForLoadState('load');
		const p3 = await page.evaluate(() => ({ rows: document.querySelectorAll('[data-logs=rows] > tr:not(.g-msgrow)').length, newer: !!document.querySelector('[data-logs=newer]') }));
		check(T('logs pager: Newer returns to the newest rows (no Newer left)'), p3.rows > 0 && !p3.newer, JSON.stringify(p3));
		await page.goto(ROOT + '?r=logs&x=0&n=50&first=1');
		const pf = await page.evaluate(() => ({ rows: document.querySelectorAll('[data-logs=rows] > tr:not(.g-msgrow)').length, older: !!document.querySelector('[data-logs=older]'), newer: !!document.querySelector('[data-logs=newer]') }));
		check(T('logs pager: First of the day has no Older and a Newer link'), pf.rows === 50 && !pf.older && pf.newer, JSON.stringify(pf));
		await page.goto(ROOT + '?r=logs&x=0&n=100');
		check(T('logs pager: 100 rows per page shows ' + Math.min(100, total) + ' rows (' + total + ' requests in the day)'), total >= 66 && (await page.locator(ROWS).count()) === Math.min(100, total));
		const hhmm = await page.evaluate(() => { const d = new Date(Date.now() - 20 * 60 * 1000); const z = (n) => String(n).padStart(2, '0'); return z(d.getHours()) + ':' + z(d.getMinutes()); });
		await page.goto(ROOT + '?r=logs&x=0&n=50&t=' + encodeURIComponent(hhmm));
		const pj = await page.evaluate(() => ({ rows: document.querySelectorAll('[data-logs=rows] > tr:not(.g-msgrow)').length, older: !!document.querySelector('[data-logs=older]'), val: document.querySelector('[data-logs=jump]').value }));
		check(T('logs pager: jump to a time (' + hhmm + ') opens the page that starts there, with Older and Newer'), pj.rows > 0 && pj.rows <= 50 && pj.older && pj.val === hhmm, JSON.stringify(pj));
		const ymd = await page.evaluate(() => { const d = new Date(Date.now() - 86400000); const z = (n) => String(n).padStart(2, '0'); return d.getFullYear() + z(d.getMonth() + 1) + z(d.getDate()); });
		await page.goto(ROOT + '?r=logs&x=0&n=50&date=' + ymd);
		const gz = await page.evaluate(() => ({ rows: document.querySelectorAll('[data-logs=rows] > tr:not(.g-msgrow)').length, note: !!document.querySelector('[data-logs=gz]'), older: !!document.querySelector('[data-logs=older]'), file: (document.querySelector('.g-status-day bdi') || { textContent: '' }).textContent }));
		check(T('logs pager: a compressed day is readable (50 newest rows, a note that jumping is slower, Older)'), gz.rows === 50 && gz.note && gz.older && /\.jsonl\.gz$/.test(gz.file), JSON.stringify(gz));

		// ------------------------------------------------------------------------------------------------ operator labelling and User-Agent rules (administrator)
		await page.goto(ROOT + '?r=logs&x=0&n=100');
		const adm = await rowPanels(page);
		check(T('logs: the request details of the administrator have "Label as bot / human" for the address and the device and "Block / Challenge this User-Agent"'), adm.rows > 0 && adm.labelIp > 0 && adm.labelDev > 0 && adm.ua > 0 && adm.uaBlock > 0 && adm.uaChal > 0, JSON.stringify(adm));
		await openRow(page, adm.devKey);
		const one = await page.evaluate(() => { const d = document.getElementById('g-dw'); return { labels: d.querySelectorAll('[data-label-form] button[name=label]').length, block: d.querySelectorAll('a[data-ua-action=block]').length, chal: d.querySelectorAll('a[data-ua-action=challenge]').length, over: document.documentElement.scrollWidth - innerWidth }; });
		check(T('logs: ...and the panel opened from a row shows them (label buttons for both identities, the two User-Agent actions)'), one.labels >= 4 && one.block === 1 && one.chal === 1 && one.over <= 1, JSON.stringify(one));
		await page.goto(ROOT + '?r=live&minutes=60');
		await page.waitForSelector('#live-rows > *', { timeout: 8000 }).catch(() => {});
		let lvErr = '';
		await page.locator('#live-rows > *').first().click({ timeout: 10000 }).catch((e) => { lvErr = e.message.split('\n').slice(0, 14).join(' / '); });
		await page.waitForTimeout(300);
		const lvd = await page.evaluate(() => ({ labels: document.querySelectorAll('#live-drawer [data-label-form], [data-label-form]').length, ua: document.querySelectorAll('[data-ua-action=block]').length + document.querySelectorAll('[data-ua-action=challenge]').length }));
		check(T('live: the details drawer has the label buttons and the User-Agent actions'), lvd.labels > 0 && lvd.ua === 2, JSON.stringify(lvd) + ' ' + lvErr);
		// Identity: label, see it, remove it
		await page.goto(ROOT + '?r=identity&id=203.0.113.5');
		check(T('identity: no label yet, "Label as bot" and "Label as human" offered'), (await page.locator('#id-label').innerText()).includes('no label') && (await page.locator('#id-label button[value=bot]').count()) === 1 && (await page.locator('#id-label button[value=human]').count()) === 1);
		await Promise.all([page.waitForNavigation(), page.click('#id-label button[value=bot]')]);
		const lab1 = await page.locator('#id-label').innerText();
		check(T('identity: after "Label as bot" the label is shown (labelled: bot), with "Remove label" and "Label as human"'), /labelled: bot/.test(lab1) && (await page.locator('#id-label button[value=clear]').count()) === 1 && (await page.locator('#id-label button[value=human]').count()) === 1, lab1.slice(0, 120));
		await page.goto(ROOT + '?r=audit');
		check(T('the label change is in the audit trail, in words, with its event code behind the row'),
			/Visitor labelled/.test(await page.locator('main').innerText()) && (await page.locator('main [data-aud=event]').allTextContents()).includes('label_set'));
		await page.goto(ROOT + '?r=identity&id=203.0.113.5');
		await Promise.all([page.waitForNavigation(), page.click('#id-label button[value=clear]')]);
		check(T('identity: "Remove label" takes it out again'), /no label/.test(await page.locator('#id-label').innerText()));
		// a User-Agent rule: prefilled form, preview, refusals
		await page.goto(ROOT + '?r=logs&x=0&n=100');
		const curlHref = (await rowPanels(page)).curl;
		await page.goto(BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/' + curlHref.replace(/&amp;/g, '&'));
		const uf = await page.evaluate(() => ({ token: document.querySelector('textarea[name=ua_values]').value.trim(), mode: (document.querySelector('input[name=mode]:checked') || { value: '' }).value, action: (document.querySelector('input[name=action]:checked') || { value: '' }).value, type: document.querySelector('[name=ua_type]') ? document.querySelector('[name=ua_type]').value : '', flag: !!document.querySelector('input[name=ua_token]') }));
		check(T('UA rule: the form opens with the token "curl" from the User-Agent, "contains", action Block, mode Monitor'), uf.token === 'curl' && uf.mode === 'monitor' && uf.action === 'block' && uf.flag && (uf.type === '' || uf.type === 'contains'), JSON.stringify(uf));
		await Promise.all([page.waitForNavigation(), page.click('button[name=do][value=preview]')]);
		const upv = await page.evaluate(() => ({ n24: parseInt((document.querySelector('[data-ua=n24]') || { innerText: '-1' }).innerText.replace(/[^0-9]/g, ''), 10), n7: parseInt((document.querySelector('[data-ua=n7]') || { innerText: '-1' }).innerText.replace(/[^0-9]/g, ''), 10), top: (document.querySelector('[data-ua=top]') || { innerText: '' }).innerText }));
		check(T('UA rule: Preview shows the requests of the last 24 h and 7 d and the top User-Agents it would match (curl/8.4.0 here)'), upv.n24 > 0 && upv.n7 >= upv.n24 && /curl\/8\.4\.0/.test(upv.top), JSON.stringify(upv));
		await page.fill('textarea[name=ua_values]', 'Chrome');
		await Promise.all([page.waitForNavigation(), page.click('form.gp-red button[type=submit]:not([name])')]);
		check(T('UA rule: "Chrome" is refused with the reason, nothing saved'), /real browsers/.test(await page.locator('main').innerText()) || /carry/.test(await page.locator('main').innerText()));
		await page.fill('textarea[name=ua_values]', 'ab');
		await Promise.all([page.waitForNavigation(), page.click('form.gp-red button[type=submit]:not([name])')]);
		check(T('UA rule: a 2-character token is refused ("shorter than 4 characters")'), /shorter than 4/.test(await page.locator('main').innerText()));

		// ------------------------------------------------------------------------------------------------ the IP list editor
		await page.goto(ROOT + '?r=iplists&edit=hosting-ranges#ipl-editor');
		const ed = await page.evaluate(() => ({ text: document.querySelector('textarea[name=text]').value, modes: Array.prototype.map.call(document.querySelectorAll('input[name=edit_mode]'), (i) => i.value + (i.checked ? '*' : '')).join(','),
			preview: !!document.querySelector('[data-ipl=preview-btn]'), save: !!document.querySelector('button[name=do][value=save]'), force: (document.querySelector('[data-ipl=force]') || {}).closest ? document.querySelector('[data-ipl=force]').closest('label').innerText.trim() : '', confirm: !!document.querySelector('input[name=force_confirm]') }));
		// Replace all is preselected while the box holds the whole list (2026.11.51): a line deleted from the box is removed. With Add these
		// preselected (2026.11.42 to 2026.11.50) a deleted line stayed in the list.
		check(T('editor: the list\'s current entries are in the box, three modes with Replace all preselected, a Preview button and no direct Save'), /198\.51\.100\.0\/24/.test(ed.text) && /203\.0\.113\.0\/28/.test(ed.text) && ed.modes === 'add,replace*,remove' && ed.preview && !ed.save, JSON.stringify(ed));
		check(T('editor: the safety-caps checkbox is "Keep entries the safety caps would drop" with the typed confirmation field'), /Keep entries the safety caps would drop/.test(ed.force) && ed.confirm, ed.force);
		await page.fill('textarea[name=text]', '198.51.100.0/24\n203.0.113.0/28\n203.0.113.99\n');
		await Promise.all([page.waitForNavigation(), page.click('[data-ipl=preview-btn]')]);
		const pv = await page.evaluate(() => ({ counts: (document.querySelector('[data-ipl=diff-counts]') || { innerText: '' }).innerText, added: (document.querySelector('[data-ipl=diff-added]') || { innerText: '' }).innerText, confirm: !!document.querySelector('button[name=do][value=save]'), over: document.documentElement.scrollWidth - window.innerWidth }));
		check(T('editor: the preview says Added 1, Removed 0, Unchanged 2 and shows the new entry; nothing is saved yet; a Confirm button appears'), /Added: 1/.test(pv.counts) && /Removed: 0/.test(pv.counts) && /Unchanged: 2/.test(pv.counts) && /203\.0\.113\.99/.test(pv.added) && pv.confirm && pv.over <= 1, JSON.stringify(pv));
		await page.goto(ROOT + '?r=iplists&list=hosting-ranges#ipl-entries');
		const en = await page.evaluate(() => ({ add: !!document.querySelector('form[data-ipl=entry-add] input[name=entry]'), removes: document.querySelectorAll('button[name=do][value=entry_remove]').length, entries: document.querySelectorAll('#ipl-entries tbody tr').length }));
		check(T('entries panel: an "add one entry" box and a Remove button on every entry'), en.add && en.removes === 2 && en.entries === 2, JSON.stringify(en));
		await page.fill('form[data-ipl=entry-add] input[name=entry]', '203.0.113.200');
		await Promise.all([page.waitForNavigation(), page.click('button[name=do][value=entry_add]')]);
		check(T('entries panel: the added entry is listed'), (await page.locator('#ipl-entries tbody tr').count()) === 3 && /203\.0\.113\.200/.test(await page.locator('#ipl-entries').innerText()));
		await page.locator('#ipl-entries tr', { hasText: '203.0.113.200' }).locator('button[value=entry_remove]').click();
		await Promise.all([page.waitForNavigation(), page.click('#g-confirm[open] [data-yes]')]);
		check(T('entries panel: Remove takes the entry out again (after a confirmation)'), (await page.locator('#ipl-entries tbody tr').count()) === 2);
		if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + v.name + '-iplists.png', fullPage: false }); }
		for (const scheme of ['light', 'dark']) {
			await page.emulateMedia({ colorScheme: scheme });
			for (const p of ['logs&x=0', 'iplists&edit=hosting-ranges', 'dashboard', 'dashboard&view=details']) {
				await page.goto(ROOT + '?r=' + p);
				const o = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
				check(T(p.split('&')[0] + ' (' + scheme + '): no horizontal scroll'), o <= 1, 'overflow ' + o);
			}
		}
		await page.emulateMedia({ colorScheme: 'light' });
		if (!v.phone) {
			// ------------------------------------------------------------------------------------------------ 2026.11.49 (P0)
			// F-1: a Settings page opened before somebody else's save carries only what was changed on it.
			const pB = await ctx.newPage();
			const save = async (pg) => { await Promise.all([pg.waitForNavigation(), pg.click('.gp-savebar button[type=submit]')]); };
			await page.goto(ROOT + '?r=settings#set-analyzer');                           // page A, opened first
			await pB.goto(ROOT + '?r=settings#set-analyzer');
			const days0 = +(await pB.inputValue('#f-analyzer-report_days'));
			const top0 = +(await page.inputValue('#f-analyzer-report_top_n'));
			const days1 = days0 >= 80 ? days0 - 3 : days0 + 3, top1 = top0 >= 190 ? top0 - 5 : top0 + 5;
			await pB.fill('#f-analyzer-report_days', String(days1)); await save(pB);        // page B saves one field
			await page.fill('#f-analyzer-report_top_n', String(top1)); await save(page);   // page A (still showing the old value of it) saves another
			const msgA = await page.locator('main').innerText();
			await page.goto(ROOT + '?r=settings#set-analyzer');
			const after = { days: +(await page.inputValue('#f-analyzer-report_days')), top: +(await page.inputValue('#f-analyzer-report_top_n')) };
			check(T('Settings: a page opened before another save keeps that save (only the changed field is written) (F-1)'), /Settings saved/.test(msgA) && after.days === days1 && after.top === top1, JSON.stringify([after, days1, top1]));
			// ...and a field changed on both pages is refused by name, keeps the typed value, and is saved by Save again.
			await pB.goto(ROOT + '?r=settings#set-analyzer');
			const days2 = days1 + (days1 >= 80 ? -1 : 1), days3 = days1 + (days1 >= 80 ? -2 : 2);
			await pB.fill('#f-analyzer-report_days', String(days2)); await save(pB);
			await page.fill('#f-analyzer-report_days', String(days3)); await save(page);
			const cf = await page.evaluate(() => ({ main: document.querySelector('main').innerText, field: document.getElementById('f-analyzer-report_days').value,
				err: (document.querySelector('#f-analyzer-report_days') ? document.querySelector('#f-analyzer-report_days').closest('.gp-set').querySelector('.gp-error') : null) }));
			const errText = await page.evaluate(() => { const e = document.getElementById('f-analyzer-report_days').closest('.gp-set').querySelector('.gp-error'); return e ? e.innerText : ''; });
			check(T('Settings: a field changed here AND elsewhere is not saved; the message names it, the box keeps the typed value and shows the value in force (F-1)'),
				/changed elsewhere/.test(cf.main) && /analyzer\.report_days/.test(cf.main) && cf.field === String(days3) && new RegExp('Now in force: ' + days2).test(errText), JSON.stringify([cf.field, errText]));
			if (SHOTS) { await page.locator('#f-analyzer-report_days').scrollIntoViewIfNeeded(); await page.screenshot({ path: SHOTS + '/p0-settings-conflict.png' }); }
			await save(page);
			await page.goto(ROOT + '?r=settings#set-analyzer');
			check(T('Settings: Save again after the conflict uses the typed value (F-1)'), +(await page.inputValue('#f-analyzer-report_days')) === days3);
			await pB.close();
			// F-3: a "name: value, value" line that cannot be read refuses the field, with the line in the message and still in the box.
			await page.goto(ROOT + '?r=settings#set-bots');
			const suf0 = await page.inputValue('#f-bot_suffixes');
			await page.fill('#f-bot_suffixes', suf0 + '\nbingbot .search.msn.com');
			await save(page);
			const f3 = await page.evaluate(() => { const t = document.getElementById('f-bot_suffixes'); const e = t.closest('.gp-set').querySelector('.gp-error'); return { box: t.value, err: e ? e.innerText : '', main: document.querySelector('main').innerText }; });
			check(T('Settings: a line without its colon is refused with its line number and stays in the box; nothing is saved (F-3)'),
				/line \d+: bingbot \.search\.msn\.com/.test(f3.err) && /bingbot \.search\.msn\.com/.test(f3.box) && !/Settings saved/.test(f3.main), JSON.stringify(f3).slice(0, 300));
			if (SHOTS) { await page.locator('#f-bot_suffixes').scrollIntoViewIfNeeded(); await page.screenshot({ path: SHOTS + '/p0-settings-bad-line.png' }); }
			await page.goto(ROOT + '?r=settings&reload=1#set-bots');   // a new URL: the same one with another hash would not load the page again
			check(T('Settings: ...and the saved value is unchanged (F-3)'), (await page.inputValue('#f-bot_suffixes')) === suf0);
			// 2026.12.14: known_bots took 20 entries, so the shipped list plus the eight AI crawlers of bot_ranges (21, the step the
			// 2026.12.10 upgrade notes ask for) was refused with "Too many entries.". Now 64; the 65th is refused with the limit in the message.
			const ship = JSON.parse(require('child_process').execFileSync('php', ['-r',
				'define("GV_BOOT", 1); $c = require $argv[1]; echo json_encode(array_values(array_unique(array_merge($c["known_bots"], array_keys($c["bot_ranges"])))));',
				require('path').join(__dirname, '..', 'guard', 'config.php')]).toString());
			const fill = (n) => { const o = ship.slice(); for (let i = 0; o.length < n; i++) { o.push('testcrawler' + String(i).padStart(2, '0')); } return o; };
			const kbState = () => page.evaluate(() => { const t = document.getElementById('f-known_bots'); const e = t.closest('.gp-set').querySelector('.gp-error');
				return { box: t.value.split('\n').filter((l) => l.trim() !== ''), err: e ? e.innerText : '', main: document.querySelector('main').innerText,
					meta: t.closest('.gp-set').querySelector('.gp-set-meta').innerText }; });
			await page.goto(ROOT + '?r=settings&kb=0#set-bots');
			const kb0 = await page.inputValue('#f-known_bots');
			const kbMeta = (await kbState()).meta;
			await page.fill('#f-known_bots', ship.join('\n'));
			await save(page);
			const kbMsg = await page.locator('main').innerText();
			await page.goto(ROOT + '?r=settings&kb=1#set-bots');
			const kbA = await kbState();
			check(T('Settings -> Bots and verification: known_bots = the shipped list + the AI crawlers (' + ship.length + ' names) saves and reads back (2026.12.14)'),
				ship.length > 20 && /Settings saved/.test(kbMsg) && kbA.err === '' && JSON.stringify(kbA.box) === JSON.stringify(ship) && /at most 64/.test(kbMeta), JSON.stringify([kbA.box.length, kbA.err, kbMeta]));
			await page.fill('#f-known_bots', fill(64).join('\n'));
			await save(page);
			// 2026.12.40: nothing verifies the made-up names, so the first Save asks and keeps the box; the second one saves.
			const kbAsk = await kbState();
			check(T('Settings: known_bots nothing verifies are named before they are saved, and the box keeps them (2026.12.40)'), /^Not saved yet: nothing would verify testcrawler00/.test(kbAsk.err) && kbAsk.box.length === 64 && !/Settings saved/.test(kbAsk.main), JSON.stringify([kbAsk.err, kbAsk.box.length]));
			await save(page);
			const kb64msg = await page.locator('main').innerText();
			await page.goto(ROOT + '?r=settings&kb=2#set-bots');
			const kb64 = await kbState();
			check(T('Settings: known_bots with 64 entries saves (2026.12.14)'), /Settings saved/.test(kb64msg) && kb64.err === '' && JSON.stringify(kb64.box) === JSON.stringify(fill(64)), JSON.stringify([kb64.box.length, kb64.err]));
			await page.fill('#f-known_bots', fill(65).join('\n'));
			await save(page);
			const kb65 = await kbState();
			if (SHOTS) { await page.locator('#f-known_bots').scrollIntoViewIfNeeded(); await page.screenshot({ path: SHOTS + '/settings-known-bots-65.png' }); }
			check(T('Settings: known_bots with 65 entries is refused with "Too many entries (max 64).", the box keeps all 65, nothing is saved (2026.12.14)'),
				kb65.err === 'Too many entries (max 64).' && kb65.box.length === 65 && !/Settings saved/.test(kb65.main), JSON.stringify([kb65.err, kb65.box.length]));
			await page.goto(ROOT + '?r=settings&kb=3#set-bots');
			check(T('Settings: ...and the 64 saved before are still in force (2026.12.14)'), JSON.stringify((await kbState()).box) === JSON.stringify(fill(64)));
			await page.fill('#f-known_bots', kb0);                                    // back to the value of the server (it leaves the settings file)
			await save(page);
			await page.goto(ROOT + '?r=settings&kb=4#set-bots');
			check(T('Settings: known_bots is back to the value it had'), (await page.inputValue('#f-known_bots')) === kb0);
			// F-4: a list refused for its name keeps the pasted entries.
			await page.goto(ROOT + '?r=iplists&new=1&type=block#ipl-editor');
			await page.fill('#ipl-editor input[name=name]', '');
			await page.fill('#ipl-editor textarea[name=text]', '198.18.0.0/24\n198.18.1.5\n');
			await Promise.all([page.waitForNavigation(), page.click('#ipl-editor button[name=do][value=save]')]);   // a new list has Save, no preview
			const f4 = await page.evaluate(() => ({ box: (document.querySelector('#ipl-editor textarea[name=text]') || { value: '' }).value, main: document.querySelector('main').innerText }));
			check(T('IP lists: a new list refused for an empty name keeps the pasted entries in the box (F-4)'), /not saved|check the fields/i.test(f4.main) && /198\.18\.0\.0\/24/.test(f4.box) && /198\.18\.1\.5/.test(f4.box), JSON.stringify(f4.box));
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/p0-iplists-kept.png' }); }
			// FL-1 / FL-2: Export CSV and Share link reproduce the page on screen (size, position, jump, exclusions).
			// The Page column shows a readable path; the raw request (as logged and exported) is the cell's title: method, then path and query.
			const pathsOnPage = () => page.evaluate((sel) => Array.from(document.querySelectorAll(sel)).map((tr) => { const t = tr.children[5].getAttribute('title'); return t.slice(t.indexOf(' ') + 1).split('?')[0]; }).sort(), ROWS);
			const csvPaths = async (href) => {
				const res = await page.request.get(new URL(href, ROOT).toString());
				const lines = (await res.text()).replace(/^\uFEFF/, '').split(/\r?\n/).filter((l) => l !== '');
				const head = lines[0].split(','); const pi = head.indexOf('p');
				return lines.slice(1).map((l) => l.split(',')[pi].replace(/^"|"$/g, '')).sort();
			};
			const cases = ['logs&x=0&n=100', 'logs&x=0&first=1', 'logs&x=0&n=50'];
			await page.goto(ROOT + '?r=logs&x=0&n=50');
			const tJump = ((await page.locator(ROWS + ' time').nth(20).textContent()) || '').trim().slice(0, 5);
			if (/^\d\d:\d\d$/.test(tJump)) { cases.push('logs&x=0&t=' + tJump); }
			for (const c of cases) {
				await page.goto(ROOT + '?r=' + c);
				const onPage = await pathsOnPage();
				const exp = await page.getAttribute('[data-logs=export]', 'href'), share = await page.getAttribute('[data-logs=share]', 'href');
				const inCsv = await csvPaths(exp);
				check(T('Request log ' + c.replace('logs&', '') + ': Export CSV has exactly the ' + onPage.length + ' rows on screen (FL-1)'), onPage.length > 0 && JSON.stringify(inCsv) === JSON.stringify(onPage), onPage.length + ' on screen, ' + inCsv.length + ' in the CSV');
				await page.goto(new URL(share, ROOT).toString());
				check(T('Request log ' + c.replace('logs&', '') + ': the Share link opens the same rows (FL-2)'), JSON.stringify(await pathsOnPage()) === JSON.stringify(onPage) && share === exp.replace(/&export=csv/, ''), share);
			}
			await page.goto(ROOT + '?r=logs&x=0&n=50');
			const olderHref = await page.getAttribute('[data-logs=older]', 'href');
			if (olderHref) {
				await page.goto(new URL(olderHref, ROOT).toString());
				const onPage = await pathsOnPage();
				check(T('Request log, an older page: Export CSV has that page, not the newest (FL-1)'), JSON.stringify(await csvPaths(await page.getAttribute('[data-logs=export]', 'href'))) === JSON.stringify(onPage), String(onPage.length));
			}
		}
		// ------------------------------------------------------------------------------------------------ 2026.11.50 (P1)
		if (v.phone) {
			// RA-6: Tab through the Settings form on a phone: the focused control is never hidden behind the sticky Save bar or the fixed
			// header (WCAG 2.4.11). 2026.12.22: a phone has a bottom bar again; a focused control must not be behind it either.
			await page.goto(ROOT + '?r=settings#set-analyzer');
			await page.focus('[data-tabs=set] > [data-tabselect]');
			const hiddenStops = [];
			for (let i = 0; i < 40; i++) {
				await page.keyboard.press('Tab');
				const f = await page.evaluate(() => {
					const e = document.activeElement; if (!e || e === document.body || !e.closest('main')) { return null; }
					const r = e.getBoundingClientRect(), nav = document.querySelector('.g-bnav'), bar = document.querySelector('.gp-savebar');
					const navTop = nav && getComputedStyle(nav).display !== 'none' ? nav.getBoundingClientRect().top : window.innerHeight;
					const inBar = bar && bar.contains(e); const barTop = bar && !inBar ? bar.getBoundingClientRect().top : navTop;
					const topbar = document.querySelector('.g-top'); const tb = topbar ? topbar.getBoundingClientRect().bottom : 0;
					return { n: e.name || e.id || e.tagName, hidden: r.top >= Math.min(navTop, barTop) - 1 || r.bottom <= tb + 1 };
				});
				if (f && f.hidden) { hiddenStops.push(f.n); }
			}
			check(T('Settings, 40 Tab stops on a phone: no focused control is hidden behind the Save bar or the fixed header (RA-6)'), hiddenStops.length === 0, hiddenStops.join(', '));
		} else {
			// RA-7: the skip link is the first Tab stop and moves focus to the content
			await page.goto(ROOT + '?r=dashboard');
			await page.keyboard.press('Tab');
			const skip = await page.evaluate(() => { const e = document.activeElement; const r = e.getBoundingClientRect(); return { cls: e.className, href: e.getAttribute('href'), visible: r.top >= 0 && r.height > 0 }; });
			await page.keyboard.press('Enter');
			const afterSkip = await page.evaluate(() => (document.activeElement || {}).id || '');
			check(T('the first Tab stop is "Skip to content", visible while focused, and it moves focus to the main content (RA-7)'), /gp-skip/.test(skip.cls) && skip.href === '#main' && skip.visible && afterSkip === 'main', JSON.stringify([skip, afterSkip]));
			// NAV-1: on #set-paths the never-check section is the selected one, and the sidebar stays on Settings
			await page.goto(ROOT + '?r=settings#set-paths');
			const n1 = await page.evaluate(() => ({ tab: (document.querySelector('[data-tabs=set] [role=tab][aria-selected=true]') || { getAttribute: () => '' }).getAttribute('data-tab'),
				side: (document.querySelector('#gp-sidebar [aria-current=page]') || { getAttribute: () => '' }).getAttribute('data-nav') }));
			check(T('Settings opens the never-check section on #set-paths, with Settings marked in the sidebar (NAV-1)'), n1.tab === 'paths' && n1.side === 'settings', JSON.stringify(n1));
			// NAV-2: a link to a field inside a closed section opens that section and shows the field
			await page.goto(ROOT + '?r=settings&nav2=1#f-challenge-observe_tokens');
			await page.waitForTimeout(200);
			const n3 = await page.evaluate(() => { const e = document.getElementById('f-challenge-observe_tokens'); const r = e.getBoundingClientRect();
				return { tab: document.querySelector('[data-tabs=set] > .gp-tablist > [aria-selected=true]').getAttribute('data-tab'), shown: !!e.offsetParent, inView: r.top >= 0 && r.bottom <= window.innerHeight }; });
			check(T('a link to a field in a closed Settings section opens that section and scrolls the field into view (NAV-2)'), n3.tab === 'tokens' && n3.shown && n3.inView, JSON.stringify(n3));
			// NAV-11: an unknown page is a 404 inside the layout
			const r404 = await page.goto(ROOT + '?r=no-such-page');
			// The 404 page is the panel's error page: no sidebar, the code, a Dashboard button and links to the pages this role may open.
			const p404 = await page.evaluate(() => ({ h1: (document.querySelector('main h1') || {}).innerText, menu: !!document.querySelector('.g-side'), btn: !!document.querySelector('main a.g-btn.g-p[href="index.php?r=dashboard"]'),
				links: document.querySelectorAll('main [data-error-link]').length, code: (document.querySelector('.g-err-status') || {}).textContent }));
			check(T('an unknown page answers 404 with the panel error page "Page not found", a way back to the dashboard and links to other pages (NAV-11)'), r404 && r404.status() === 404 && p404.h1 === 'Page not found' && !p404.menu && p404.btn && p404.links >= 3 && /404/.test(p404.code || ''), JSON.stringify([r404 && r404.status(), p404]));
			// F-2: the guard secret is the placeholder here, so the three enforce switches are disabled with the reason next to them
			await page.goto(ROOT + '?r=settings#set-enforce');
			const f2 = await page.evaluate(() => ({ note: !!document.querySelector('[data-panel=enforce] [data-set=secret-unset]'),
				dis: ['f-enforce-block', 'f-enforce-challenge', 'f-enforce-ratelimit'].map((id) => document.getElementById(id).disabled), other: document.getElementById('f-challenge-gate_post').disabled }));
			check(T('Settings with the placeholder secret: a note on Protection, and Block / Browser check / Rate limit disabled, other switches not (F-2)'), f2.note && f2.dis.every(Boolean) && !f2.other, JSON.stringify(f2));
			// Field source and Reset next to the field: save one value, it says "Set in the panel" with Reset; Reset puts it back to the file
			await page.goto(ROOT + '?r=settings#set-analyzer');
			const src = async (id) => page.evaluate((i) => { const b = document.getElementById(i).closest('.gp-set').querySelector('[data-src]'); return b ? b.getAttribute('data-src') : ''; }, id);
			const fileCount = await page.locator('[data-src=file]').count();
			const before = await src('f-analyzer-snapshot_days');
			const sdv = await page.inputValue('#f-analyzer-snapshot_days');
			await page.fill('#f-analyzer-snapshot_days', String(Number(sdv) === 2 ? 3 : 2));
			await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
			await page.goto(ROOT + '?r=settings&src=1#set-analyzer');
			const afterSave = await src('f-analyzer-snapshot_days');
			const resetBtn = page.locator('[data-reset="analyzer.snapshot_days"]');
			const resetName = await resetBtn.getAttribute('aria-label');
			await resetBtn.click(); // it asks first (SET-21)
			await Promise.all([page.waitForNavigation(), page.click('#g-confirm[open] [data-yes]')]);
			await page.goto(ROOT + '?r=settings&src=2#set-analyzer');
			const afterReset = await src('f-analyzer-snapshot_days');
			check(T('Settings: every field says where its value comes from; a saved one says "Set in the panel" with Reset next to it, and Reset returns it to the config file'),
				fileCount > 50 && before === 'file' && afterSave === 'panel' && /Reset .* to the config file value/.test(resetName || '') && afterReset === 'file' && (await page.inputValue('#f-analyzer-snapshot_days')) === sdv,
				JSON.stringify([fileCount, before, afterSave, resetName, afterReset]));
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/p1-settings-desktop.png' }); }
		}
		// ------------------------------------------------------------------------------------------------ 2026.11.51 (P2, forms)
		if (!v.phone) {
			const mainText = () => page.evaluate(() => document.querySelector('main').innerText);
			// F-13: a form is locked while it is sent: a double click sends ONE request and the button is disabled and busy meanwhile.
			// F-10: a malformed identity is refused with a message that says why, and the typed value stays in the box.
			await page.goto(ROOT + '?r=overrides');
			let posts = 0;
			await page.route('**/index.php?r=overrides', async (route) => { if (route.request().method() === 'POST') { posts++; await new Promise((r) => setTimeout(r, 900)); } await route.continue(); });
			await page.fill('main form input[name=identity]', 'not an identity!');
			// In the page, not with page.click (which waits for the navigation to commit): press, look 60 ms later, then press again and
			// submit again without the button. The POST is held 900 ms, so all of this happens while the first one is on its way.
			const nav = page.waitForNavigation();
			const busy = await page.evaluate(() => new Promise((done) => {
				const b = document.querySelector('main form button[name=override][value=allow]'); const f = b.form;
				b.click();
				setTimeout(() => { const st = { dis: b.disabled, cls: b.classList.contains('gp-btn-busy'), aria: f.getAttribute('aria-busy') }; b.click(); f.requestSubmit(); done(st); }, 60);
			}));
			await nav;
			await page.waitForLoadState('load');
			await page.unroute('**/index.php?r=overrides');
			check(T('a form being sent is locked: its button is disabled and busy, and a second click sends nothing (F-13)'), posts === 1 && busy.dis && busy.cls && busy.aria === 'true', JSON.stringify([posts, busy]));
			const f10 = await page.evaluate(() => ({ val: document.querySelector('main form input[name=identity]').value, msg: (document.getElementById('msg-override-add') || document.querySelector('main')).innerText }));
			check(T('Temporary decisions: a malformed identity is refused with the reason, and the typed value stays in the box (F-10)'), f10.val === 'not an identity!' && /not an IP address or a device id/.test(f10.msg), JSON.stringify(f10));
			// F-6: a refused new user keeps the typed name and the chosen role (the password is never sent back).
			await page.goto(ROOT + '?r=users');
			await page.fill('#users-create input[name=username]', 'layout-op');
			await page.selectOption('#users-create select[name=role]', 'demo');
			await page.fill('#users-create input[name=password]', 'a-long-enough-password-1');
			await Promise.all([page.waitForNavigation(), page.click('#users-create button[name=do][value=create]')]);
			const f6 = await page.evaluate(() => ({ u: document.querySelector('#users-create input[name=username]').value, r: document.querySelector('#users-create select[name=role]').value, p: document.querySelector('#users-create input[name=password]').value, main: document.querySelector('main').innerText }));
			check(T('Users: a refused new user keeps the typed name and the chosen role, not the password (F-6)'), f6.u === 'layout-op' && f6.r === 'demo' && f6.p === '' && /already exists/.test(f6.main), JSON.stringify([f6.u, f6.r, f6.p]));
			// F-9: the What-if actions are post-redirect-get: after one, the page is a GET with run=1 and the same values, so a reload sends nothing.
			await page.goto(ROOT + '?r=replay&run=1');
			if (await page.locator('main form button[name=action][value=full]').count()) {
				const resp = await Promise.all([page.waitForNavigation(), page.click('main form button[name=action][value=full]')]);
				const u = new URL(page.url());
				const reqm = resp[0] ? resp[0].request().method() : '';
				check(T('What-if: after "Run on all days" the page is a GET with run=1 and the values in the URL, with the message next to the buttons (F-9)'),
					reqm === 'GET' && u.searchParams.get('run') === '1' && u.searchParams.has('hard_block_score') && u.hash === '#msg-replay-actions' && /Job|Jobs/.test(await mainText()), JSON.stringify([reqm, page.url()]));
			} else {
				check(T('What-if: the result page has the action buttons (F-9)'), false, 'no "full" button on ?r=replay&run=1');
			}
			// F-12: a changed form warns before leaving; a saved one does not.
			await page.goto(ROOT + '?r=settings#set-analyzer');
			const sd = await page.inputValue('#f-analyzer-snapshot_days');
			await page.fill('#f-analyzer-snapshot_days', String(Number(sd) === 4 ? 5 : 4));
			let warned = 0; const onD = (d) => { if (d.type() === 'beforeunload') { warned++; } d.dismiss().catch(() => {}); };
			page.on('dialog', onD);
			await page.goto(ROOT + '?r=dashboard').catch(() => {});
			await page.waitForTimeout(300);
			const stayed = /r=settings/.test(page.url());
			page.off('dialog', onD);
			check(T('Settings: leaving with a changed field asks first, and staying keeps the change (F-12)'), warned === 1 && stayed, JSON.stringify([warned, page.url()]));
			// F-15 / F-16: an emptied number is refused next to the field, with ONE summary at the top that links to it, and focus on it.
			await page.fill('#f-analyzer-snapshot_days', '');
			await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
			const f15 = await page.evaluate(() => { const s = document.querySelector('[data-error-summary]'); const f = document.getElementById('f-analyzer-snapshot_days'); const e = f.closest('.gp-set').querySelector('.gp-error');
				return { sum: !!s, focus: document.activeElement === s, links: s ? Array.prototype.map.call(s.querySelectorAll('a'), (a) => a.getAttribute('href')) : [], banners: document.querySelectorAll('main .gp-flash-error').length, err: e ? e.innerText : '' }; });
			check(T('Settings: an emptied number is refused next to the field, with one summary at the top that has focus and links to it (F-15, F-16)'),
				f15.sum && f15.focus && f15.links.indexOf('#f-analyzer-snapshot_days') >= 0 && f15.banners === 1 && /Enter a number/.test(f15.err), JSON.stringify(f15));
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/p2-settings-error-summary.png' }); }
			// F-11 / F-14: a value saved equal to the config file is not kept in the panel file ("From the config file"); Reset says what it did.
			await page.goto(ROOT + '?r=settings&p2=1#set-analyzer');
			await page.fill('#f-analyzer-snapshot_days', String(Number(sd) === 4 ? 5 : 4));
			warned = 0; page.on('dialog', onD);
			await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
			page.off('dialog', onD);
			const noWarnOnSave = warned === 0;
			await page.goto(ROOT + '?r=settings&p2=2#set-analyzer');
			const rb = page.locator('[data-reset="analyzer.snapshot_days"]');
			await rb.click(); // it asks first (SET-21)
			await Promise.all([page.waitForNavigation(), page.click('#g-confirm[open] [data-yes]')]);
			const f11 = await mainText();
			check(T('Settings: Save does not ask before leaving, and Reset says which setting now follows the config file (F-12, F-11)'), noWarnOnSave && /Snapshot.*now follows the config file again|now follows the config file again/.test(f11), String(warned));
			await page.goto(ROOT + '?r=settings&p2=3#set-analyzer');
			await page.fill('#f-analyzer-snapshot_days', String(Number(sd) === 4 ? 5 : 4));
			await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
			await page.goto(ROOT + '?r=settings&p2=4#set-analyzer');
			await page.fill('#f-analyzer-snapshot_days', sd);
			await Promise.all([page.waitForNavigation(), page.click('.gp-savebar button[type=submit]')]);
			await page.goto(ROOT + '?r=settings&p2=5#set-analyzer');
			const f14 = await page.evaluate(() => { const b = document.getElementById('f-analyzer-snapshot_days').closest('.gp-set').querySelector('[data-src]'); return b ? b.getAttribute('data-src') : ''; });
			check(T('Settings: a value saved back to the config file value is dropped from the panel file and shows "From the config file" (F-14, D3)'), f14 === 'file', f14);
			// F-5 (D4): Replace all with an empty box empties the list, only after the preview that says in red how many entries go.
			await page.goto(ROOT + '?r=iplists&new=1&type=block#ipl-editor');
			await page.fill('#ipl-editor input[name=name]', 'P2 empty me');
			await page.fill('#ipl-editor textarea[name=text]', '198.18.7.1  # expires=2099-11-30\n198.18.7.2\n198.18.7.3  # customer A, ticket 4711\n');
			await Promise.all([page.waitForNavigation(), page.click('#ipl-editor button[name=do][value=save]')]);
			await page.goto(ROOT + '?r=iplists');
			const editHref = await page.evaluate(() => { const row = Array.prototype.find.call(document.querySelectorAll('main tr, main .gp-row'), (r) => /P2 empty me/.test(r.innerText)); const a = row && row.querySelector('a[href*="edit="]'); return a ? a.getAttribute('href') : ''; });
			if (editHref) {
				// A line deleted from the prefilled box is removed from the list (Replace all is preselected; it used to be Add these,
				// where the deleted line silently stayed).
				// Round trip: open Edit, change nothing, Preview, Confirm: the expiry and the comment are back in the box exactly as typed.
				const rtText = '198.18.7.1  # expires=2099-11-30\n198.18.7.2\n198.18.7.3  # customer A, ticket 4711\n';
				await page.goto(new URL(editHref, ROOT).toString());
				const rtBox0 = await page.inputValue('#ipl-editor textarea[name=text]');
				await Promise.all([page.waitForNavigation(), page.click('[data-ipl=preview-btn]')]);
				const rtPv = (await page.evaluate(() => (document.querySelector('[data-ipl=diff-counts]') || { innerText: '' }).innerText)).replace(/\s+/g, ' ');
				await Promise.all([page.waitForNavigation(), page.click('#ipl-editor button[name=do][value=save]')]);
				await page.goto(new URL(editHref, ROOT).toString());
				const rtBox1 = await page.inputValue('#ipl-editor textarea[name=text]');
				check(T('IP lists: Edit, no change, Preview, Confirm keeps "# expires=" and a per-entry comment exactly as typed (Added 0, Removed 0)'),
					rtBox0 === rtText && rtBox1 === rtText && /Added: 0/.test(rtPv) && /Removed: 0/.test(rtPv), JSON.stringify([rtBox0, rtPv, rtBox1]));
				await page.goto(new URL(editHref, ROOT).toString());
				const mode0 = await page.evaluate(() => (document.querySelector('#ipl-editor input[name=edit_mode]:checked') || {}).value);
				await page.fill('#ipl-editor textarea[name=text]', (await page.inputValue('#ipl-editor textarea[name=text]')).replace('198.18.7.2\n', ''));
				await Promise.all([page.waitForNavigation(), page.click('[data-ipl=preview-btn]')]);
				const del = (await page.evaluate(() => (document.querySelector('[data-ipl=diff-counts]') || { innerText: '' }).innerText)).replace(/\s+/g, ' ');
				await Promise.all([page.waitForNavigation(), page.click('#ipl-editor button[name=do][value=save]')]);
				await page.goto(new URL(editHref, ROOT).toString());
				const afterDel = await page.inputValue('#ipl-editor textarea[name=text]');
				check(T('IP lists: the editor opens in Replace all, and a line deleted from the box is removed after the preview (Removed: 1) and Confirm; the other lines keep their expiry and comment'),
					mode0 === 'replace' && /Removed: 1/.test(del) && afterDel === '198.18.7.1  # expires=2099-11-30\n198.18.7.3  # customer A, ticket 4711\n', JSON.stringify([mode0, del, afterDel]));
				await page.fill('#ipl-editor textarea[name=text]', '');
				await Promise.all([page.waitForNavigation(), page.click('[data-ipl=preview-btn]')]);
				const red = await page.evaluate(() => { const e = document.querySelector('[data-ipl=remove-all]'); return e ? { t: e.innerText, c: getComputedStyle(e).color } : null; });
				if (SHOTS) { await page.screenshot({ path: SHOTS + '/p2-iplists-remove-all.png' }); }
				await Promise.all([page.waitForNavigation(), page.click('#ipl-editor button[name=do][value=save]')]);
				await page.goto(new URL(editHref, ROOT).toString());
				const left = await page.inputValue('#ipl-editor textarea[name=text]');
				check(T('IP lists: Replace all with an empty box shows "Removes all 2 entries" in red, and Confirm empties the list (F-5, D4)'), !!red && /Removes all 2 entries/.test(red.t) && left.trim() === '', JSON.stringify([red, left]));
			} else {
				check(T('IP lists: the new test list is listed with an Edit link (F-5)'), false, 'no edit link for "P2 empty me"');
			}
			// UX-2: an operator opens the rules and lists read-only, without "New" buttons.
			if (OPUSER && OPPASS) {
				const octx = await browser.newContext({ viewport: { width: v.width, height: v.height }, deviceScaleFactor: 1 });
				const op = await octx.newPage();
				op.on('pageerror', (e) => problems.push('pageerror (operator): ' + e.message));
				await op.goto(ROOT + '?r=login');
				await op.fill('input[name=username]', OPUSER);
				await op.fill('input[name=password]', OPPASS);
				await Promise.all([op.waitForNavigation(), op.click('form button[type=submit]')]);
				await op.goto(ROOT + '?r=rules');
				const ru = await op.evaluate(() => ({ newRule: !!document.querySelector('main a[href*="r=rules&new=1"]'), edit: Array.prototype.some.call(document.querySelectorAll('main a'), (a) => a.innerText.trim() === 'Edit') }));
				const viewHref = await op.evaluate(() => { const a = Array.prototype.find.call(document.querySelectorAll('main a[href*="r=rules&edit="]'), () => true); return a ? a.getAttribute('href') : ''; });
				let ro = null;
				if (viewHref) { await op.goto(new URL(viewHref, ROOT).toString()); ro = await op.evaluate(() => ({ note: !!document.querySelector('[data-readonly-note]'), save: !!document.querySelector('main form[data-gp-form] button[type=submit]') })); }
				await op.goto(ROOT + '?r=iplists');
				const il = await op.evaluate(() => ({ newBtn: document.querySelectorAll('main a[href*="new=1"]').length }));
				check(T('as an operator, Rules and IP lists have no "New" buttons, rows say View, and the editor is read-only with a note (UX-2)'),
					!ru.newRule && !ru.edit && (!viewHref || (ro && ro.note && !ro.save)) && il.newBtn === 0, JSON.stringify([ru, viewHref, ro, il]));
				if (SHOTS && viewHref) { await op.goto(new URL(viewHref, ROOT).toString()); await op.screenshot({ path: SHOTS + '/p2-rules-readonly.png' }); }
				await octx.close();
			}
		}

		// ------------------------------------------------------------------------------------------------ P3: the filter bar
		{ // its own block: the names below do not clash with the checks above
		// 2026.12.22: the filters are a panel inside the list, opened by the toolbar's Filters button (a <details> without JavaScript).
		await page.goto(ROOT + '?r=logs');
		const fb = await page.evaluate(() => {
			const vis = (e) => !!e && e.checkVisibility() && e.getClientRects().length > 0;
			const row = Array.from(document.querySelectorAll('[data-logs=rows] > tr, a.g-prow')).find(vis);
			return { bar: Math.round(document.querySelector('.g-tools').getBoundingClientRect().height), open: document.getElementById('tr-filters').open,
				button: vis(document.querySelector('[data-tr="filters-open"]')), fields: vis(document.getElementById('flt-act')), exp: vis(document.querySelector('[data-logs="export"]')),
				rowTop: row ? Math.round(row.getBoundingClientRect().top + window.scrollY) : -1 };
		});
		check(T('P3 TB-3 / UX-11: the filters are folded behind one "Filters" button, Export stays on the page, the toolbar is short and the rows start high (the form was 1,711 px tall on a phone; the first row at y≈860 on a desktop)'),
			fb.button && !fb.open && !fb.fields && fb.exp && fb.bar < 260 && fb.rowTop > 0 && fb.rowTop < (v.phone ? v.height : 760), JSON.stringify(fb));
		await page.click('[data-tr="filters-open"]');
		const inView = () => page.evaluate(() => { const nav = document.querySelector('.g-bnav'); const bottom = nav && getComputedStyle(nav).display !== 'none' ? nav.getBoundingClientRect().top : window.innerHeight;
			const one = (s) => { const r = document.querySelector(s).getBoundingClientRect(); return r.height > 0 && r.top >= 0 && r.bottom <= bottom + 1; };
			return { apply: one('#tr-filters [data-fbar-apply]'), clear: one('#tr-filters [data-fbar-clear]') }; });
		const dr = await page.evaluate(() => ({ open: document.getElementById('tr-filters').open, exp: document.querySelector('[data-tr="filters-open"]').getAttribute('aria-expanded'),
			share: document.querySelector('#tr-filters [data-logs="share"]').getClientRects().length > 0, over: document.documentElement.scrollWidth - innerWidth }));
		if (v.phone) {
			// scrolled to the first field and to the middle of the long form: Apply and Clear stay on screen
			await page.locator('#flt-act').scrollIntoViewIfNeeded();
			const a1 = await inView();
			await page.evaluate(() => { const f = document.getElementById('fbar-logs'); window.scrollTo(0, f.getBoundingClientRect().top + window.scrollY + f.offsetHeight / 3); });
			const a2 = await inView();
			check(T('P3 TB-3 / UX-11: Apply and Clear stay on screen in the long phone form'), a1.apply && a1.clear && a2.apply && a2.clear, JSON.stringify([a1, a2]));
		}
		check(T('P3: the Filters button opens the panel (aria-expanded), with the Share link, without sideways scroll'), dr.open && dr.exp === 'true' && dr.share && dr.over <= 1, JSON.stringify(dr));
		if (SHOTS) { await page.screenshot({ path: SHOTS + '/p3-logs-filters-' + v.name + '.png' }); }
		await page.focus('#flt-act');
		await page.keyboard.press('Escape');
		const esc = await page.evaluate(() => ({ open: document.getElementById('tr-filters').open, focus: document.activeElement && document.activeElement.matches('[data-tr="filters-open"]') }));
		check(T('P3: Esc closes the panel and gives the focus back to "Filters"'), !esc.open && esc.focus, JSON.stringify(esc));
		await page.click('[data-tr="filters-open"]');
		await page.selectOption('#flt-act', 'challenge');
		await Promise.all([page.waitForNavigation(), page.click('#tr-filters [data-fbar-apply]')]);
		const ap = await page.evaluate(() => ({ url: location.search, chip: !!document.querySelector('.gp-chip[data-chip="act"]'), n: (document.querySelector('[data-fbar="n"]') || {}).textContent, open: document.getElementById('tr-filters').open }));
		check(T('P3: Apply in the panel filters (act=challenge in the URL), the chip shows, the button counts 1, the panel is closed'), /act=challenge/.test(ap.url) && ap.chip && ap.n === '1' && !ap.open, JSON.stringify(ap));
		await page.goto(ROOT + '?r=logs&act=ALLOW&esc_min=10&sc_max=90');
		const ch = await page.evaluate(() => ({ chips: Array.prototype.map.call(document.querySelectorAll('.gp-chip'), (c) => c.getAttribute('data-chip') + ':' + c.textContent.replace(/\s+/g, ' ').trim()),
			clear: (document.querySelector('[data-fbar-clear]') || {}).getAttribute ? document.querySelector('[data-fbar-clear]').getAttribute('href') : null,
			esc: (document.querySelector('#tr-filters input[name=esc_min]') || {}).value, sc: (document.querySelector('#tr-filters input[name=sc_max]') || {}).value }));
		check(T('P3 FL-3 / FL-11: chips for act (in small letters: ALLOW reads allow), the effective score ≥ 10 and the base score ≤ 90, and Clear all; the panel holds the ranges'),
			ch.chips.length === 3 && /^act:Action is allow/.test(ch.chips[0]) && /esc_min:.*≥ 10/.test(ch.chips[1]) && /sc_max:.*≤ 90/.test(ch.chips[2]) && ch.clear === 'index.php?r=logs' && ch.esc === '10' && ch.sc === '90', JSON.stringify(ch));
		await Promise.all([page.waitForNavigation(), page.click('.gp-chip[data-chip="esc_min"] .gp-chip-x')]);
		const rm = await page.evaluate(() => location.search);
		check(T('P3: removing one chip keeps the others'), !/esc_min/.test(rm) && /act=allow/.test(rm) && /sc_max=90/.test(rm), rm);
		if (!v.phone) {
			// The country pick list has a search box.
			await page.goto(ROOT + '?r=logs');
			await page.click('[data-tr="filters-open"]');
			await page.click('[data-fbar-key="cc"] [data-gp-ms-toggle]');
			await page.fill('[data-fbar-key="cc"] [data-gp-ms-search]', 'germ');
			const cs = await page.evaluate(() => Array.prototype.filter.call(document.querySelectorAll('[data-fbar-key="cc"] .gp-ms-opt'), (o) => !o.hidden).map((o) => o.textContent.trim()));
			await page.check('[data-fbar-key="cc"] .gp-ms-opt input[value="DE"]');
			const cv = await page.inputValue('#flt-cc');
			check(T('P3: the Country pick list searches ("germ" leaves Germany) and a tick writes the code into the field'), cs.length === 1 && /Germany/.test(cs[0]) && cv === 'DE', JSON.stringify([cs, cv]));
			// FL-9: the Rules filter keeps the tab (show) and sits in the rules card, folded under "More filters" (2026.12.22).
			await page.goto(ROOT + '?r=rules&show=test');
			await page.evaluate(() => { document.querySelector('[data-rules=filters]').open = true; });
			await page.fill('#f-rules-q', 'zz-no-such-rule');
			await Promise.all([page.waitForNavigation(), page.click('#fbar-rules [data-fbar-apply]')]);
			const rf = await page.evaluate(() => ({ url: location.search, inside: !!document.querySelector('#rules-list [data-rules=filters] #fbar-rules'),
				empty: (document.querySelector('[data-rules="empty"]') || {}).textContent }));
			check(T('P3 FL-9: the Rules filter keeps show=test, sits in the rules card, and an empty result says no rule matches'), /show=test/.test(rf.url) && /q=zz-no-such-rule/.test(rf.url) && rf.inside && /No rows match/.test(rf.empty || ''), JSON.stringify(rf));
			// Live: chips from the form, the settings kept in this browser.
			await page.goto(ROOT + '?r=live&act=403&esc_min=5');
			await page.waitForTimeout(600);
			const lv = await page.evaluate(() => ({ chips: Array.prototype.map.call(document.querySelectorAll('#live-chips .gp-chip'), (c) => c.getAttribute('data-chip')), all: !!document.querySelector('#live-chips [data-fbar-clear]') }));
			await page.evaluate(() => { document.getElementById('live-menu').open = true; });   // 2026.11.57: in View settings
			await page.selectOption('#live-interval', '2');
			await page.reload(); await page.waitForTimeout(300);
			const iv = await page.inputValue('#live-interval');
			await page.click('#live-chips [data-fbar-clear]'); await page.waitForTimeout(300);
			const lc = await page.evaluate(() => ({ url: location.search, chips: document.querySelectorAll('#live-chips .gp-chip').length }));
			check(T('P3 Live: chips for act and the effective score with Clear all (which empties both); the refresh interval is remembered after a reload (FL-13)'),
				lv.chips.join(',') === 'act,esc_min' && lv.all && iv === '2' && !/act=/.test(lc.url) && !/esc_min/.test(lc.url) && lc.chips === 0, JSON.stringify([lv, iv, lc]));
			await page.evaluate(() => { try { localStorage.removeItem('gp_live_interval_s'); } catch (e) { /* */ } });
			// FL-7: the session ends while the page polls.
			const sctx = await browser.newContext({ viewport: { width: v.width, height: v.height }, deviceScaleFactor: 1 });
			const sp = await sctx.newPage();
			await sp.goto(ROOT + '?r=login'); await sp.fill('input[name=username]', USER); await sp.fill('input[name=password]', PASS);
			await Promise.all([sp.waitForNavigation(), sp.click('form button[type=submit]')]);
			await sp.goto(ROOT + '?r=live'); await sp.waitForTimeout(500);
			await sctx.clearCookies();
			await sp.evaluate(() => window.gpLive.poll(true));
			await sp.waitForTimeout(1200);
			const se = await sp.evaluate(() => ({ empty: document.getElementById('live-empty').textContent, hidden: document.getElementById('live-empty').hidden, done: window.gpLive.state.done, state: document.getElementById('live-state').textContent }));
			check(T('P3 FL-7: when the session ends, Live stops polling and says so (no endless retry)'), /session ended/i.test(se.empty) && !se.hidden && se.done && /session ended/i.test(se.state), JSON.stringify(se));
			await sctx.close();
			// Saved filters, as the operator: save, load, rename, delete.
			if (OPUSER && OPPASS) {
				const fctx = await browser.newContext({ viewport: { width: v.width, height: v.height }, deviceScaleFactor: 1 });
				const fp = await fctx.newPage();
				fp.on('pageerror', (e) => problems.push('pageerror (operator, saved filters): ' + e.message));
				await fp.goto(ROOT + '?r=login'); await fp.fill('input[name=username]', OPUSER); await fp.fill('input[name=password]', OPPASS);
				await Promise.all([fp.waitForNavigation(), fp.click('form button[type=submit]')]);
				await fp.goto(ROOT + '?r=logs&act=403&path=%2Fwp');
				await fp.evaluate(() => { document.getElementById('tr-filters').open = true; document.getElementById('sf-logs').open = true; });
				await fp.fill('#sf-name-logs', 'P3 blocked wp');
				await Promise.all([fp.waitForNavigation(), fp.click('#sf-logs .gp-sf-save button[type=submit]')]);
				const s1 = await fp.evaluate(() => ({ url: location.search, items: Array.prototype.map.call(document.querySelectorAll('#sf-logs [data-sf-load]'), (a) => [a.textContent, a.getAttribute('href')]), msg: (document.querySelector('[data-gp-msg]') || {}).textContent || '' }));
				const it = s1.items.find((x) => x[0] === 'P3 blocked wp');
				check(T('P3 saved filters (operator): Save keeps the page and its filter, says so, and lists a link with the same filter'),
					/act=403/.test(s1.url) && !!it && /r=logs&act=403&path=%2Fwp/.test(it[1]) && /Saved filter/.test(s1.msg), JSON.stringify(s1));
				await fp.goto(ROOT + '?r=logs');
				await fp.evaluate(() => { document.getElementById('tr-filters').open = true; document.getElementById('sf-logs').open = true; });
				await Promise.all([fp.waitForNavigation(), fp.click('#sf-logs [data-sf-load]:text("P3 blocked wp")')]);
				const s2 = await fp.evaluate(() => location.search);
				await fp.evaluate(() => { document.getElementById('tr-filters').open = true; document.getElementById('sf-logs').open = true; });
				const row = '#sf-logs .gp-sf-item:has([data-sf-load]:text("P3 blocked wp"))';
				await fp.fill(row + ' .gp-sf-rename input[name=name]', 'P3 renamed');
				await Promise.all([fp.waitForNavigation(), fp.click(row + ' .gp-sf-rename button[type=submit]')]);
				const s3 = await fp.evaluate(() => Array.prototype.map.call(document.querySelectorAll('#sf-logs [data-sf-load]'), (a) => a.textContent));
				await fp.evaluate(() => { document.getElementById('tr-filters').open = true; document.getElementById('sf-logs').open = true; });
				await Promise.all([fp.waitForNavigation(), fp.click('#sf-logs .gp-sf-item:has([data-sf-load]:text("P3 renamed")) .gp-sf-del button[type=submit]')]);
				const s4 = await fp.evaluate(() => Array.prototype.map.call(document.querySelectorAll('#sf-logs [data-sf-load]'), (a) => a.textContent));
				check(T('P3 saved filters (operator): load opens the filter, Rename and Delete work'), /act=403/.test(s2) && /path=%2Fwp/.test(s2) && s3.indexOf('P3 renamed') >= 0 && s3.indexOf('P3 blocked wp') < 0 && s4.indexOf('P3 renamed') < 0, JSON.stringify([s2, s3, s4]));
				await fp.goto(ROOT + '?r=audit&event=filter_save,filter_rename,filter_delete&actor=' + encodeURIComponent(OPUSER));
				const au = await fp.evaluate(() => document.querySelectorAll('.gp-rows .gp-row').length);
				check(T('P3 saved filters: each change is in the Audit log (Event pick list filter)'), au >= 3, String(au));
				await fctx.close();
			}
		}
		} // P3
		{ // ------------------------------------------------------------------------------------------------ P4 (2026.11.54): tables and dashboard
		// D5 / PF-2 / TB-4: the Request log sends no detail panel; a row's link fetches its own once and opens it beside the list.
		const frags = [];
		const onReq = (r) => { if (/[?&]frag=1/.test(r.url())) { frags.push(r.url()); } };
		page.on('request', onReq);
		await page.goto(ROOT + '?r=logs&x=0&n=50');
		const d0 = await page.evaluate(() => ({ secs: document.querySelectorAll('[data-logs=all-fields], .g-dw-body').length, empty: document.getElementById('g-dw').innerHTML.trim() === '', hidden: document.getElementById('g-dw').hidden,
			rows: document.querySelectorAll('[data-logs=rows] > tr[data-row]').length, links: document.querySelectorAll('[data-logs=rows] > tr[data-row] a[data-open]').length,
			table: document.querySelectorAll('table[data-logs=table] > thead th[scope=col]').length }));
		check(T('P4 D5 / TB-4 / TB-5: the Request log page has no detail panel in it, one link per row that opens it, and a real table with column headers'),
			d0.secs === 0 && d0.empty && d0.hidden && d0.links === d0.rows && d0.rows > 0 && d0.table >= 6, JSON.stringify(d0));
		const key = await page.getAttribute('[data-logs=rows] > tr[data-row]', 'data-key');
		await openRow(page, key);
		const d1 = await page.evaluate(() => { const r = document.getElementById('g-dw'); return { open: !r.hidden, role: r.getAttribute('role'), modal: r.getAttribute('aria-modal'), focusIn: r.contains(document.activeElement),
			secs: r.querySelectorAll('.g-dw-body h3, .g-dw-body summary').length, all: !!r.querySelector('[data-logs=all-fields]'), lookup: !!r.querySelector('[data-logs=lookup]'), over: document.documentElement.scrollWidth - innerWidth }; });
		check(T('P4 D5: the row opens the panel in place (a dialog with the focus in it: sections, all fields, Look up a visitor), no horizontal scroll'), d1.open && d1.role === 'dialog' && d1.modal === 'true' && d1.focusIn && d1.secs >= 2 && d1.all && d1.lookup && d1.over <= 1, JSON.stringify(d1));
		// F-18 for this panel: nothing (the top bar, the bottom bar) lies over its Close button
		const cbt = await page.evaluate(() => { const b = document.querySelector('#g-dw [data-close]'), r = b.getBoundingClientRect(); const pts = [[r.left + 3, r.top + 3], [r.right - 3, r.top + 3], [(r.left + r.right) / 2, (r.top + r.bottom) / 2], [r.left + 3, r.bottom - 3]];
			return pts.map((p) => { const e = document.elementFromPoint(p[0], p[1]); return e && (e === b || b.contains(e)) ? 'ok' : (e ? e.tagName + '.' + e.getAttribute('class') : 'none'); }); });
		check(T('F-18 Request log: the panel\'s Close button is not covered'), cbt.every((x) => x === 'ok'), JSON.stringify(cbt));
		await page.keyboard.press('Escape');
		const d3 = await page.evaluate((k) => ({ closed: document.getElementById('g-dw').hidden, back: !!(document.activeElement && document.activeElement.closest('[data-key="' + k + '"]')) }), key);
		check(T('P4: Esc closes the panel and the focus returns to the row\'s link'), d3.closed && d3.back, JSON.stringify(d3));
		await openRow(page, key);
		const d2 = await page.evaluate(() => !document.getElementById('g-dw').hidden && !!document.querySelector('#g-dw .g-dw-body'));
		check(T('P4 D5: closing and opening again does not fetch it again (one request for the row)'), d2 && frags.length === 1, JSON.stringify(frags));
		await page.click('#g-dw [data-close]');
		page.off('request', onReq);
		const nojs = await page.request.get(ROOT + '?r=logs&x=0&n=50');
		const href = (/href="([^"]*rid=[^"]*)" data-open/.exec(await nojs.text()) || [])[1] || '';
		const rp = await page.request.get(ROOT.replace(/index\.php$/, '') + href.replace(/&amp;/g, '&'));
		const rph = await rp.text();
		check(T('P4 D5: without JavaScript the same link opens the row on a page of its own (with a way back to the Request log)'), rp.status() === 200 && /data-logs="detail-page"/.test(rph) && /g-dw-body/.test(rph) && /href="[^"]*r=logs[^"]*" data-close/.test(rph), href);
		const bad = await page.request.get(ROOT + '?r=logs&row=1&rid=nope&frag=1');
		check(T('P4 D5: a row that is not there answers 404 with a short note'), bad.status() === 404 && /detail-missing/.test(await bad.text()));
		// RA-12 / RA-13: Live rows have a Details button; on a phone the drawer is a modal.
		await page.goto(ROOT + '?r=live&minutes=60');
		await page.waitForSelector('#live-rows .gp-live-open', { timeout: 8000 }).catch(() => {});
		const lb = page.locator('#live-rows .gp-live-open').first();
		await lb.focus(); await page.keyboard.press('Enter');
		await page.waitForTimeout(300);
		const lv = await page.evaluate(() => { const d = document.getElementById('live-drawer'); return { open: !d.hidden, modal: d.getAttribute('aria-modal'), inert: document.querySelectorAll('[data-live-inert]').length,
			focusIn: d.contains(document.activeElement), haspopup: document.querySelector('#live-rows .gp-live-open').getAttribute('aria-haspopup') }; });
		check(T('P4 RA-12 / RA-13: a Live row\'s Details button (Enter) opens the drawer with the focus in it; ' + (v.phone ? 'on a phone it is a modal (aria-modal, the page inert)' : 'on a wide screen a side panel (not modal)')),
			lv.open && lv.focusIn && lv.haspopup === 'dialog' && (v.phone ? lv.modal === 'true' && lv.inert > 0 : lv.modal === 'false' && lv.inert === 0), JSON.stringify(lv));
		// F-18 (2026.12.21): nothing (the fixed top bar) lies over the drawer's Close button: the mouse reaches it, and it closes the drawer.
		// (On a phone the page behind is inert, which a hit test skips although it is painted: the attribute is taken off for the test.)
		const cb = await page.evaluate(() => { const ins = Array.from(document.querySelectorAll('[inert]')); ins.forEach((e) => e.removeAttribute('inert'));
			const b = document.getElementById('live-drawer-close'), r = b.getBoundingClientRect(); const pts = [[r.left + 3, r.top + 3], [r.right - 3, r.top + 3], [(r.left + r.right) / 2, (r.top + r.bottom) / 2], [r.left + 3, r.bottom - 3]];
			const hit = pts.map((p) => { const e = document.elementFromPoint(p[0], p[1]); return e && (e === b || b.contains(e)) ? 'ok' : (e ? e.tagName + '.' + e.className : 'none'); });
			ins.forEach((e) => e.setAttribute('inert', '')); return hit; });
		check(T('F-18 Live: the drawer\'s Close button is not covered by the top bar'), cb.every((x) => x === 'ok'), JSON.stringify(cb));
		if (cb.every((x) => x === 'ok')) {
			await page.click('#live-drawer-close');
			check(T('F-18 Live: ...and a click on it closes the drawer'), await page.locator('#live-drawer').isHidden());
			await lb.focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(150);
		}
		// F-19 (2026.12.21): the action badges have their own colours (they had all become the neutral grey), in both themes.
		const bc = await page.evaluate(() => {
			const root = document.documentElement, was = root.getAttribute('data-mode'), out = {};
			['light', 'dark'].forEach((t) => {
				root.setAttribute('data-mode', t);
				out[t] = {};
				['allowed', 'challenged', 'captcha', 'blocked', 'neutral'].forEach((k) => {
					const s = document.createElement('span'); s.className = 'gp-badge badge ' + (k === 'neutral' ? '' : 'gp-live-b-' + k); s.style.transition = 'none'; s.textContent = k; document.querySelector('main').appendChild(s);
					const c = getComputedStyle(s); out[t][k] = c.backgroundColor + ' / ' + c.color; s.remove();
				});
			});
			if (was === null) { root.removeAttribute('data-mode'); } else { root.setAttribute('data-mode', was); }
			return out;
		});
		check(T('F-19 Live: Allowed, Browser check, CAPTCHA and Blocked badges have four different colours, none the neutral grey (light and dark)'),
			['light', 'dark'].every((t) => new Set(Object.values(bc[t])).size === 5 && new Set(Object.values(bc[t]).map((x) => x.split(' / ')[0])).size === 5), JSON.stringify(bc));
		await page.keyboard.press('Escape'); await page.waitForTimeout(150);
		const lv2 = await page.evaluate(() => ({ closed: document.getElementById('live-drawer').hidden, back: !!(document.activeElement && document.activeElement.classList.contains('gp-live-open')), inert: document.querySelectorAll('[inert]').length }));
		check(T('P4 RA-13: Esc closes it, the focus returns to the row\'s button and nothing stays inert'), lv2.closed && lv2.back && lv2.inert === 0, JSON.stringify(lv2));
		// D7: sort= on the Users table; TB-7 phone cards.
		await page.goto(ROOT + '?r=users');
		await Promise.all([page.waitForNavigation(), page.click('[data-users=table] a.gp-sort[data-sort=name]')]);
		const s1 = await page.evaluate(() => ({ url: location.search, sort: document.querySelector('[data-users=table] th[aria-sort]') ? document.querySelector('[data-users=table] th[aria-sort]').getAttribute('aria-sort') : '' }));
		await Promise.all([page.waitForNavigation(), page.click('[data-users=table] a.gp-sort[data-sort=name]')]);
		const s2 = await page.evaluate(() => ({ url: location.search, sort: (document.querySelector('[data-users=table] th[aria-sort]') || { getAttribute: () => '' }).getAttribute('aria-sort'),
			names: Array.from(document.querySelectorAll('[data-users=table] tbody tr td:first-child')).map((td) => td.innerText.trim().split(/\s/)[0]) }));
		const sorted = s2.names.slice().sort((a, b) => b.localeCompare(a, undefined, { sensitivity: 'base', numeric: true }));
		check(T('P4 D7: Users sorts by name (sort=name, aria-sort ascending), a second press reverses it (sort=-name, descending)'),
			/sort=name/.test(s1.url) && s1.sort === 'ascending' && /sort=-name/.test(s2.url) && s2.sort === 'descending' && JSON.stringify(s2.names) === JSON.stringify(sorted), JSON.stringify([s1, s2]));
		// TB-7: a wide screen shows a table; a phone stacks each user (every value with its column's word), keeps the sorting as a
		// "Sort by" line, and the page never scrolls sideways.
		const cards = await page.evaluate(() => { const t = document.querySelector('[data-users=table]'); const td = t.querySelector('tbody td[data-l]:not(:first-child)'); const so = t.querySelector('thead a.gp-sort');
			return { over: document.documentElement.scrollWidth - innerWidth, label: td ? getComputedStyle(td, '::before').content : '', sortShown: !!so && so.getBoundingClientRect().height > 0 && so.getBoundingClientRect().width > 4,
				thead: !!t.tHead && getComputedStyle(t.tHead).display === 'table-header-group' }; });
		check(T('P4 TB-7: the Users table ' + (v.phone ? 'is a stack on a phone (column words in the rows, a Sort by line), the page does not scroll sideways' : 'is a table with its header row on a wide screen')),
			cards.over <= 1 && cards.sortShown && (v.phone ? !cards.thead && cards.label !== 'none' && cards.label !== '' : cards.thead), JSON.stringify(cards));
		// PF-3 / UX-16: the 7-day chart is drawn when its tab opens; a Redis alert link opens Details at the card.
		await page.goto(ROOT + '?r=dashboard&view=details');
		const t0 = await page.locator('#panel-dmain-d7 svg').count();
		await page.click('#tab-dmain-d7'); await page.waitForTimeout(150);
		check(T('P4 PF-3: the 7-day chart is not in the page until its tab opens, then it is drawn and shown'), t0 === 0 && (await page.locator('#panel-dmain-d7 svg').isVisible()));
		await page.goto(ROOT + '?r=dashboard&view=details#dash-sys-redis'); await page.waitForTimeout(200);
		check(T('P4 UX-16: a link to a card inside the collapsed Details opens it there'), await page.evaluate(() => document.getElementById('dash-details').open));
		} // P4
		{ // ---------------------------------------------------------------------------------- Round 8 P5 (2026.11.55)
		// NAV-4 (2026.12.23): a list's entries and its editor are drawers over the IP lists page, titled with the list, with a way back.
		const drawer = (id) => page.evaluate((id) => { const d = document.getElementById(id), h = d && d.querySelector('h2'), x = d && d.querySelector('.g-dw-head a[data-close]');
			return { title: h ? h.textContent.trim() : '', back: x ? x.getAttribute('href') : '', fixed: d ? getComputedStyle(d).position : '', h1: document.querySelectorAll('h1').length, over: document.documentElement.scrollWidth - innerWidth }; }, id);
		await page.goto(ROOT + '?r=iplists&list=hosting-ranges');
		const n4 = await drawer('ipl-entries');
		check(T('P5 NAV-4: ?list= opens the entries drawer "Entries of Hosting ranges", with a way back to IP lists, one h1, no sideways scroll'),
			n4.title === 'Entries of Hosting ranges' && n4.back === 'index.php?r=iplists' && n4.fixed === 'fixed' && n4.h1 === 1 && n4.over <= 1, JSON.stringify(n4));
		await page.goto(ROOT + '?r=iplists&edit=hosting-ranges');
		const n4e = await drawer('ipl-editor');
		check(T('P5 NAV-4: ?edit= opens the editor drawer with the list named in its title'), /Hosting ranges/.test(n4e.title) && n4e.back === 'index.php?r=iplists' && n4e.h1 === 1 && n4e.over <= 1, JSON.stringify(n4e));
		// NAV-5: the rules editor is a drawer that names the rule; a task's detail is a drawer that names the task.
		await page.goto(ROOT + '?r=rules&edit=r1a2b3c');
		const n5 = await page.evaluate(() => ({ title: (document.querySelector('#rule-editor [data-rules=editor-title]') || {}).textContent, h1: document.querySelectorAll('h1').length,
			back: document.querySelectorAll('#rule-editor a[href="index.php?r=rules"]').length, over: document.documentElement.scrollWidth - innerWidth }));
		check(T('P5 NAV-5: the rules editor is a panel titled "Edit rule: Scripted clients", with a way back to Rules, one h1, no sideways scroll'),
			(n5.title || '').trim() === 'Edit rule: Scripted clients' && n5.h1 === 1 && n5.back >= 1 && n5.over <= 1, JSON.stringify(n5));
		await page.goto(ROOT + '?r=jobs&job=verify');
		const n5j = await drawer('job-detail');
		check(T('P5 NAV-5 / UX-7: a task\'s detail is a drawer titled "Bot verification" over Health and jobs, with a way back'),
			n5j.title === 'Bot verification' && n5j.back === 'index.php?r=jobs' && n5j.fixed === 'fixed' && n5j.h1 === 1 && n5j.over <= 1 && (await page.locator('[data-job-back]').count()) >= 1, JSON.stringify(n5j));
		// F-12 (2026.12.21): a refused "make it Active" ends with the message, the warnings and the box to tick together above Save, on screen.
		await page.goto(ROOT + '?r=rules&edit=r1a2b3c');
		await page.check('#rule-editor input[name=mode][value=enforce]', { force: true });
		await Promise.all([page.waitForNavigation(), page.click('#rule-editor button[type=submit]:not([name])')]);
		await page.waitForTimeout(400);
		const ak = await page.evaluate(() => {
			const box = (s) => { const e = document.querySelector(s); if (!e) { return null; } const r = e.getBoundingClientRect(); return { top: Math.round(r.top), bottom: Math.round(r.bottom) }; };
			return { msg: box('#msg-rule-editor'), ack: box('#rule-editor input[name=ack]'), save: box('#rule-editor button[type=submit]:not([name])'), h: innerHeight, n: document.querySelectorAll('#msg-rule-editor').length };
		});
		check(T('F-12 Rules: "Not saved yet: read the warnings below" stands above the box to tick, which is right above "Save anyway"; all three are on screen'),
			!!ak.msg && !!ak.ack && !!ak.save && ak.n === 1 && ak.msg.top >= 0 && ak.msg.bottom <= ak.ack.top && ak.ack.bottom <= ak.save.top && ak.save.top - ak.ack.bottom < 80 && ak.save.bottom <= ak.h, JSON.stringify(ak));
		// UX-3: every button of a rule, in the table and in its editor, is named for it.
		await page.goto(ROOT + '?r=rules&edit=r1a2b3c');
		const rb = await page.evaluate(() => Array.from(document.querySelectorAll('tr[data-rule="r1a2b3c"] button[name=state], #rule-editor .g-ractions button')).map((b) => b.getAttribute('aria-label')));
		check(T('P5 UX-3: the buttons of a rule are named for it ("Active: Scripted clients", "Delete: Scripted clients")'), rb.length >= 6 && rb.every((l) => /: Scripted clients$/.test(l || '')) && rb.includes('Active: Scripted clients') && rb.includes('Delete: Scripted clients'), JSON.stringify(rb));
		// UX-12: a user's actions are behind one "Manage" control per row; it opens with the keyboard.
		await page.goto(ROOT + '?r=users');
		const mg = page.locator('details[data-users=manage]:has(summary[aria-label="Manage: layout-op"])');
		const mg0 = { n: await page.locator('details[data-users=manage]').count(), open: await mg.evaluate((d) => d.open), vis: await mg.locator('.gp-row-manage-body').isVisible() };
		await mg.locator(':scope > summary').focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(100);
		const mg1 = { open: await mg.evaluate((d) => d.open), vis: await mg.locator('.gp-row-manage-body').isVisible(), btns: await mg.locator('.gp-row-manage-body button').count(), over: await page.evaluate(() => document.documentElement.scrollWidth - innerWidth) };
		check(T('P5 UX-12: Users has one closed "Manage" per row (named for the user); Enter opens it with its actions, nothing scrolls sideways'),
			mg0.n >= 2 && !mg0.open && !mg0.vis && mg1.open && mg1.vis && mg1.btns >= 2 && mg1.over <= 1, JSON.stringify([mg0, mg1]));
		} // P5
		{ // ---------------------------------------------------------------- FL-8 (2026.11.56): Audit log date range and Older pager
		const today = await page.evaluate(() => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); });
		await page.goto(ROOT + '?r=audit');
		await page.click('.g-audit-f > summary');      // the filters are folded under "More filters"
		await page.fill('#f-audit-from', today); await page.fill('#f-audit-to', today);
		await Promise.all([page.waitForNavigation(), page.click('#fbar-audit [data-fbar-apply]')]);
		const a1 = await page.evaluate(() => ({ url: location.search, rows: document.querySelectorAll('.g-audit .gp-row').length, chips: Array.from(document.querySelectorAll('.gp-chips [data-chip]')).map((c) => c.dataset.chip),
			from: document.getElementById('f-audit-from').value, over: document.documentElement.scrollWidth - innerWidth }));
		check(T('FL-8: the two day fields filter the Audit log to today (from= and to= in the URL, two chips, the fields keep the days), no sideways scroll'),
			a1.url.includes('from=' + today) && a1.url.includes('to=' + today) && a1.rows >= 1 && a1.chips.includes('from') && a1.chips.includes('to') && a1.from === today && a1.over <= 1, JSON.stringify(a1));
		await page.goto(ROOT + '?r=audit&from=2001-01-01&to=2001-01-02');
		check(T('FL-8: a range with no entries says no row matches and shows no pager'),
			(await page.locator('[data-aud=empty]').count()) === 1 && (await page.locator('[data-aud=pager]').count()) === 0);
		await page.goto(ROOT + '?r=audit&before=1');
		check(T('FL-8: an Older page says so, with a link back to the newest entries'), (await page.locator('[data-aud=older-page] a').count()) === 1 && (await page.locator('[data-aud=newest]').count()) === 1);
		} // FL-8
		await ctx.close();
	}
	// ---------------------------------------------------------------- P7 (2026.11.57): Live traffic controls, Route / query, gridded tables
	// At 375 / 768 / 1280 / 1440 px (1280 and 1440 in light and dark), each in a fresh browser profile (nothing in localStorage).
	const P7 = [{ w: 375, h: 812, s: 'light' }, { w: 768, h: 1024, s: 'dark' }, { w: 1280, h: 800, s: 'light' }, { w: 1280, h: 800, s: 'dark' }, { w: 1440, h: 900, s: 'light' }, { w: 1440, h: 900, s: 'dark' }];
	// The same vectors as the PHP self-test of gp_url_show(): the Live script must decode exactly as the server does.
	const P7URL = { '/%D8%B3%D9%84%D8%A7%D9%85/x': '/سلام/x', '%2Fp%20q': '/p q', 'a+b%2B': 'a+b+', '%E2%80%AEevil': '%E2%80%AEevil', '%E2%80%8Fx%E2%81%A6': '%E2%80%8Fx%E2%81%A6',
		'%EF%BB%BF': '%EF%BB%BF', '%D8%9C': '%D8%9C', 'a%00b%0A%7F': 'a%00b%0A%7F', '%C2%85': '%C2%85', '%D8%B3%D9': 'س%D9', '%C0%AF': '%C0%AF', '%ED%A0%80': '%ED%A0%80',
		'%F4%90%80%80': '%F4%90%80%80', '%ZZ%41': '%ZZA', '%E2%80%8C': '‌', '%F0%9F%98%80': '\u{1F600}', '%3Cb%3E': '<b>', '%': '%', '%4': '%4' };
	for (const pv of ONLY.includes('p7') ? P7 : []) {
		const ctx = await browser.newContext({ viewport: { width: pv.w, height: pv.h }, ignoreHTTPSErrors: true, deviceScaleFactor: 1, colorScheme: pv.s });
		const page = await ctx.newPage();
		const problems = [];
		page.on('console', (m) => { if (m.type() === 'error') { problems.push('console: ' + m.text()); } });
		page.on('pageerror', (e) => problems.push('pageerror: ' + e.message));
		let polls = 0;
		page.on('request', (r) => { if (/[?&]poll=1/.test(r.url())) { polls++; } });
		const T = (s) => 'P7 ' + pv.w + ' ' + pv.s + ' ' + s;
		await page.goto(ROOT + '?r=login');
		await page.fill('input[name=username]', USER); await page.fill('input[name=password]', PASS);
		await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
		await page.goto(ROOT + '?r=live&minutes=60&ip=198.51.100.23');
		await page.waitForSelector('#live-rows .gp-live-row', { timeout: 8000 }).catch(() => {});
		await page.waitForTimeout(300);
		const m0 = await page.evaluate(() => {
			const t = document.querySelector('.gp-live-table'), top = document.getElementById('live-top'), main = document.querySelector('main');
			const tg = document.getElementById('live-ctl-toggle');
			// mainW is the content box of the page column (.gp-content where the page has one, else <main>).
			const box = document.querySelector('main .gp-content') || main;
			return { tableTop: Math.round(t.getBoundingClientRect().top), vh: innerHeight, panelHidden: document.getElementById('live-ctl-panel').hidden, exp: tg.getAttribute('aria-expanded'),
				menuOpen: document.getElementById('live-menu').open, topOpen: top.open, topAbove: top.getBoundingClientRect().bottom <= t.getBoundingClientRect().top,
				topW: Math.round(top.getBoundingClientRect().width), tableW: Math.round(t.getBoundingClientRect().width), mainW: Math.round(box.clientWidth - parseFloat(getComputedStyle(box).paddingLeft) - parseFloat(getComputedStyle(box).paddingRight)),
				chips: document.querySelectorAll('#live-chips .gp-chip').length, fn: document.getElementById('live-fn').textContent.trim(), over: document.documentElement.scrollWidth - innerWidth,
				rq: Array.from(document.querySelectorAll('#live-rows .gp-live-rq')).map((e) => e.textContent.trim()), paths: Array.from(document.querySelectorAll('#live-rows .gp-live-path')).map((e) => e.textContent.trim()) };
		});
		check(T('Live: the controls start as one slim bar (filter panel and View settings closed, "Filters (1)" for the IP filter with its chip), the table starts within the first screen, no sideways scroll'),
			m0.panelHidden && m0.exp === 'false' && !m0.menuOpen && m0.chips === 1 && m0.fn === '1' && m0.tableTop < m0.vh && m0.over <= 1, JSON.stringify(m0));
		check(T('Live: Top right now is a card above the table, as wide as the table (no side column), open on a desktop and closed on a phone or tablet'),
			m0.topOpen === (pv.w >= 1024) && m0.topAbove && Math.abs(m0.topW - m0.tableW) <= 2 && m0.tableW >= m0.mainW - 2, JSON.stringify(m0));
		check(T('Live: Route / query shows the route first, then the rest; Persian route, path and query are readable; an encoded right-to-left override stays encoded'),
			m0.rq.indexOf('newcheckout/payment/confirm order_id=12&lang=fa') >= 0 && m0.rq.indexOf('محصولات/کفش') >= 0 && m0.rq.indexOf('q=سلام&page=2') >= 0
			&& m0.paths.some((p) => /\/جستجو$/.test(p)) && m0.paths.some((p) => /\/a%E2%80%AEtxt\.exe$/.test(p)) && !m0.paths.some((p) => /‮/.test(p)), JSON.stringify([m0.rq, m0.paths]));
		check(T('Live: Route / query leaves out a _route_ that only repeats the path (/laptops?_route_=laptops&sort=p shows sort=p)'),
			m0.rq.indexOf('sort=p') >= 0 && !m0.rq.some((r) => r.indexOf('_route_=laptops') >= 0), JSON.stringify(m0.rq));
		// the columns (1280 and wider): the header names them, every row keeps them, numbers sit at the end of their column
		if (pv.w >= 1280) {
			const g = await page.evaluate(() => {
				const head = document.querySelector('.gp-live-head'), rows = Array.from(document.querySelectorAll('#live-rows .gp-live-row'));
				const shown = (el) => Array.from(el.cells).filter((c) => c.offsetWidth > 0), lefts = (el) => shown(el).map((c) => Math.round(c.getBoundingClientRect().left));
				const sc = rows[0].querySelector('.gp-live-score'), st = rows[0].querySelector('.gp-live-st');
				return { shown: head.getBoundingClientRect().height > 20, n: head.cells.length, cols: shown(head).map((c) => c.textContent), low: Math.min(...rows.map((r) => Math.round(r.getBoundingClientRect().height))),
					high: Math.max(...rows.map((r) => Math.round(r.getBoundingClientRect().height))), sticky: getComputedStyle(head.cells[0]).position,
					// every column starts where its header does; the time is the row's button (no column of buttons)
					same: rows.every((r) => JSON.stringify(lefts(r)) === JSON.stringify(lefts(head)) && !!r.cells[0].querySelector('button.gp-live-open')), num: [sc, st].map((e) => e ? getComputedStyle(e).textAlign : 'none') };
			});
			check(T('Live table: a sticky header, each column lines up in every row, rows are one even height of at least 41 px, score and HTTP are right-aligned, no HTTP column without response logging'),
				g.shown && g.sticky === 'sticky' && g.n === 9 && g.same && g.low >= 41 && g.high - g.low <= 1 && g.num.every((a) => a === 'end' || a === 'right') && g.cols.indexOf('HTTP') < 0 && g.cols.indexOf('Risk score') >= 0, JSON.stringify(g));
		}
		// a long Route / query is one line; a press shows it whole and does not open the row's details
		const rqb = page.locator('#live-rows .gp-rq').first();
		const rq1 = await rqb.evaluate((b) => ({ ws: getComputedStyle(b).whiteSpace, title: b.title, name: b.getAttribute('aria-label') }));
		await rqb.click();
		const rq2 = await rqb.evaluate((b) => ({ exp: b.getAttribute('aria-expanded'), ws: getComputedStyle(b).whiteSpace, drawer: !document.getElementById('live-drawer').hidden && getComputedStyle(document.getElementById('live-drawer')).display !== 'none' }));
		check(T('Live: a Route / query cell is one line with the full value as its title and name; a press shows it whole and does not open the row\'s details'),
			rq1.ws === 'nowrap' && rq1.title.length > 0 && rq1.title === rq1.name && rq2.exp === 'true' && rq2.ws !== 'nowrap' && !rq2.drawer, JSON.stringify([rq1, rq2]));
		// the details drawer keeps the raw values and adds the readable ones
		await page.locator('#live-rows .gp-live-row:has(.gp-live-path:text("/جستجو"))').first().locator('.gp-live-time').click();
		await page.waitForTimeout(200);
		const dr = await page.evaluate(() => ({ text: document.getElementById('live-drawer').innerText, dec: document.querySelectorAll('#live-drawer [data-live=decoded]').length }));
		check(T('Live details: the raw path and query as logged, plus the readable Request and Route / query'),
			/%D8%AC%D8%B3%D8%AA%D8%AC%D9%88/.test(dr.text) && /q=%D8%B3%D9%84%D8%A7%D9%85&page=2/.test(dr.text) && /\/جستجو/.test(dr.text) && dr.dec === 2, JSON.stringify(dr).slice(0, 300));
		await page.keyboard.press('Escape');
		// Filters (N): keyboard, remembered per browser
		await page.focus('#live-ctl-toggle'); await page.keyboard.press('Enter'); await page.waitForTimeout(100);
		const o1 = await page.evaluate(() => ({ hidden: document.getElementById('live-ctl-panel').hidden, exp: document.getElementById('live-ctl-toggle').getAttribute('aria-expanded'), saved: localStorage.getItem('gp_live_ctl'),
			focusIn: document.getElementById('live-ctl-panel').contains(document.activeElement), clear: (document.querySelector('#live-ctl-panel [data-fbar-reset]') || {}).textContent, over: document.documentElement.scrollWidth - innerWidth }));
		await page.reload(); await page.waitForTimeout(300);
		const o2 = await page.evaluate(() => !document.getElementById('live-ctl-panel').hidden);
		await page.click('#live-ctl-toggle'); await page.reload(); await page.waitForTimeout(300);
		const o3 = await page.evaluate(() => ({ hidden: document.getElementById('live-ctl-panel').hidden, saved: localStorage.getItem('gp_live_ctl') }));
		check(T('Live: Enter on "Filters" opens the panel (focus moves into it, "Clear filters" there, no sideways scroll); open or closed is remembered after a reload'),
			!o1.hidden && o1.exp === 'true' && o1.saved === 'open' && o1.focusIn && (o1.clear || '').trim() === 'Clear filters' && o1.over <= 1 && o2 && o3.hidden && o3.saved === 'closed', JSON.stringify([o1, o2, o3]));
		// View settings: keyboard, Esc returns focus; Clear screen empties the table and keeps following
		await page.focus('#live-menu > summary'); await page.keyboard.press('Enter'); await page.waitForTimeout(100);
		const mn = await page.evaluate(() => { const p = document.querySelector('#live-menu .gp-live-menu-panel').getBoundingClientRect();
			return { open: document.getElementById('live-menu').open, inside: p.left >= -1 && p.right <= innerWidth + 1, clear: document.getElementById('live-clear').textContent.trim(), vis: !!document.getElementById('live-interval').offsetParent }; });
		await page.keyboard.press('Escape');
		const mn2 = await page.evaluate(() => ({ open: document.getElementById('live-menu').open, focus: document.activeElement && document.activeElement.matches('#live-menu > summary') }));
		check(T('Live: View settings opens with the keyboard inside the screen (refresh, Clear screen); Esc closes it and returns focus'),
			mn.open && mn.inside && mn.vis && mn.clear === 'Clear screen' && !mn2.open && mn2.focus, JSON.stringify([mn, mn2]));
		const cur0 = await page.evaluate(() => window.gpLive.state.cursor);
		await page.click('#live-menu > summary'); await page.click('#live-clear');
		const cs1 = await page.evaluate(() => ({ rows: document.querySelectorAll('#live-rows .gp-live-row').length, cursor: window.gpLive.state.cursor, url: location.search, chips: document.querySelectorAll('#live-chips .gp-chip').length }));
		const pc = polls;
		await page.mouse.move(2, 2); await page.waitForTimeout(6500);
		check(T('Live: Clear screen empties the table but keeps the filters and the position, and polling goes on'),
			cs1.rows === 0 && cur0 && cs1.cursor === cur0 && /ip=198\.51\.100\.23/.test(cs1.url) && cs1.chips === 1 && polls > pc, JSON.stringify([cs1, cur0, pc, polls]));
		if (pv.w === 1280 && pv.s === 'light') {
			const js = await page.evaluate((vs) => Object.keys(vs).filter((k) => window.gpLive.urlShow(k) !== vs[k]).map((k) => k + ' => ' + window.gpLive.urlShow(k)), P7URL);
			check(T('Live script: urlShow() decodes the self-test vectors exactly as gp_url_show() does in PHP'), js.length === 0, js.join(' | '));
		}
		if (SHOTS) { await page.screenshot({ path: SHOTS + '/p7-live-' + pv.w + '-' + pv.s + '.png' }); }
		// the Request log: the Page column holds the route and the query as readable text (2026.12.22: there is no column of its own), a table
		await page.goto(ROOT + '?r=logs&ip=198.51.100.23');
		const lg = await page.evaluate(() => {
			const vis = (e) => getComputedStyle(e).display !== 'none';
			const table = document.querySelector('table[data-logs=table]'), head = Array.from(table.tHead.rows[0].cells).filter(vis), lines = Array.from(table.querySelectorAll('tbody > tr:not(.g-msgrow)'));
			const shown = table.getClientRects().length > 0;
			const lefts = (cells) => cells.map((c) => Math.round(c.getBoundingClientRect().left));
			const cs = lines[0] ? getComputedStyle(lines[0].cells[0]) : null;
			return { pages: lines.map((l) => l.cells[5].querySelector('span').textContent.trim()), shown: shown, n: head.length,
				startAl: head.every((h) => ['start', 'left'].indexOf(getComputedStyle(h).textAlign) >= 0),
				same: shown && lines.every((l) => JSON.stringify(lefts(Array.from(l.cells).filter(vis))) === JSON.stringify(lefts(head))),
				bw: cs ? parseFloat(cs.borderInlineEndWidth) : -1, rowLine: cs ? parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth) : 0,
				over: document.documentElement.scrollWidth - innerWidth };
		});
		const has = (t) => lg.pages.some((p) => p.indexOf(t) >= 0);
		check(T('Request log: the route and the query are shown as readable text, like Live (the bidi mark stays encoded), no sideways scroll'),
			has('newcheckout/payment/confirm&order_id=12&lang=fa') && has('محصولات/کفش') && has('q=سلام&page=2') && has('/جستجو') && has('/a%E2%80%AEtxt.exe') && !has('\u202E') && lg.over <= 1, JSON.stringify(lg.pages));
		check(T('Request log: the Page column leaves out a _route_ that only repeats the path'), has('sort=p') && !has('_route_=laptops'), JSON.stringify(lg.pages));
		if (pv.w >= 1280) {
			check(T('Request log table: header cells start-aligned (' + (pv.w > 1280 ? 7 : 6) + ' columns), a line between rows and no vertical gridlines, each column lines up in every row'),
				lg.shown && lg.n === (pv.w > 1280 ? 7 : 6) && lg.startAl && lg.same && lg.bw === 0 && lg.rowLine >= 1, JSON.stringify(lg).slice(0, 400));
		}
		if (SHOTS) { await page.screenshot({ path: SHOTS + '/p7-logs-' + pv.w + '-' + pv.s + '.png' }); }
		check(T('P7 pages: no console error'), problems.length === 0, problems.slice(0, 3).join(' | '));
		await ctx.close();
	}
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' UX check(s)' : 'OK: panel UX test passed.');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
