#!/usr/bin/env node
// System -> Export in a real browser (Playwright, headless Chromium), 2026.12.16.
//
//   node scripts/panel-export-test.js <BASE_URL> <panel-path> <user> <password> [screenshot-dir] [operator-user operator-password]
//
// Run by scripts/panel-layout-test.sh against its throw-away panel (and its snapshot). Checks:
//   * the page: Export under SYSTEM in the side menu, the description, 24 h checked, the mask box checked, one Export button;
//   * clicking Export downloads bot-guard-export-YYYYMMDD-HHMM.json: valid JSON with every top-level key, masked by default (outside the
//     User-Agent fields, no full IPv4 address except right after "/" or a letter, as in Chrome/130.0.0.1), and the button is usable again
//     at once (the form is not locked by the submit guard);
//   * 7 days with the box cleared: an unmasked file of the 7-day window with the full addresses, and the same User-Agents as the masked
//     file (masking never touches a User-Agent);
//   * a POST without the CSRF token, or with a wrong one, gets the page with the error and no file;
//   * the operator: no Export in the menu, 403 for the page and for the POST (with the operator's own valid token);
//   * every export is in Change history ("Export downloaded", the window, masked yes / no);
//   * screenshots at 375 and 1280 px, light and dark (when a screenshot directory is given).
const fs = require('fs');
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, SHOTS, OPUSER, OPPASS] = process.argv.slice(2);
if (!BASE || !USER || !PASS) { console.error('Usage: node panel-export-test.js BASE_URL PANEL_PATH USER PASSWORD [SHOT_DIR] [OP_USER OP_PASS]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const KEYS = ['meta', 'settings', 'reports', 'models', 'system', 'changes'];
const IPV4 = /(?<![0-9.])(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?:\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}(?![0-9]|\.\d)/g;
// The full IPv4 addresses a masked file may not hold: outside the User-Agent fields (never masked), any not right after "/" or a letter.
const UA_KEYS = new Set(['ua', 'user_agent', 'user_agents', 'bot', 'known_bots', 'preview_bots']);
function looseIpv4(doc) {
	const strip = (d) => Array.isArray(d) ? d.map(strip)
		: (d && typeof d === 'object') ? Object.fromEntries(Object.entries(d).map(([k, v]) => [k, UA_KEYS.has(k) ? '' : strip(v)])) : d;
	const rest = strip(doc);
	if (rest.reports && rest.reports.top_lists) { rest.reports.top_lists.user_agents = []; }
	const t = JSON.stringify(rest);
	return [...t.matchAll(IPV4)].filter((m) => !/[\/A-Za-z]/.test(t[m.index - 1] || '')).map((m) => m[0]);
}
let failed = 0;
const check = (name, ok, extra) => { if (ok) { console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

const login = async (browser, user, pass, opt) => {
	const ctx = await browser.newContext(Object.assign({ viewport: { width: 1280, height: 900 }, ignoreHTTPSErrors: true, deviceScaleFactor: 1, acceptDownloads: true }, opt || {}));
	const page = await ctx.newPage();
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', user);
	await page.fill('input[name=password]', pass);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
	return { ctx, page };
};

// Click Export and read the file. Returns { name, text, json }.
const download = async (page) => {
	const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }), page.click('[data-export=submit]')]);
	const text = fs.readFileSync(await dl.path(), 'utf8');
	let json = null;
	try { json = JSON.parse(text); } catch (e) { json = null; }
	return { name: dl.suggestedFilename(), text, json };
};

