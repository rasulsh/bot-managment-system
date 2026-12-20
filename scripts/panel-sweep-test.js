#!/usr/bin/env node
// Panel page sweep at tablet and small-laptop widths (Round 8 P1, 2026.11.50).
//
//   node scripts/panel-sweep-test.js <BASE_URL> <panel-path> <user> <password> [screenshot-dir]
//
// panel-layout-test.js checks every page at 1600 and 390 px. The widths in between are where a grid switches on before it has room
// (the Request log rows at 768 and 1024 px, the Live traffic rows at 1100-1400 px: ui-audit.md RA-1, RA-2). This sweep opens every
// page at 768 and 1024 px and checks, inside <main>:
//   - no horizontal page scroll;
//   - no column narrower than 30 px that holds text (a grid track or a table cell squeezed to nothing);
//   - no control (button, link button, input, select, textarea) outside the box that clips it, or outside the screen (unless it sits in
//     a box that scrolls sideways and is itself on the screen: a wide table in its card, 2026.12.17);
//   - every visible form control has an accessible name: a <label> that labels it (el.labels), aria-label or aria-labelledby (RA-5:
//     a help button inside the <label> used to take the label for itself).
// Exit code 1 when any check fails.
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, SHOTS] = process.argv.slice(2);
if (!BASE || !USER || !PASS) { console.error('Usage: node panel-sweep-test.js BASE_URL PANEL_PATH USER PASSWORD [SHOT_DIR]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const WIDTHS = [768, 1024, 1280];
// Every page of the menu, the sub-pages and the filtered views the layout test opens.
const PAGES = ['dashboard', 'live&minutes=60', 'logs', 'logs&act=403,429&act_op=not&ua=curl&ua_op=not&cc=ir', 'identity&id=203.0.113.5', 'overrides',
	'rules', 'rules&new=1', 'iplists', 'iplists&new=1&type=block', 'iplists&test=1&ip=203.0.113.7', 'iplists&new_feed=1&preset=cloudflare', 'geo',
	'models', 'replay', 'labels', 'jobs', 'jobs&job=verify', 'update', 'settings', 'config_file', 'users', 'audit', 'export', 'account', 'no-such-page'];
let failed = 0;
const check = (name, ok, extra) => { if (ok) { console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

const probe = () => {
	const main = document.querySelector('main');
	const vw = document.documentElement.clientWidth;
	// Visually hidden (the screen-reader-only pattern: a 1 px box that clips; the Request log's column header row was one while its rows
	// were stacked, 2026.11.54 to 2026.12.16) is not a column anyone sees: what is inside it is not measured.
	const srOnly = (el) => { for (let a = el; a && a !== document.body; a = a.parentElement) { const s = getComputedStyle(a); if (s.position === 'absolute' && s.clip === 'rect(0px, 0px, 0px, 0px)') { return true; } if ((s.clip !== 'auto' && s.clip !== '') || s.clipPath === 'inset(50%)') { const r = a.getBoundingClientRect(); if (r.width <= 1 && r.height <= 1) { return true; } } } return false; };
	const visible = (el) => { const r = el.getBoundingClientRect(); if (r.width === 0 && r.height === 0) { return false; } const s = getComputedStyle(el); return s.visibility !== 'hidden' && s.display !== 'none' && !el.closest('[hidden]') && !srOnly(el); };
	const desc = (el) => { const t = (el.getAttribute('name') || el.getAttribute('data-nav') || el.id || el.className || el.tagName).toString(); return el.tagName.toLowerCase() + '[' + t.slice(0, 40) + ']'; };
	const out = { over: document.documentElement.scrollWidth - window.innerWidth, narrow: [], outside: [], unnamed: [] };
	if (!main) { return out; }
	// Narrow columns: the children of a grid container, and table cells, that hold text but are under 30 px wide.
	main.querySelectorAll('*').forEach((el) => {
		const p = el.parentElement;
		const isCell = el.tagName === 'TD' || el.tagName === 'TH';
		const inGrid = p && getComputedStyle(p).display.indexOf('grid') !== -1;
		if (!isCell && !inGrid) { return; }
		if (!visible(el)) { return; }
		const text = (el.innerText || '').trim();
		if (text.length < 3) { return; }
		const w = el.getBoundingClientRect().width;
		if (w < 30) { out.narrow.push(desc(el) + ' ' + Math.round(w) + 'px "' + text.slice(0, 20) + '"'); }
	});
	// Controls: inside the screen and inside every ancestor that clips (overflow hidden / clip). A scrolling box (auto / scroll) is fine:
	// its content can be reached.
	main.querySelectorAll('button, a.gp-btn, input:not([type=hidden]), select, textarea').forEach((el) => {
		if (!visible(el)) { return; }
		const r = el.getBoundingClientRect();
		// 2026.12.17 (Metis redo): a wide table scrolls sideways inside its card (table-responsive) instead of stacking into cards; a control
		// past the screen edge in such a box is reached by scrolling it, as long as the box itself is inside the screen.
		if (r.right > vw + 1 || r.left < -1) {
			let box = null;
			for (let a = el.parentElement; a && a !== main; a = a.parentElement) { const s = getComputedStyle(a); if (/auto|scroll/.test(s.overflowX) && a.scrollWidth > a.clientWidth + 1) { box = a; break; } }
			const bb = box ? box.getBoundingClientRect() : null;
			if (!bb || bb.right > vw + 1 || bb.left < -1) { out.outside.push(desc(el) + ' off screen ' + Math.round(r.left) + '..' + Math.round(r.right)); return; }
		}
		let rr = r;   // inside a box that scrolls sideways the control is reached by scrolling it: from there on, that box must not be clipped
		for (let a = el.parentElement; a && a !== document.body; a = a.parentElement) {
			const s = getComputedStyle(a);
			if (/auto|scroll/.test(s.overflowX) && a.scrollWidth > a.clientWidth + 1) { rr = a.getBoundingClientRect(); continue; }
			if (/hidden|clip/.test(s.overflowX)) {
				const b = a.getBoundingClientRect();
				if (rr.right > b.right + 1 || rr.left < b.left - 1) { out.outside.push(desc(el) + ' clipped by ' + desc(a) + ' ' + Math.round(r.right) + '>' + Math.round(b.right)); }
				break;
			}
		}
	});
	// Accessible names of the form controls (not hidden inputs, not buttons: a button names itself).
	main.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]), select, textarea').forEach((el) => {
		const lab = Array.prototype.slice.call(el.labels || []).some((l) => (l.innerText || '').trim() !== '');
		const aria = (el.getAttribute('aria-label') || '').trim() !== '' || (el.getAttribute('aria-labelledby') || '').split(/\s+/).some((id) => { const x = id && document.getElementById(id); return x && (x.textContent || '').trim() !== ''; });
		if (!lab && !aria) { out.unnamed.push(desc(el)); }
	});
	return out;
};

