#!/usr/bin/env node
// Run by scripts/panel-quickmenu-test.sh:  node scripts/panel-quickmenu-test.js <INDEX_URL> <user> <password> [screenshot-dir]
const { chromium } = require('playwright');

const [ROOT, USER, PASS, SHOTS] = process.argv.slice(2);
if (!ROOT || !USER || !PASS) { console.error('Usage: node panel-quickmenu-test.js INDEX_URL USER PASSWORD [SHOTS]'); process.exit(2); }
let passed = 0, failed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

const login = async (page) => {
	await page.goto(ROOT);
	await page.fill('input[name=username],input[name=user]', USER); await page.fill('input[type=password]', PASS);
	await page.click('button[type=submit]'); await page.waitForLoadState('networkidle');
};
const top = async (page, tab) => {
	await page.goto(ROOT + '?r=dashboard&view=details');
	await page.evaluate(() => { let e = document.querySelector('#dash-top'); while (e) { if (e.tagName === 'DETAILS') { e.open = true; } e = e.parentElement; } });
	if (tab) { await page.click('#dash-top [data-tab=' + tab + ']'); }
};
const ready = (page) => page.waitForFunction(() => { const d = document.getElementById('g-qm'); return d.open && d.querySelector('[data-qm-root]') && !d.hasAttribute('aria-busy'); });
// Where the menu is, and whether anything of it or of its row is out of sight.
const geo = (page) => page.evaluate(() => {
	const d = document.getElementById('g-qm'), r = d.getBoundingClientRect(), id = d.querySelector('[data-qm-root]').getAttribute('data-qm-root');
	const b = Array.from(document.querySelectorAll('a[data-qm]')).find((x) => x.getAttribute('data-qm') === id && x.getClientRects().length), row = b.closest('tr').getBoundingClientRect();
	const body = d.querySelector('[data-qm-body]'), bar = document.querySelector('.g-top').getBoundingClientRect().bottom;
	const last = Array.from(body.querySelectorAll('.g-qm-o, .g-qm-more > summary')).filter((x) => x.checkVisibility()).pop();
	last.scrollIntoView({ block: 'nearest' });
	const l = last.getBoundingClientRect(), hit = document.elementFromPoint(l.left + 20, l.top + l.height / 2);
	const sc = body.querySelector('[data-qm-scroll]'); sc.scrollTop = 0;
	return { id: id, l: r.left, t: r.top, r: r.right, b: r.bottom, W: document.documentElement.clientWidth, H: innerHeight, rt: row.top, rb: row.bottom, bar: bar, last: !!hit && last.contains(hit), y: Math.round(pageYOffset), side: document.documentElement.scrollWidth <= innerWidth };
});
const whole = (g) => g.l >= -1 && g.t >= -1 && g.r <= g.W + 1 && g.b <= g.H + 1 && g.last && g.side;
const clear = (g) => g.b <= g.rt + 1 || g.t >= g.rb - 1;