(async () => {
	const browser = await chromium.launch();
	const problems = [];

	// ------------------------------------------------------------------ the administrator
	{
		const { ctx, page } = await login(browser, USER, PASS);
		page.on('pageerror', (e) => problems.push('pageerror: ' + e.message));
		page.on('console', (m) => { if (m.type() === 'error') { problems.push('console: ' + m.text()); } });
		const resp = await page.goto(ROOT + '?r=export');
		check('admin: the Export page answers 200', resp.status() === 200, String(resp.status()));
		const pg = await page.evaluate(() => {
			// 2026.12.22: the menu is ten entries; Export is a tab of "Health", after Change history.
			const link = document.querySelector('nav[data-shell=subtabs] a[data-nav=export]');
			const grp = link ? link.closest('nav') : null;
			const entry = document.querySelector('.g-side a[data-nav=health]');
			return { h1: (document.querySelector('h1') || {}).textContent, about: document.querySelectorAll('[data-export=about] li').length,
				w24: (document.querySelector('input[name=window][value="24h"]') || {}).checked, w7: !!document.querySelector('input[name=window][value="7d"]'),
				mask: (document.querySelector('input[type=checkbox][name=mask]') || {}).checked, buttons: document.querySelectorAll('main form[data-export=form] button, main form[data-export=form] input[type=submit]').length,
				link: !!link, current: link ? link.getAttribute('aria-current') : null, group: grp ? grp.textContent.replace(/\s+/g, ' ').trim() : '', entry: entry ? entry.getAttribute('aria-current') : null,
				over: document.documentElement.scrollWidth - innerWidth };
		});
		check('admin: the page has its heading, 4 lines of description, 24 h checked, the mask box checked, one Export button',
			/Export/.test(pg.h1) && pg.about === 4 && pg.w24 === true && pg.w7 && pg.mask === true && pg.buttons === 1, JSON.stringify(pg));
		check('admin: Export is under Health in the side menu (marked as current), a tab after Change history, marked as the current page', pg.link && pg.current === 'page' && pg.entry === 'page' && /Change history.*Export/i.test(pg.group), JSON.stringify(pg));

		const a = await download(page);
		check('Export downloads bot-guard-export-YYYYMMDD-HHMM.json', /^bot-guard-export-\d{8}-\d{4}\.json$/.test(a.name), a.name);
		check('the file is valid JSON with every top-level key', a.json !== null && JSON.stringify(Object.keys(a.json)) === JSON.stringify(KEYS), a.json ? Object.keys(a.json).join(',') : 'not JSON');
		const ips = a.json ? looseIpv4(a.json) : ['not JSON'];
		check('by default the file is masked (24 h, masked: true) and holds no full IPv4 address outside the User-Agents (none not after "/" or a letter)', a.json && a.json.meta.window === '24h' && a.json.meta.masked === true && ips.length === 0
			&& a.text.indexOf('203.0.113.x') >= 0, ips.slice(0, 5).join(' '));
		check('the file holds the settings and the snapshot\'s reports', a.json && a.json.settings.values.secret.value === '[redacted]' && a.json.reports.snapshot.available === true
			&& a.json.reports.top_lists.ips.length > 0 && a.json.settings.rules.count >= 1);
		const after = await page.evaluate(() => { const b = document.querySelector('[data-export=submit]'); return { disabled: b.disabled, busy: b.classList.contains('gp-btn-busy'), url: location.search }; });
		check('after the download the page stays and the button is usable again (the form is not locked)', !after.disabled && !after.busy && /r=export/.test(after.url), JSON.stringify(after));

		await page.check('input[name=window][value="7d"]');
		await page.uncheck('input[type=checkbox][name=mask]');
		const b = await download(page);
		check('7 days, box cleared: an unmasked file of the 7-day window with the full addresses', b.json && b.json.meta.window === '7d' && b.json.meta.masked === false
			&& b.json.reports.per_hour.window === '7d' && b.json.reports.per_hour.hours.length > 24 && /"203\.0\.113\.5"/.test(b.text), b.json ? JSON.stringify(b.json.meta) : 'not JSON');
		check('masking leaves the User-Agents as they are: the same User-Agent top list in the masked and the unmasked file', a.json && b.json
			&& a.json.reports.top_lists.user_agents.length > 0 && JSON.stringify(a.json.reports.top_lists.user_agents) === JSON.stringify(b.json.reports.top_lists.user_agents));

		// No CSRF token, and a wrong one: the page with the error, no file.
		for (const [label, form] of [['without the CSRF token', { window: '24h', mask: '1' }], ['with a wrong CSRF token', { csrf: 'x'.repeat(64), window: '24h', mask: '1' }]]) {
			const r = await ctx.request.post(ROOT + '?r=export', { form, maxRedirects: 0 });
			const body = await r.text();
			const h = r.headers();
			check('a POST ' + label + ' is refused: no file, the page with "The request was not valid"', !h['content-disposition'] && /text\/html/.test(h['content-type'] || '')
				&& body.indexOf('The request was not valid') >= 0 && body.indexOf('"export_format_version"') < 0, r.status() + ' ' + (h['content-type'] || '') + ' ' + (h['content-disposition'] || ''));
		}

		// Change history: one line per export, with the window and masked yes / no.
		await page.goto(ROOT + '?r=audit&event=export_downloaded');
		const aud = await page.locator('main').textContent();         // the exact record is behind each row (closed)
		check('Change history has "Export downloaded" for both exports (24h masked yes, 7d masked no)', (await page.locator('main [data-aud=event]').allTextContents()).filter((t) => t === 'export_downloaded').length >= 2 && /Export downloaded/.test(await page.locator('main').innerText())
			&& /24h/.test(aud) && /7d/.test(aud) && /yes/.test(aud) && /no/.test(aud), aud.slice(0, 300));
		await ctx.close();
	}

	// ------------------------------------------------------------------ a non-administrator
	if (OPUSER && OPPASS) {
		const { ctx, page } = await login(browser, OPUSER, OPPASS);
		await page.goto(ROOT + '?r=dashboard');
		check('operator: no Export in the menu', (await page.locator('a[href$="r=export"]').count()) === 0);
		const g = await page.goto(ROOT + '?r=export');
		check('operator: the Export page answers 403', g.status() === 403, String(g.status()));
		await page.goto(ROOT + '?r=account');
		const tok = await page.locator('input[name=csrf]').first().getAttribute('value');
		const r = await ctx.request.post(ROOT + '?r=export', { form: { csrf: tok || '', window: '24h', mask: '0' }, maxRedirects: 0 });
		const body = await r.text();
		check('operator: a POST with the operator\'s own valid token answers 403 and sends no file', r.status() === 403 && !r.headers()['content-disposition'] && body.indexOf('"export_format_version"') < 0,
			r.status() + ' ' + (r.headers()['content-disposition'] || ''));
		await ctx.close();
	}

	// ------------------------------------------------------------------ screenshots: 375 and 1280 px, light and dark
	for (const v of [{ w: 375, h: 812 }, { w: 1280, h: 900 }]) {
		for (const scheme of ['light', 'dark']) {
			const { ctx, page } = await login(browser, USER, PASS, { viewport: { width: v.w, height: v.h }, colorScheme: scheme, deviceScaleFactor: SHOTS ? 2 : 1 });
			await page.goto(ROOT + '?r=export');
			const o = await page.evaluate(() => ({ over: document.documentElement.scrollWidth - innerWidth }));
			check('the page at ' + v.w + ' px (' + scheme + '): no horizontal scroll', o.over <= 1, JSON.stringify(o));
			if (SHOTS) {
				// The whole page in one picture: the viewport is made as tall as the page, so the sticky Save bar and anything fixed to the
				// bottom of the screen sit at the end (where a phone shows them after scrolling down) instead of over the middle of the capture.
				const full = await page.evaluate(() => document.documentElement.scrollHeight);
				await page.setViewportSize({ width: v.w, height: Math.max(v.h, full) });
				await page.screenshot({ path: SHOTS + '/export-' + v.w + '-' + scheme + '.png' });
			}
			await ctx.close();
		}
	}
	check('no console error or page error on the Export page', problems.length === 0, problems.slice(0, 3).join(' | '));
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' export check(s)' : 'OK: panel export test passed.');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
