// The card "Reading allowance" of the Autopilot page in the real panel (2026.12.43): Preview with data, Preview without data, and On, each at
// 360, 390, 1024 and 1440 px in light and dark. The lines of the list stand one under the other over the width of the card, nothing is wider
// than the page, and no text is cut. Run by panel-layout-test.sh --part allowance.
//   node panel-allowance-test.js BASE PATH USER PASS SCREENSHOT-DIR INSTALL-DIR
const fs = require('fs');
const { chromium } = require('playwright');
const [BASE, PANEL, USER, PASS, SHOTS, DIR] = process.argv.slice(2);
const ROOT = BASE + PANEL + '/index.php';
let failed = 0;
const check = (name, ok, extra) => { if (!ok) { failed++; } console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (ok || !extra ? '' : ' (' + extra + ')')); };
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
const now = Math.floor(Date.now() / 1000);
const day = (n) => new Date((now - n * 86400) * 1000).toISOString().slice(0, 10).replace(/-/g, '');
const dev = (n) => String(n).repeat(24).slice(0, 24);
const one = (n, x) => Object.assign({ id: dev(n), dev: dev(n), ip: '203.0.113.' + n, ua: UA, asn: 58224, product: 201, listing: 40, asked: 3, solved: 3, refused: 12, stop: true, watch: false, last: now, basket: 4, added: 3, paid: false, same: null }, x);
const seen = { same: 48, days: { [day(3)]: [48, 50], [day(2)]: [48, 50], [day(1)]: [47, 50] } };
const items = [one(1), one(2, { refused: 0, stop: false, asked: 1 }), one(3, { watch: true, product: 10, asked: 0, basket: 0, added: 0, same: seen })];
const calls = (n, top, more) => Object.assign({ at: now, n, visitors: 20, busiest: 9, bare: 0, methods: { GET: n }, product: [n, 5], listing: [3, 1], top }, more);
const base = { v: 1, at: now, heavy: now, limits: { product: 60, listing: 135 }, watch: { [dev(3)]: Object.assign(one(3), seen) }, sent: { sig: '', at: 0, n: 0 },
	people: { at: now, sig: '', product: { limit: 60, measured: 111, week_limit: 420, week_measured: 777, top: 37, n: 60, sides: { paid: { n: 160, top: 37, more: 1, max: 52, was: 17 }, likely: { n: 900, top: 21, more: 45, max: 190, was: 17 } } }, listing: { limit: 135, measured: 135, top: 45, n: 60, sides: { paid: { n: 160, top: 45, more: 1, max: 80, was: null } } }, same: { top: 6, limit: 20, all: { 5: 12, 10: 7, 20: 3 } } } };
const STATES = {
	'preview with data': ['preview', Object.assign({}, base, { days: { [day(1)]: { at: now, sig: '', clients: 812, asked: 2, stopped: 2, basket: 1, paid: 0, items: items.map((a) => Object.assign({ day: day(1) }, a)),
		nets: [{ day: day(1), id: 'b1', dev: '', ip: '198.51.100.7', ua: UA, asn: 58224, net: 'shared', cookies: 20, new: 20, product: 1296, listing: 144, solved: 0, asked: 20 }] } },
	scripts: calls(412, [['/category/a-long-name-of-a-category-that-goes-on?page=2', 'listing', 300, 18]], { apps: [1840, 655], since: now - 86400, refused: 36012 }), methods: calls(83, [['/product/' + 'long-name-'.repeat(9), 'product', 80, 2]], { bare: 40, methods: { POST: 78, PUT: 3, PROPFIND: 2 } }) })],
	'preview without data': ['preview', {}],
	on: ['on', Object.assign({}, base, { active: items })],
};

(async () => {
	const browser = await chromium.launch();
	const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
	page.on('dialog', (d) => d.accept());                    // On asks first
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', USER);
	await page.fill('input[name=password]', PASS);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
	for (const [state, [mode, data]] of Object.entries(STATES)) {
		await page.goto(ROOT + '?r=autopilot');
		await Promise.all([page.waitForNavigation(), page.click('#al button[value=' + mode + ']')]);
		fs.writeFileSync(DIR + '/data/panel/allowance.json', JSON.stringify(data));
		for (const width of [360, 390, 1024, 1440]) {
			await page.setViewportSize({ width, height: 900 });
			for (const theme of ['light', 'dark']) {
				await page.goto(ROOT + '?r=autopilot');
				await page.evaluate((t) => { document.documentElement.setAttribute('data-theme', t); document.documentElement.setAttribute('data-mode', t); }, theme);
				const m = await page.evaluate(() => {
					const card = document.getElementById('al'), list = card.querySelector('[data-al-facts]'), body = list.parentElement.getBoundingClientRect();
					const li = [...list.children].map((x) => x.getBoundingClientRect());
					return { mode: card.dataset.alMode, over: document.documentElement.scrollWidth - innerWidth, n: li.length, tables: card.querySelectorAll('table').length,
						stacked: li.every((b, i) => i === 0 || (b.top >= li[i - 1].bottom - 0.5 && Math.abs(b.left - li[0].left) < 1)), narrow: Math.min(...li.map((b) => b.width)) / body.width,
						high: Math.max(...li.map((b) => b.height)), out: [...card.querySelectorAll('h2,h3,p,li,button,a')].filter((x) => { const b = x.getBoundingClientRect(), t = x.closest('.gp-table-wrap'); return b.width && !t && (b.right > innerWidth + 1 || b.left < -1); }).length };
				});
				const label = state + ' at ' + width + ' px, ' + theme + ': ';
				check(label + 'the lines of the list are one under the other, over the width of the card', m.mode === mode && m.n >= 6 && m.stacked && m.narrow > 0.7 && m.high <= (width < 500 ? 110 : 45), JSON.stringify(m));
				check(label + 'nothing is wider than the page', m.over <= 1 && m.out === 0, JSON.stringify(m));
				if (data.scripts) { check(label + 'the in-app browsers stand apart, with the day', (await page.textContent('[data-al-apps]')).includes('1,840 page views by 655')); }
				if (data.scripts) { check(label + 'the refused ones are one number apart', (await page.textContent('[data-al-refused]')).includes('36,012 requests')); }
				if (data.people) { const t = await page.textContent('[data-al-facts]'); check(label + 'the cap, the measured number and on whom it was measured', t.includes('Free: 60 product pages a day, your cap. Measured: 111') && t.includes('160 confirmed customers') && t.includes('900 likely people') && t.includes('Free: 135 listing pages')); }
				check(label + 'the tables of this state', m.tables === (state === 'on' ? 2 : (data.days ? 5 : 0)), String(m.tables));
				if (SHOTS) { await (await page.$('#al')).screenshot({ path: SHOTS + '/allowance-' + state.replace(/ /g, '-') + '-' + width + '-' + theme + '.png' }); }
			}
		}
	}
	await browser.close();
	console.log(failed ? failed + ' failed' : 'all passed');
	process.exit(failed ? 1 : 0);
})();
