#!/usr/bin/env node
// Every table of the panel: each header's text is measured against its column, and each column's header and cells are
// aligned the same way. Run by scripts/panel-tables-test.sh:
//
//   node scripts/panel-tables-test.js <BASE_URL> <panel-path> <user> <password> <response logging 0|1>
//
// Each table also ends inside its card, or inside a box in it that scrolls.
//
// Widths 1024, 1280, 1440, 1650 and 1920 px; phones 360 and 390 px, light and dark (no sideways page scroll, headers that
// are shown still fit). Also: the Live table's columns by width, the time zone label shown once, and the Rules page's
// priority beside a long rule name.
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, CAPTURE] = process.argv.slice(2);
if (!BASE || !USER || !PASS) { console.error('Usage: node panel-tables-test.js BASE_URL PANEL_PATH USER PASSWORD 0|1'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const WIDTHS = [1024, 1280, 1440, 1650, 1920];
const PHONES = [360, 390];
// TEST_VIEWS (scripts/panel-tables-test.sh --part): run only these parts, comma separated: desktop, phones. Unset: all of them.
const PARTS = ['desktop', 'phones'];
const ONLY = process.env.TEST_VIEWS ? process.env.TEST_VIEWS.split(',') : PARTS;
if (ONLY.some((o) => PARTS.indexOf(o) < 0)) { console.error('TEST_VIEWS: ' + ONLY.join(',') + ' (known: ' + PARTS.join(', ') + ')'); process.exit(2); }
const PAGES = ['dashboard', 'dashboard&view=details', 'dashboard&view=cases', 'logs', 'logs&view=groups', 'identity&id=203.0.113.5', 'live&minutes=60', 'rules', 'geo',
	'geo&test=1&ip=203.0.113.7', 'iplists', 'iplists&test=1&ip=203.0.113.7', 'iplists&list=hosting-ranges', 'iplists&new_feed=1&preset=cloudflare#ipl-feeds', 'replay&run=1&days=2',
	'autopilot', 'models', 'settings', 'captcha', 'captcha_try', 'captcha_reach', 'config_file', 'jobs', 'jobs&job=verify', 'labels', 'update', 'users', 'audit', 'overrides', 'export', 'account'];
// Every one of these must be found with its header shown (desktop widths), so that no table is skipped without anyone noticing.
const EXPECT = ['[data-dash=hour-table]', '[data-dash=families]', '.gp-dready', '[data-top]', '.g-vrows', '[data-logs=table]', '[data-tr=groups-table]', '.gp-live-grid',
	'.g-rtable', '[data-ipl=lists-table]', '[data-ipl=feeds-table]', '[data-cfg=keys]', '[data-try-shapes]', '[data-labels-table]', '[data-clf-label-table]', '[data-clf-gates]', '[data-clf-confusion]', '[data-case-rows]', '[data-job-runs]',
	'[data-users=table]', '#update-history table', '#job-health table', '[data-ipl=not-accepted] table', '.gp-table-wrap table.g-stackt'];
if (process.env.TABLES_REDIS === '1') { EXPECT.push('[data-case-scale] table'); }
let failed = 0, passed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

// Runs in the page. Returns { tables: [{key, matches: [selectors], issues: [..]}] } for every table with a shown header.
function measure(expect) {
	const shown = (e) => e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
	const hiddenText = (e) => !!e.closest('.sr-only, [hidden]');
	// The rectangles of what is drawn inside a cell: its text and its boxes (badges, buttons, fields, icons).
	const drawn = (cell) => {
		const out = [];
		const walk = (n) => {
			if (n.nodeType === 3) {
				if (!n.textContent.trim()) { return; }
				const r = document.createRange(); r.selectNodeContents(n);
				Array.from(r.getClientRects()).forEach((b) => { if (b.width > 0.5) { out.push(b); } });
				return;
			}
			if (n.nodeType !== 1) { return; }
			const cs = getComputedStyle(n);
			if (cs.display === 'none' || cs.visibility === 'hidden' || n.classList.contains('sr-only') || (cs.position === 'absolute' && n.getBoundingClientRect().width <= 1) || cs.position === 'fixed') { return; }
			if (n !== cell && (/^(svg|img|input|select|button|textarea)$/i.test(n.tagName) || ((cs.backgroundColor !== 'rgba(0, 0, 0, 0)' || cs.backgroundImage !== 'none' || parseFloat(cs.borderLeftWidth) > 0) && cs.display !== 'inline') || cs.backgroundImage !== 'none')) {
				const b = n.getBoundingClientRect(); if (b.width > 0.5) { out.push(b); }
				return;
			}
			if (cs.position === 'absolute') { return; }
			// Text cut by an ellipsis: the box that cuts it counts, not the text's full length.
			if (n !== cell && cs.overflowX === 'hidden' && n.scrollWidth > n.clientWidth) { out.push(n.getBoundingClientRect()); return; }
			Array.from(n.childNodes).forEach(walk);
		};
		walk(cell);
		return out;
	};
	const union = (rs) => rs.length ? { l: Math.min(...rs.map((r) => r.left)), r: Math.max(...rs.map((r) => r.right)), rs: rs } : null;
	const align = (e) => {
		const cs = getComputedStyle(e), rtl = cs.direction === 'rtl', a = cs.textAlign;
		if (a === 'start') { return rtl ? 'right' : 'left'; }
		if (a === 'end') { return rtl ? 'left' : 'right'; }
		return a === '-webkit-auto' ? 'left' : a.replace('-webkit-', '');
	};
	const content = (c) => { const b = c.getBoundingClientRect(), s = getComputedStyle(c); return { l: b.left + parseFloat(s.borderLeftWidth) + parseFloat(s.paddingLeft), r: b.right - parseFloat(s.borderRightWidth) - parseFloat(s.paddingRight), w: b.width }; };
	const grid = (rows) => {
		const taken = [];
		return Array.from(rows).map((tr, y) => {
			let x = 0;
			return Array.from(tr.cells).map((c) => {
				while (taken[y] && taken[y][x]) { x++; }
				const at = x;
				for (let dy = 0; dy < (c.rowSpan || 1); dy++) { taken[y + dy] = taken[y + dy] || []; for (let dx = 0; dx < c.colSpan; dx++) { taken[y + dy][at + dx] = true; } }
				x += c.colSpan;
				return { c: c, x: at };
			});
		});
	};
	const tables = [];
	Array.from(document.querySelectorAll('table')).forEach((t) => {
		if (!shown(t) || !t.tHead || !shown(t.tHead) || t.tHead.getBoundingClientRect().height <= 2) { return; }
		const key = Array.from(t.attributes).filter((a) => a.name.indexOf('data-') === 0).map((a) => a.name).join(' ') || t.className || (t.closest('[id]') || { id: '?' }).id;
		const matches = expect.filter((s) => t.matches(s));
		const issues = [];
		const body = grid(Array.from(t.tBodies).reduce((a, b) => a.concat(Array.from(b.rows)), [])).flat().filter((e) => e.c.colSpan === 1 && shown(e.c));
		grid(t.tHead.rows).flat().forEach((h) => {
			const th = h.c;
			if (!shown(th)) { return; }
			const box = content(th);
			const u = union(drawn(th));
			if (!u) { return; }
			const name = (th.innerText || '').trim().split('\n')[0].slice(0, 30);
			const textNodes = [];
			const walker = document.createTreeWalker(th, NodeFilter.SHOW_TEXT);
			for (let n = walker.nextNode(); n; n = walker.nextNode()) {
				if (!n.textContent.trim() || hiddenText(n.parentElement) || !shown(n.parentElement) || n.parentElement.closest('button, [role=tooltip]')) { continue; }
				const r = document.createRange(); r.selectNodeContents(n);
				textNodes.push(...Array.from(r.getClientRects()));
			}
			if (textNodes.length && Math.max(...textNodes.map((r) => r.top)) - Math.min(...textNodes.map((r) => r.top)) > 6) { issues.push('"' + name + '": header on more than one line'); }
			const over = Math.max(box.l - u.l, u.r - box.r, th.scrollWidth - th.clientWidth - 1);
			if (over > 1) { issues.push('"' + name + '": header ' + Math.ceil(over) + ' px wider than its column (' + Math.round(box.r - box.l) + ' px)'); }
			if (th.colSpan !== 1 || !textNodes.length) { return; }
			const ha = align(th);
			const tu = union(textNodes);
			if (ha === 'left' && tu.l - box.l > 4) { issues.push('"' + name + '": left-aligned header starts ' + Math.round(tu.l - box.l) + ' px in'); }
			if (ha === 'right' && box.r - u.r > 4) { issues.push('"' + name + '": right-aligned header ends ' + Math.round(box.r - u.r) + ' px short'); }
			const bad = {};
			body.filter((e) => e.x === h.x).forEach((e) => {
				const td = e.c, ca = align(td), cu = union(drawn(td)), cb = content(td);
				if (!cu) { return; }
				if (ca !== ha) { bad.align = 'cells are ' + ca + ', header ' + ha; return; }
				if (getComputedStyle(td).direction === 'rtl') { return; }
				const gap = ha === 'right' ? cb.r - cu.r : (ha === 'center' ? Math.abs((cu.l + cu.r) / 2 - (cb.l + cb.r) / 2) : cu.l - cb.l);
				if (gap > 8) { bad.gap = 'a ' + ha + ' value sits ' + Math.round(gap) + ' px off the column edge ("' + (td.innerText || '').trim().slice(0, 20) + '")'; }
			});
			Object.values(bad).forEach((m) => issues.push('"' + name + '": ' + m));
		});
		// The table ends inside its card (2026.12.35), or inside a box in it that scrolls or cuts: never over the next card.
		const tr = t.getBoundingClientRect();
		for (let e = t.parentElement; e && e !== document.body; e = e.parentElement) {
			if (getComputedStyle(e).overflowX !== 'visible') { break; }
			if (!e.matches('.g-card, .gp-card, .g-mbox')) { continue; }
			const cr = e.getBoundingClientRect(), out = Math.max(tr.right - cr.right, cr.left - tr.left);
			if (out > 1) { issues.push('the table ends ' + Math.round(out) + ' px outside its card (' + Math.round(cr.width) + ' px)'); }
			break;
		}
		tables.push({ key: key, matches: matches, issues: issues });
	});
	return tables;
}

(async () => {
	const browser = await chromium.launch();
	const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1 });
	const page = await ctx.newPage();
	const errors = [];
	page.on('pageerror', (e) => errors.push(e.message));
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', USER);
	await page.fill('input[name=password]', PASS);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
	const seen = new Set();
	const tag = 'logging ' + (CAPTURE === '1' ? 'on' : 'off');
	// Open everything that holds a table: <details> sections, then each tab in turn.
	const each = async (label, run) => {
		await page.evaluate(() => { document.querySelectorAll('main details:not(.g-rowm):not(.gp-live-menu)').forEach((d) => { if (d.querySelector('table')) { d.open = true; } }); });
		const tabs = await page.locator('main [role=tab][data-tab]').evaluateAll((els) => els.map((e) => e.getAttribute('data-tab')));
		if (!tabs.length) { await run(label); return; }
		for (const name of tabs) {
			await page.locator('main [role=tab][data-tab="' + name + '"]').first().click().catch(() => {});
			await run(label + ' [' + name + ']');
		}
	};
	const settle = () => page.waitForTimeout(120);
	const sweep = async (label) => {
		for (const w of WIDTHS) {
			await page.setViewportSize({ width: w, height: 900 });
			await settle();
			const tables = await page.evaluate(measure, EXPECT);
			tables.forEach((t) => {
				t.matches.forEach((m) => seen.add(m));
				check(tag + ' ' + label + ' ' + w + ' px, table ' + t.key, t.issues.length === 0, t.issues.slice(0, 6).join('; '));
			});
		}
	};
	const open = async (p) => {
		await page.setViewportSize({ width: 1280, height: 900 });
		await page.goto(ROOT + '?r=' + p);
		if (p.indexOf('live') === 0) { await page.waitForSelector('#live-rows .gp-live-row', { timeout: 8000 }).catch(() => {}); }
		await page.waitForTimeout(150);
	};
	if (ONLY.includes('desktop')) {
	for (const p of PAGES) {
		await open(p);
		await each(p, sweep);
	}
	// every case of the Overview's list, the replay result and the lines an IP list save did not accept
	await open('dashboard&view=cases');
	const cases = await page.locator('main a[href*="case="]').evaluateAll((els) => Array.from(new Set(els.map((e) => e.getAttribute('href')))).slice(0, 30));
	for (const href of cases) {
		await page.setViewportSize({ width: 1280, height: 900 });
		await page.goto(new URL(href, ROOT).href);
		await each('case ' + href.replace(/^.*case=/, ''), sweep);
	}
	await open('iplists&new=1&type=block');
	await page.locator('#ipl-editor input[name=name]').fill('Bad lines');
	await page.locator('#ipl-editor textarea[name=text]').fill('not-an-address\n10.0.0.0/4\n203.0.113.9\n');
	await Promise.all([page.waitForNavigation(), page.locator('#ipl-editor button[type=submit][value=save]').first().click()]);
	await sweep('IP list save with rejected lines');
	EXPECT.forEach((s) => check(tag + ': a table matching ' + s + ' was measured', seen.has(s)));

	// ---- Live: the header's columns by width, and the time zone once above the table
	await open('live&minutes=60');
	for (const w of WIDTHS) {
		await page.setViewportSize({ width: w, height: 900 });
		await settle();
		const lv = await page.evaluate(() => ({ cols: Array.from(document.querySelectorAll('.gp-live-head th')).filter((c) => c.offsetWidth > 0).map((c) => c.textContent.trim()),
			tz: (document.querySelector('.gp-live-table').innerText.match(/UTC\+03:30/g) || []).length, over: document.documentElement.scrollWidth - innerWidth,
			widths: Object.fromEntries(Array.from(document.querySelectorAll('.gp-live-head th')).map((c) => [c.getAttribute('data-col'), Math.round(c.getBoundingClientRect().width)])) }));
		check(tag + ' Live ' + w + ' px: the time zone once, above the table', lv.tz === 1, String(lv.tz));
		check(tag + ' Live ' + w + ' px: no sideways scroll', lv.over <= 1, String(lv.over));
		check(tag + ' Live ' + w + ' px: the HTTP column only with response logging', CAPTURE === '1' || lv.cols.indexOf('HTTP') < 0, lv.cols.join(', '));
		if (w >= 1650) { check(tag + ' Live ' + w + ' px: Request and Route / query get more room than Reason', lv.widths.req > lv.widths.rs && lv.widths.rq > lv.widths.rs, JSON.stringify(lv.widths)); }
	}

	// ---- Rules: the priority stays visible beside a long rule name
	for (const w of [1280, 1440]) {
		await open('rules');
		await page.setViewportSize({ width: w, height: 900 });
		await settle();
		const pr = await page.evaluate(() => Array.from(document.querySelectorAll('.g-rtable [data-rule-priority]')).map((e) => {
			const r = e.getBoundingClientRect(), c = e.closest('td').getBoundingClientRect(), hit = document.elementFromPoint(Math.min(r.right - 2, innerWidth - 1), r.top + r.height / 2);
			return { text: e.textContent.trim(), ok: r.width > 0 && e.scrollWidth <= e.clientWidth + 1 && r.left >= c.left - 1 && r.right <= c.right + 1 && (r.top > innerHeight || r.bottom < 0 || (!!hit && (hit === e || e.contains(hit)))) };
		}));
		check(tag + ' Rules ' + w + ' px: every priority is shown whole, the long-named rule included', pr.length >= 7 && pr.every((p) => p.ok) && pr.some((p) => /987/.test(p.text)), JSON.stringify(pr));
	}

	} // desktop

	// ---- phones: 360 and 390 px, light and dark
	for (const scheme of ONLY.includes('phones') ? ['light', 'dark'] : []) {
		await page.emulateMedia({ colorScheme: scheme });
		for (const w of PHONES) {
			for (const p of PAGES) {
				await page.setViewportSize({ width: w, height: 844 });
				await page.goto(ROOT + '?r=' + p);
				if (p.indexOf('live') === 0) { await page.waitForSelector('#live-rows .gp-live-row', { timeout: 8000 }).catch(() => {}); }
				await page.waitForTimeout(120);
				const over = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
				check(tag + ' phone ' + w + ' px ' + scheme + ' ' + p + ': no sideways page scroll', over <= 1, over + ' px');
				const tables = await page.evaluate(measure, EXPECT);
				tables.forEach((t) => {
					const fit = t.issues.filter((i) => /wider than its column|more than one line|outside its card/.test(i));
					check(tag + ' phone ' + w + ' px ' + scheme + ' ' + p + ', table ' + t.key, fit.length === 0, fit.slice(0, 6).join('; '));
				});
			}
		}
	}
	check(tag + ': no script error', errors.length === 0, errors.slice(0, 3).join(' | '));
	await browser.close();
	console.log((failed ? 'FAILED' : 'OK') + ': panel table test (' + tag + '; ' + ONLY.join(', ') + '), ' + passed + ' passed, ' + failed + ' failed');
	process.exit(failed ? 1 : 0);
})();
