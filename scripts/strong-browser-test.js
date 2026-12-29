#!/usr/bin/env node
// The strong CAPTCHA mode (captcha.mode = strong) in a real browser (Playwright, headless Chromium).
//
//   node scripts/strong-browser-test.js <BASE_URL> <php> <setup.php> [screenshot-dir] [slow-phone BASE_URL with the default 19 bits]
//
// Run by scripts/strong-browser-test.sh. Checks: the puzzle solved at 360, 390 and 1440 px by touch, mouse and keyboard, in light
// and dark; undo and the new-image button; a wrong answer; the shop's own AJAX after a solve; cookies not kept (no loop); a change
// of network in the middle (one more puzzle, no loop); and how long the proof of work takes.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');

const [BASE, PHP, SETUP, SHOTS, SLOW_BASE] = process.argv.slice(2);
if (!BASE || !PHP || !SETUP) { console.error('Usage: node strong-browser-test.js BASE_URL PHP SETUP_PHP [SHOT_DIR] [SLOW_BASE_URL]'); process.exit(2); }

let failed = 0, passed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };
const UA_PHONE = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36';
const UA_DESK = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const VIEWS = [
	{ name: 'phone360', width: 360, height: 740, phone: true },
	{ name: 'phone390', width: 390, height: 844, phone: true },
	{ name: 'desk1440', width: 1440, height: 900, phone: false },
];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const nonceOf = async (page) => { const m = (await page.content()).match(/var N = '(S\.[st]\.[0-9a-f.]+)'/); return m ? m[1] : ''; };
const solve = (nonce) => JSON.parse(execFileSync(PHP, [SETUP, 'solve', nonce], { encoding: 'utf8' }));
const isPuzzle = async (page) => (await page.locator('#gv-b').count()) === 1;

async function open(browser, view, scheme, ip, extra = {}) {
	const ctx = await browser.newContext(Object.assign({
		viewport: { width: view.width, height: view.height }, colorScheme: scheme, deviceScaleFactor: 2,
		hasTouch: view.phone, isMobile: view.phone, userAgent: view.phone ? UA_PHONE : UA_DESK,
		extraHTTPHeaders: { 'X-Forwarded-For': ip },
	}, extra));
	const page = await ctx.newPage();
	const errors = [];
	page.on('pageerror', (e) => errors.push(e.message));
	page.on('console', (m) => { if (m.type() === 'error' && !/status of (403|422|503)/.test(m.text())) { errors.push(m.text()); } });
	return { ctx, page, errors };
}

// A point of the picture in page coordinates.
async function point(page, x, y) {
	return page.locator('#gv-b').evaluate((b, p) => {
		const r = b.getBoundingClientRect();
		return { x: r.left + b.clientLeft + p[0] * b.clientWidth / 336, y: r.top + b.clientTop + p[1] * b.clientHeight / 312 };
	}, [x, y]);
}

async function tapAt(page, method, x, y) {
	await page.locator('#gv-b').scrollIntoViewIfNeeded();
	const p = await point(page, x, y);
	if (method === 'touch') { await page.touchscreen.tap(p.x, p.y); } else { await page.mouse.click(p.x, p.y); }
}

async function answer(page, method, taps) {
	if (method !== 'keyboard') {
		for (const [x, y] of taps) { await tapAt(page, method, x, y); await sleep(450); }
		return;
	}
	await page.focus('#gv-b');
	await page.keyboard.press('Enter');                    // shows the pointer (at the middle)
	let cx = 168, cy = 156;
	for (const [x, y] of taps) {
		const walk = async (from, to, less, more) => {
			while (Math.abs(to - from) > 5) {       // steps of 10: within 5 px is as near as the keys get
				const big = Math.abs(to - from) >= 25;
				const step = big ? 30 : 10;
				const key = to < from ? less : more;
				await page.keyboard.press(big ? 'Shift+' + key : key);
				from = Math.max(4, Math.min(key === 'ArrowLeft' || key === 'ArrowRight' ? 332 : 308, from + (to < from ? -step : step)));
			}
			return from;
		};
		cx = await walk(cx, x, 'ArrowLeft', 'ArrowRight');
		cy = await walk(cy, y, 'ArrowUp', 'ArrowDown');
		await page.keyboard.press('Enter');
		await sleep(450);
	}
}

