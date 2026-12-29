#!/usr/bin/env node
// The browser check inside an Android app, with a WebView simulated in Chromium: the app's name in X-Requested-With, and what apps do in
// onReceivedHttpError (called for a main page with a status of 400 or more, as soon as its headers are there).
//
//   node scripts/appcheck-browser-test.js BASE_URL WORK_DIR        run by scripts/appcheck-browser-test.sh
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path');
const [BASE, WORK] = process.argv.slice(2);
if (!BASE || !WORK) { console.error('Usage: node appcheck-browser-test.js BASE_URL WORK_DIR'); process.exit(2); }

let passed = 0, failed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const WV = 'Mozilla/5.0 (Linux; Android 12; Pixel 5 Build/SP2A.220505.002; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36';
const APPS = {
	plain: ['com.example.shop', WV], instagram: ['com.instagram.android', WV + ' Instagram 390.0.0.28.85 Android (34/14; 450dpi; 1080x2125; samsung; SM-A546E; a54x; s5e8835; fa_IR; 700000000)'],
	telegram: ['org.telegram.messenger', 'Mozilla/5.0 (Linux; Android 13; 2201117TG) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36'],
};
const status = (s) => fs.writeFileSync(path.join(WORK, 'overlay.json'), JSON.stringify({ 'challenge.app_status': s }));
const logOf = (ip) => fs.readdirSync(path.join(WORK, 'logs')).filter((f) => /^guard-2\d+\.jsonl$/.test(f)).flatMap((f) => fs.readFileSync(path.join(WORK, 'logs', f), 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l))).filter((r) => r.ip === ip);
const count = (rows, act) => rows.filter((r) => r.act === act).length;
let last = 10;

// One visitor of an app. onError: what the app does with an HTTP error of the main page. Returns what the log and the screen show.
async function visit(browser, app, { onError = null, js = true, cookies = true, ms = 15000, page2 = true } = {}) {
	const ip = '192.0.2.' + (last++);
	const ctx = await browser.newContext({ userAgent: app[1], viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, javaScriptEnabled: js, extraHTTPHeaders: { 'X-Forwarded-For': ip, 'X-Requested-With': app[0], 'Accept-Language': 'fa-IR' } });
	const page = await ctx.newPage();
	if (!cookies) {                                      // the jar is empty before every request, and scripts see no cookie either
		await ctx.route('**/*', async (r) => { await ctx.clearCookies(); return r.continue(); });
		await (await ctx.newCDPSession(page)).send('Emulation.setDocumentCookieDisabled', { disabled: true });
	}
	let pages = 0, busy = true;
	page.on('response', (r) => {
		if (!r.request().isNavigationRequest() || r.frame() !== page.mainFrame() || !r.url().startsWith(BASE)) { return; }
		pages++;
		if (r.status() >= 400 && onError && busy) { onError(page).catch(() => {}); }
	});
	const open = () => page.evaluate(() => !/var N = '/.test(document.documentElement.innerHTML) && location.protocol === 'http:').catch(() => false);
	await page.goto(BASE + '/product/a').catch(() => {});
	const end = Date.now() + ms;
	let ok = false;
	while (Date.now() < end) { if (js && count(logOf(ip), 'token_issued') > 0 && await open()) { ok = true; break; } await sleep(100); }
	// An app that loads again does so until busy is false. The page that is open then is left alone, and its script finishes within the 300 ms
	// below: a pass that belongs to no reload. So what the reloads did is read before they stop.
	const before = !ok && onError ? logOf(ip) : null;
	busy = false;
	await sleep(300);
	const text = js ? await page.evaluate(() => document.body.innerText).catch(() => '') : '';
	let second = 0;
	if (ok && page2) { const r = await page.goto(BASE + '/product/b'); second = await open() ? r.status() : -1; }
	const rows = before || logOf(ip); await ctx.close();
	return { ok, pages, text, second, asked: rows.filter((r) => r.act === 'challenge').length, passed: count(rows, 'token_issued'), js: count(rows, 'app_js'), nojs: count(rows, 'app_nojs'), rows };
}
const say = (r) => JSON.stringify(Object.assign({}, r, { rows: undefined, text: r.text.slice(0, 80) }));
const reload = (page) => page.goto(BASE + '/product/a');
const own = (page) => page.goto('data:text/html,<h1>No connection</h1>');

(async () => {
	const browser = await chromium.launch();
	// ---- apps that act on an HTTP error: the reason why the status is tested
	status('503');
	let r = await visit(browser, APPS.plain, { onError: reload, ms: 4000 });
	check('503, an app that loads the page again on an HTTP error: asked again and again, never passes', !r.ok && r.passed === 0 && r.asked >= 5, say(r)); console.log('      ' + say(r));
	r = await visit(browser, APPS.plain, { onError: own, ms: 4000 });
	check('503, an app that shows its own page on an HTTP error: asked once, never passes', !r.ok && r.passed === 0 && r.asked === 1 && /No connection/.test(r.text), say(r)); console.log('      ' + say(r));
	status('200');
	r = await visit(browser, APPS.plain, { onError: reload });
	check('200, the same app that loads again: passes, and the next page opens', r.ok && r.asked === 1 && r.passed === 1 && r.second === 200, say(r));
	r = await visit(browser, APPS.plain, { onError: own });
	check('200, the same app with its own error page: passes, and the next page opens', r.ok && r.asked === 1 && r.passed === 1 && r.second === 200, say(r));
	// ---- apps that leave the page alone, with both
	for (const s of ['200', '503']) {
		status(s);
		for (const n of Object.keys(APPS)) {
			r = await visit(browser, APPS[n]);
			check(s + ', ' + n + ': passes; one mark of the script, none of <noscript>', r.ok && r.second === 200 && r.js === 1 && r.nojs === 0 && r.rows.find((x) => x.act === 'challenge').hst === +s, say(r));
		}
		r = await visit(browser, APPS.plain, { js: false, ms: 1500 });
		check(s + ', a WebView without JavaScript: cannot pass; one mark of <noscript>, none of the script', !r.ok && r.passed === 0 && r.asked === 1 && r.nojs === 1 && r.js === 0, say(r));
		r = await visit(browser, APPS.plain, { cookies: false, ms: 6000, page2: false });
		check(s + ', a WebView without cookies: the script starts, no page opens, and no endless loop', r.js >= 1 && r.asked <= 6 && r.js <= r.asked && r.nojs === 0 && r.rows.filter((x) => x.act === 'allow').length === 0, say(r)); console.log('      ' + say(r));
	}
	const bad = fs.readdirSync(path.join(WORK, 'logs')).filter((f) => f === 'guard-errors.log' && /guard_exception/.test(fs.readFileSync(path.join(WORK, 'logs', f), 'utf8')));
	check('nothing in the guard\'s error log', bad.length === 0);
	await browser.close();
	console.log('\n' + passed + ' passed, ' + failed + ' failed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.log('FAIL  ' + e.stack); process.exit(1); });