(async () => {
	const browser = await chromium.launch();
	for (const w of [1440, 360]) {
		const phone = w < 768, N = w + ' px: ';
		const ctx = await browser.newContext({ viewport: { width: w, height: 900 }, isMobile: phone, hasTouch: phone, deviceScaleFactor: SHOTS ? 2 : 1 });
		const page = await ctx.newPage(), errs = [];
		page.on('pageerror', (e) => errs.push(e.message)); page.on('console', (m) => { if (m.type() === 'error') { errs.push(m.text()); } });
		const y = () => page.evaluate(() => Math.round(pageYOffset)), focus = () => page.evaluate(() => document.activeElement.getAttribute('data-qm') || document.activeElement.id || document.activeElement.className);
		await login(page);
		await top(page);
		const links = page.locator('#dash-top table[data-top=ips] a[data-qm]'), n = await links.count();
		check(N + 'every row has the button', n >= 5, String(n));
		// Every row, with the row at the top, in the middle and at the bottom of the window.
		let free = -1;        // the last row whose address has no override yet: the sample's time of day decides which addresses are in the list
		for (let i = 0; i < n; i++) {
			for (const block of (i === 0 || i === n - 1) ? ['start', 'center', 'end'] : ['center']) {
				await links.nth(i).evaluate((e, b) => { e.scrollIntoView({ block: b }); if (b === 'start') { scrollBy(0, -90); } if (b === 'end') { scrollBy(0, 80); } }, block);
				const y0 = await y();
				await links.nth(i).click(); await ready(page);
				if (!(await page.locator('#g-qm [data-qm-is]').count())) { free = i; }
				const g = await geo(page), at = N + 'row ' + (i + 1) + ' of ' + n + ' (' + block + '): ';
				check(at + 'the whole menu is on screen, its last choice can be reached', whole(g), JSON.stringify(g));
				check(at + 'it does not cover its own row', clear(g) && g.rt >= g.bar - 1 - (phone ? 0 : 200), JSON.stringify(g));
				if (phone) { check(at + 'it is a sheet at the bottom, as wide as the screen', g.l <= 1 && g.r >= g.W - 1 && Math.abs(g.b - g.H) <= 1, JSON.stringify(g)); }
				else { check(at + 'it is next to the row and the page did not move', Math.min(Math.abs(g.t - g.rb), Math.abs(g.rt - g.b)) <= 12 && g.y === y0, JSON.stringify(g) + ' ' + y0); }
				check(at + 'the focus is on its title', (await focus()) === 'g-qm-t');
				if (SHOTS && block === 'center' && (i === 0 || i === n - 1)) { await page.screenshot({ path: SHOTS + '/menu-' + w + '-' + (i ? 'last' : 'first') + '.png' }); }
				await page.keyboard.press('Escape'); await page.waitForTimeout(60);        // the dialog's close event comes a moment later
				check(at + 'Esc closes it, the page is where it was, the focus is back on the button', !(await page.evaluate(() => document.getElementById('g-qm').open)) && (await y()) === y0 && (await focus()) === g.id, y0 + ' ' + (await y()) + ' ' + (await focus()));
			}
		}

		// Keyboard only, on the last row that has no override (one that has one offers to remove it first, and folds the choices).
		check(N + 'a row without an override is there', free >= 0);
		const last = links.nth(free), id = await last.getAttribute('data-qm');
		await last.evaluate((e) => { e.scrollIntoView({ block: 'center' }); e.focus({ preventScroll: true }); });
		const y1 = await y();
		await page.keyboard.press('Enter'); await ready(page);
		await page.keyboard.press('ArrowDown');
		check(N + 'the arrow keys move through the choices', /g-qm-o/.test(await focus()), await focus());
		await page.keyboard.press('End');
		check(N + 'End goes to the last choice', await page.evaluate(() => document.activeElement.parentElement.getAttribute('data-qm-step') === 'custom'));
		let out = false;
		for (let i = 0; i < 25; i++) { await page.keyboard.press('Tab'); out = out || await page.evaluate(() => document.activeElement !== document.body && !document.getElementById('g-qm').contains(document.activeElement)); }
		check(N + 'Tab stays in the menu', !out);
		await page.locator('#g-qm button[value="challenge:3600"]').focus();
		await page.keyboard.press('Enter');
		await page.waitForSelector('#g-qm [data-qm-msg]'); await ready(page);
		const g1 = await geo(page);
		check(N + 'the answer is in the same place, with Undo, and has the focus', /JS challenge for 1 hour/.test(await page.innerText('#g-qm [data-qm-msg]')) && (await page.locator('#g-qm [data-undo]').count()) === 1 && /g-qm-msg/.test(await focus()) && whole(g1) && clear(g1), JSON.stringify(g1));
		check(N + 'the page did not reload' + (phone ? '' : ' or move'), page.url().indexOf('r=dashboard') > 0 && (phone || (await y()) === y1));
		await page.click('#g-qm [data-undo] button'); await page.waitForFunction(() => /Undone/.test((document.querySelector('#g-qm [data-qm-msg]') || {}).textContent || ''));
		check(N + 'Undo answers in the same place too and the choices are back', (await page.locator('#g-qm button[value="deny:900"]').isVisible()));

		// Permanently: the list, a new list, the remembered choice, and what the menu says afterwards.
		await page.click('#g-qm [data-qm-step=perm] > summary');
		const name = page.locator('#g-qm [data-qm-new]');
		check(N + 'permanently: the list is picked first; no name is asked for', (await page.locator('#g-qm [data-qm-pick]').isVisible()) && !(await name.isVisible()));
		if (SHOTS) { await page.waitForTimeout(100); await page.screenshot({ path: SHOTS + '/menu-' + w + '-perm.png' }); }
		// The title stays whole and in place while the choices scroll under it.
		const heads = await page.evaluate(() => {
			const d = document.getElementById('g-qm'), h = d.querySelector('.g-qm-h'), s = d.querySelector('[data-qm-scroll]'), out = [];
			const look = () => {
				const t = document.getElementById('g-qm-t').getBoundingClientRect(), p = d.querySelector('[data-qm-day]').getBoundingClientRect(), r = d.getBoundingClientRect(), o = s.getBoundingClientRect();
				const seen = (b, y) => { const e = document.elementFromPoint(b.left + 20, y); return !!e && h.contains(e); };
				out.push({ top: Math.round(t.top - r.top), whole: t.top >= r.top && seen(t, t.top + 2) && seen(t, t.bottom - 2) && seen(p, p.top + 2) && seen(p, p.bottom - 2), under: o.top >= h.getBoundingClientRect().bottom - 1, close: d.querySelector('[data-qm-close]').contains(document.elementFromPoint(r.right - 24, r.top + 24)) });
			};
			look(); s.scrollTop = Math.round((s.scrollHeight - s.clientHeight) / 2); look(); s.scrollTop = s.scrollHeight; look();
			const max = s.scrollTop; s.scrollTop = 0;
			d.querySelector('[data-qm-body]').scrollTop = 50;
			return { out: out, max: max, other: d.querySelector('[data-qm-body]').scrollTop + d.scrollTop };
		});
		check(N + 'permanently: the choices scroll, the title above them stays whole and in place', heads.max > 0 && heads.other === 0 && heads.out.every((o) => o.whole && o.under && o.close && o.top === heads.out[0].top), JSON.stringify(heads));
		if (SHOTS) { await page.evaluate(() => { const s = document.querySelector('#g-qm [data-qm-scroll]'); s.scrollTop = s.scrollHeight; }); await page.waitForTimeout(100); await page.screenshot({ path: SHOTS + '/menu-' + w + '-perm-scrolled.png' }); await page.evaluate(() => { document.querySelector('#g-qm [data-qm-scroll]').scrollTop = 0; }); }
		await page.selectOption('#g-qm [data-qm-pick]', '+');
		check(N + 'permanently: "a new list" asks for its name', (await name.isVisible()) && await page.evaluate(() => document.activeElement.name === 'name'));
		await page.fill('#g-qm input[name=name]', 'By hand ' + w);
		await page.click('#g-qm button[value=perm]'); await page.waitForSelector('#g-qm [data-qm-msg]'); await ready(page);
		check(N + 'permanently: blocked, on the new list', (await page.innerText('#g-qm [data-qm-msg]')).indexOf('Blocked permanently, on the new list “By hand ' + w + '”.') >= 0, await page.innerText('#g-qm [data-qm-msg]'));
		const g2 = await geo(page);
		check(N + 'permanently: the answer is on screen and the row too', whole(g2) && clear(g2), JSON.stringify(g2));
		if (SHOTS) { await page.waitForTimeout(100); await page.screenshot({ path: SHOTS + '/menu-' + w + '-done.png' }); }
		await page.click('#g-qm [data-qm-close]'); await page.waitForTimeout(60);
		check(N + 'the close button works, and the page is where it was', !(await page.evaluate(() => document.getElementById('g-qm').open)) && (await y()) === y1 && (await focus()) === id);
		await last.click(); await ready(page);
		check(N + 'opened again: it says that it is blocked and on which list, and offers to take it off', /Blocked permanently/.test(await page.innerText('#g-qm [data-qm-now]')) && (await page.locator('#g-qm button[value="deny:900"]').isVisible()) === false);
		if (SHOTS) { await page.waitForTimeout(100); await page.screenshot({ path: SHOTS + '/menu-' + w + '-blocked.png' }); }
		await page.click('#g-qm button[value=unlist]'); await page.waitForSelector('#g-qm [data-qm-msg]'); await ready(page);
		check(N + 'taken off the list, with Undo', /No longer on the blocklist/.test(await page.innerText('#g-qm [data-qm-msg]')) && (await page.locator('#g-qm [data-undo]').count()) === 1);
		await page.click('#g-qm [data-qm-more] > summary');
		check(N + 'the list picked last is offered first', (await page.locator('#g-qm [data-qm-pick]').inputValue()) === 'by-hand-' + w);
		await page.mouse.click(phone ? 180 : 20, phone ? 5 : 890);
		check(N + 'a click outside closes it', !(await page.evaluate(() => document.getElementById('g-qm').open)));

		// The answer does not come.
		await page.route(/part=1/, (r) => r.abort());
		await last.click(); await page.waitForSelector('#g-qm [role=alert]');
		check(N + 'no answer: it says so and links to the page', (await page.locator('#g-qm [role=alert] a').getAttribute('href')).indexOf('act=') > 0);
		await page.keyboard.press('Escape'); await page.unroute(/part=1/);
		errs.splice(0, errs.length, ...errs.filter((e) => !/ERR_FAILED/.test(e)));

		// Devices.
		await top(page, 'devices');
		const dev = page.locator('#dash-top table[data-top=devices] a[data-qm]').last();
		await dev.evaluate((e) => e.scrollIntoView({ block: 'center' })); await dev.click(); await ready(page);
		const g3 = await geo(page);
		check(N + 'a device: no "Permanently", on screen, its row visible', (await page.locator('#g-qm [data-qm-step=perm]').count()) === 0 && whole(g3) && clear(g3), JSON.stringify(g3));
		await page.keyboard.press('Escape');

		// Live: the details of a row have the same menu.
		await page.goto(ROOT + '?r=live&minutes=60');
		const open = page.locator('.gp-live-open').first();
		if (await open.waitFor({ timeout: 15000 }).then(() => true, () => false)) {
			await open.click();
			const q = page.locator('#live-drawer a[data-qm]').first();
			await q.scrollIntoViewIfNeeded(); await q.click(); await ready(page);
			const box = await page.locator('#g-qm').boundingBox();
			check(N + 'Live: the same menu, on screen, usable over the details', box.x >= -1 && box.y >= -1 && box.x + box.width <= w + 1 && box.y + box.height <= 901 && await page.evaluate(() => { const o = document.querySelector('#g-qm .g-qm-more > summary, #g-qm .g-qm-o'), r = o.getBoundingClientRect(); return o.contains(document.elementFromPoint(r.left + 20, r.top + 10)); }), JSON.stringify(box));
			if (SHOTS) { await page.emulateMedia({ colorScheme: 'dark' }); await page.waitForTimeout(400); await page.screenshot({ path: SHOTS + '/menu-' + w + '-live-dark.png' }); }
			await page.keyboard.press('Escape');
			check(N + 'Live: Esc closes the menu, not the details behind it', (await page.locator('#live-drawer').isVisible()) && !(await page.evaluate(() => document.getElementById('g-qm').open)));
		} else { check(N + 'Live: a row can be opened', false); }
		check(N + 'no script error', errs.length === 0, errs.slice(0, 3).join(' | '));
		await ctx.close();
	}

	// Without JavaScript: the button is a link to the menu as a page, and an action answers there.
	const ctx = await browser.newContext({ viewport: { width: 1024, height: 800 }, javaScriptEnabled: false });
	const page = await ctx.newPage();
	await login(page); await page.goto(ROOT + '?r=dashboard&view=details');
	const href = await page.locator('#dash-top a[data-qm]').last().getAttribute('href');
	await page.goto(ROOT.replace(/index\.php$/, '') + href);
	await page.locator('button[value="deny:900"]').click();
	check('no script: the action answers on the same page, with Undo and the way back', /Blocked for 15 minutes/.test(await page.innerText('[data-qm-msg]')) && (await page.locator('.g-lnk[href*="r=dashboard"]').count()) === 1);
	await page.click('[data-undo] button');
	check('no script: Undo', /Undone/.test(await page.innerText('[data-qm-msg]')));
	await browser.close();
	console.log('\n' + passed + ' passed, ' + failed + ' failed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