// Send the answer and wait for what the page does next.
async function submit(page, method) {
	const nav = page.waitForNavigation({ timeout: 30000 }).then(() => true, () => false);
	if (method === 'keyboard') { await page.focus('#gv-s'); await page.keyboard.press('Enter'); }
	else if (method === 'touch') { await page.tap('#gv-s'); }
	else { await page.click('#gv-s'); }
	return nav;
}

async function layoutOk(page) {
	return page.evaluate(() => {
		const d = document.documentElement, problems = [];
		if (d.scrollWidth > d.clientWidth) { problems.push('horizontal scroll ' + (d.scrollWidth - d.clientWidth)); }
		for (const id of ['gv-s', 'gv-u', 'gv-n']) {
			const r = document.getElementById(id).getBoundingClientRect();
			if (r.height < 44 || r.left < 0 || r.right > d.clientWidth) { problems.push(id + ' ' + Math.round(r.height)); }
		}
		const b = document.getElementById('gv-b').getBoundingClientRect();
		if (b.left < 0 || b.right > d.clientWidth || b.width < 300) { problems.push('board ' + Math.round(b.width)); }
		if (d.dir !== 'rtl' || d.lang !== 'fa') { problems.push('direction ' + d.dir); }
		return problems.join(', ');
	});
}