(async () => {
	const browser = await chromium.launch();
	const ctx = await browser.newContext({ viewport: { width: WIDTHS[0], height: 900 }, deviceScaleFactor: 1 });
	const page = await ctx.newPage();
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', USER);
	await page.fill('input[name=password]', PASS);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
	for (const w of WIDTHS) {
		await page.setViewportSize({ width: w, height: 900 });
		for (const p of PAGES) {
			await page.goto(ROOT + '?r=' + p);
			// open everything folded, so what is inside is measured too (details, every tab panel)
			await page.evaluate(() => {
				document.querySelectorAll('main details').forEach((d) => { d.open = true; });
			});
			const m = await page.evaluate(probe);
			const label = w + ' px ' + p.split('&')[0] + (p.indexOf('&') > 0 ? ' (' + p.split('&').slice(1, 3).join('&') + ')' : '');
			check(label + ': no horizontal page scroll', m.over <= 1, 'overflow ' + m.over + ' px');
			check(label + ': no text column under 30 px', m.narrow.length === 0, m.narrow.slice(0, 5).join('; '));
			check(label + ': every control inside its box and the screen', m.outside.length === 0, m.outside.slice(0, 5).join('; '));
			if (w === WIDTHS[WIDTHS.length - 1]) { check(label + ': every form control has a label', m.unnamed.length === 0, m.unnamed.length + ': ' + m.unnamed.slice(0, 8).join('; ')); }
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/sweep-' + w + '-' + p.split('&')[0] + (p.indexOf('&') > 0 ? '-sub' + PAGES.indexOf(p) : '') + '.png', fullPage: false }); }
		}
	}
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' check(s)' : 'OK: panel sweep at ' + WIDTHS.join(' / ') + ' px passed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