(async () => {
	const browser = await chromium.launch();
	let n = 0;
	const ip = () => '198.51.' + (100 + Math.floor(n / 250)) + '.' + (1 + (n++ % 250));

	for (const view of VIEWS) {
		for (const scheme of ['light', 'dark']) {
			const methods = view.phone ? ['touch', 'mouse', 'keyboard'] : ['mouse', 'keyboard', 'touch'];
			for (const method of methods) {
				const opts = method === 'touch' && !view.phone ? { hasTouch: true } : {};
				const { ctx, page, errors } = await open(browser, view, scheme, ip(), opts);
				const T = view.name + ' ' + scheme + ' ' + method + ': ';
				const first = await page.goto(BASE + '/shop');
				const puzzle = first.status() === 503 && await isPuzzle(page);
				check(T + 'a visitor without a pass gets the shape puzzle', puzzle);
				if (!puzzle) { await ctx.close(); continue; }
				const lay = await layoutOk(page);
				check(T + 'right to left, fits the screen, buttons at least 44 px', lay === '', lay);
				if (SHOTS && method !== 'keyboard' && method === methods[0]) { await page.screenshot({ path: SHOTS + '/puzzle-' + view.name + '-' + scheme + '.png', fullPage: true }); }
				const taps = solve(await nonceOf(page));
				await answer(page, method, taps);
				const marks = await page.locator('#gv-b .mark').count();
				if (SHOTS && method === methods[0]) { await page.screenshot({ path: SHOTS + '/puzzle-' + view.name + '-' + scheme + '-tapped.png', fullPage: true }); }
				const moved = await submit(page, method);
				const cookie = (await ctx.cookies()).find((c) => c.name === '_gv');
				check(T + 'solved: four marks, the page reloads into the shop and the pass cookie is set', marks === 4 && moved && !(await isPuzzle(page))
					&& !!cookie && decodeURIComponent(cookie.value).split('.')[2] === 's', 'marks ' + marks + ', moved ' + moved);
				const xhr = await page.evaluate(async () => (await fetch('/shop/ajax', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).status);
				check(T + "the shop's own AJAX call passes after the solve", xhr === 200, 'status ' + xhr);
				check(T + 'no script errors', errors.length === 0, errors.join(' | '));
				await ctx.close();
			}
		}
	}

	// Undo, the new picture, a wrong answer, AJAX before a solve.
	{
		const { ctx, page } = await open(browser, VIEWS[0], 'light', ip());
		await page.goto(BASE + '/shop');
		const before = await page.evaluate(async () => (await fetch('/shop/ajax', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).status);
		check('AJAX under the CAPTCHA rule before a solve: 403', before === 403, 'status ' + before);
		await tapAt(page, 'touch', 20, 20);
		await tapAt(page, 'touch', 300, 280);
		await page.tap('#gv-u');
		const left = await page.locator('#gv-b .mark').count();
		await page.tap('#gv-u');
		check('undo takes back one tap at a time, then is off', left === 1 && (await page.locator('#gv-b .mark').count()) === 0 && await page.locator('#gv-u').isDisabled());
		const n1 = await nonceOf(page);
		await Promise.all([page.waitForNavigation(), page.tap('#gv-n')]);
		const n2 = await nonceOf(page);
		check('the new-image button draws a new puzzle', n1 !== '' && n2 !== '' && n1 !== n2);
		for (const [x, y] of [[5, 5], [6, 6], [7, 7], [8, 8]]) { await tapAt(page, 'touch', x, y); }
		const again = page.waitForNavigation({ timeout: 10000 }).then(() => true, () => false);
		await page.tap('#gv-s');
		await page.locator('#gv-m').waitFor({ state: 'visible' });
		const msg = await page.locator('#gv-m').innerText();
		const moved = await again;
		check('a wrong answer says so and brings a new puzzle', msg.length > 3 && moved && (await isPuzzle(page)) && (await nonceOf(page)) !== n2);
		await ctx.close();
	}

	// Cookies not kept: the pass cookie is dropped. Two solves at most, then the page says so and stops.
	{
		const { ctx, page } = await open(browser, VIEWS[1], 'light', ip());
		let posts = 0;
		await ctx.route('**/shop*', async (route) => {
			const res = await route.fetch();
			const headers = res.headers();
			delete headers['set-cookie'];
			if (route.request().method() === 'POST') { posts++; }
			await ctx.clearCookies();                          // route.fetch() keeps what the server set; a browser that keeps nothing
			await route.fulfill({ response: res, headers });
		});
		await page.goto(BASE + '/shop');
		for (let i = 0; i < 2 && (await isPuzzle(page)) && !(await page.locator('#gv-m').isVisible()); i++) {
			await answer(page, 'touch', solve(await nonceOf(page)));
			await submit(page, 'touch');
			await page.waitForLoadState();
		}
		await sleep(2500);
		const stuck = (await page.locator('#gv-m').isVisible()) && (await page.locator('#gv-s').isDisabled());
		check('cookies not kept: after two solves the page says to turn cookies on, and sends nothing more (no loop)', stuck && posts === 2, 'posts ' + posts);
		await ctx.close();
	}

	// The network changes in the middle: one more puzzle, solved once, no loop and no error.
	{
		const { ctx, page, errors } = await open(browser, VIEWS[1], 'light', '203.0.113.5');
		await page.goto(BASE + '/shop');
		await answer(page, 'touch', solve(await nonceOf(page)));
		await submit(page, 'touch');
		const inShop = !(await isPuzzle(page));
		await ctx.setExtraHTTPHeaders({ 'X-Forwarded-For': '192.0.2.77' });
		await page.reload();
		const asked = await isPuzzle(page);
		const clean = asked && !(await page.locator('#gv-m').isVisible());
		if (asked) { await answer(page, 'touch', solve(await nonceOf(page))); await submit(page, 'touch'); }
		check('a new network asks once more (no cookie message), and the solve brings the shop back', inShop && asked && clean && !(await isPuzzle(page)) && errors.length === 0);
		await ctx.close();
	}

	// The browser inside an Android app: the WebView adds the app's package name as X-Requested-With to every request that has none of its own, page
	// views included. The browser check and the CAPTCHA, as a customer meets them; then the site's own AJAX and fetch().
	const WV = 'Mozilla/5.0 (Linux; Android 14; SM-A546E; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36';
	for (const [name, pkg, ua] of [['Instagram', 'com.instagram.android', WV + ' Instagram 390.0.0.28.85 Android (34/14; 450dpi; 1080x2125; samsung; SM-A546E; a54x; s5e8835; fa_IR; 700000000)'],
		['Telegram', 'org.telegram.messenger', UA_PHONE], ['a plain WebView', 'com.example.app', WV]]) {
		const { ctx, page, errors } = await open(browser, VIEWS[1], 'light', ip(), { userAgent: ua });
		const sent = [];
		await ctx.route('**/*', (r) => { const h = r.request().headers(); sent.push(r.request().resourceType() + ':' + (h['x-requested-with'] || pkg)); return r.continue({ headers: Object.assign({ 'x-requested-with': pkg }, h) }); });
		const check1 = await page.goto(BASE + '/check');
		await page.waitForFunction(() => !/var N = /.test(document.documentElement.innerHTML), null, { timeout: 30000 }).catch(() => {});
		const opened = await page.goto(BASE + '/check');
		check('inside ' + name + ': the browser check is shown and passed', [200, 503].includes(check1.status()) && opened.status() === 200 && !/var N = /.test(await page.content()), check1.status() + ' ' + opened.status());
		const first = await page.goto(BASE + '/shop');
		const puzzle = [200, 503].includes(first.status()) && await isPuzzle(page);        // challenge.app_status: test
		check('inside ' + name + ': a page under a CAPTCHA rule is the CAPTCHA, not a short 403', puzzle, 'status ' + first.status());
		if (puzzle) {
			const own = () => page.evaluate(async () => [(await fetch('/shop/ajax', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).status, (await fetch('/shop/ajax')).status].join());
			const before = await own();
			await answer(page, 'touch', solve(await nonceOf(page)));
			await submit(page, 'touch');
			const again = await page.goto(BASE + '/shop');
			check('inside ' + name + ': solved, the page opens; AJAX and fetch() are refused before and pass after', before === '403,403' && again.status() === 200 && !(await isPuzzle(page)) && await own() === '200,200', before + ' ' + again.status());
		}
		check('inside ' + name + ': every page view carried the package name, no script errors', sent.filter((x) => x === 'document:' + pkg).length >= 3 && errors.length === 0, sent.join(' ').slice(0, 200) + errors.join(' | '));
		await ctx.close();
	}

	// How long the proof of work takes with the default captcha.pow_bits (19): the time from pressing Continue at once to the answer
	// being sent. In the worker as it runs; then on a slow phone: a 6x slower processor, with the same code on the page's thread
	// (the browser does not slow a worker down for a test).
	if (SLOW_BASE) {
		for (const [label, rate, noWorker] of [['this machine, in the worker', 1, false], ['slow phone (processor 6x slower)', 6, true]]) {
			const times = [];
			for (let i = 0; i < 9; i++) {
				const { ctx, page } = await open(browser, VIEWS[0], 'light', ip());
				if (noWorker) { await page.addInitScript(() => { window.Worker = undefined; }); }
				if (rate > 1) { const cdp = await ctx.newCDPSession(page); await cdp.send('Emulation.setCPUThrottlingRate', { rate }); }
				const t0 = Date.now();
				await page.goto(SLOW_BASE + '/shop');
				const taps = solve(await nonceOf(page));
				for (const [x, y] of taps) { await page.locator('#gv-b').dispatchEvent('click', await point(page, x, y).then((p) => ({ clientX: p.x, clientY: p.y }))); }
				const sent = page.waitForRequest((r) => r.method() === 'POST', { timeout: 180000 });
				const clicked = Date.now();
				await page.locator('#gv-s').click({ timeout: 180000 });
				await sent;
				times.push([(Date.now() - clicked) / 1000, (Date.now() - t0) / 1000]);
				await ctx.close();
			}
			const med = (k) => times.map((t) => t[k]).sort((a, b) => a - b)[4];
			const max = Math.max(...times.map((t) => t[1]));
			console.log('INFO  proof of work, ' + label + ': median ' + med(1).toFixed(1) + ' s from opening the page to the answer being sent (longest of 9: ' + max.toFixed(1) + ' s)');
		}
	}

	await browser.close();
	console.log('strong browser test: ' + passed + ' passed, ' + failed + ' failed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
