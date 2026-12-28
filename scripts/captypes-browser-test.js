#!/usr/bin/env node
// Several CAPTCHA types in a real browser (Playwright): the page of each outside service with stand-in servers, a blocked script, the
// built-in puzzle that takes its place, "try again later", and two types on two pages. Run by scripts/captypes-browser-test.sh.
//   node captypes-browser-test.js BASE_URL PHP SETUP_PHP WORK [SHOT_DIR] [live]
// live: the real Turnstile and Google with their published test keys (needs the network; by hand only).
const pw = require('playwright');
const fs = require('fs');
const { execFileSync } = require('child_process');
const [BASE, PHP, SETUP, WORK, SHOTS, LIVE] = process.argv.slice(2);
let failed = 0, passed = 0, ip = 0;
const check = (name, ok, extra) => { if (ok) { passed++; console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const mode = (m) => { if (m) { fs.writeFileSync(WORK + '/standin/mode', m); } else { fs.rmSync(WORK + '/standin/mode', { force: true }); } };
const calls = () => { try { return fs.readFileSync(WORK + '/standin/calls.log', 'utf8').trim().split('\n').length; } catch (e) { return 0; } };
const shot = async (page, name) => { if (SHOTS) { await page.screenshot({ path: SHOTS + '/' + name + '.png', fullPage: true }); } };

async function open(browser, width, scheme = 'light') {
	const phone = width < 600;
	const ctx = await browser.newContext({ viewport: { width, height: phone ? 740 : 900 }, colorScheme: scheme, deviceScaleFactor: 2, hasTouch: phone, isMobile: phone,
		userAgent: phone ? 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36' : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36' });
	const from = '5.20.0.' + (++ip);              // our own server only: an extra header makes a service's own requests fail
	await ctx.route((u) => u.href.startsWith(BASE), (r) => r.continue({ headers: Object.assign({}, r.request().headers(), { 'x-forwarded-for': from }) }));
	const page = await ctx.newPage();
	const errors = [];
	page.on('pageerror', (e) => errors.push(e.message));
	page.on('console', (m) => { if (m.type() === 'error' && !/status of (403|422|503)/.test(m.text())) { errors.push(m.text()); } });
	return { ctx, page, errors };
}
const nonce = async (page) => { const m = (await page.content()).match(/var N = '([^']+)'/); return m ? m[1] : ''; };
const inside = async (page) => (await page.locator('main.gvp').count()) === 0;
async function solveShapes(page) {
	const taps = JSON.parse(execFileSync(PHP, [SETUP, 'solve', await nonce(page)], { encoding: 'utf8' }));
	for (const [x, y] of taps) {
		await page.locator('#gv-b').scrollIntoViewIfNeeded();
		const p = await page.locator('#gv-b').evaluate((b, q) => { const r = b.getBoundingClientRect(); return { x: r.left + b.clientLeft + q[0] * b.clientWidth / 336, y: r.top + b.clientTop + q[1] * b.clientHeight / 312 }; }, [x, y]);
		await page.mouse.click(p.x, p.y);
		await sleep(400);
	}
	await Promise.all([page.waitForEvent('load', { timeout: 15000 }), page.click('#gv-s')]);
}

(async () => {
	const proxy = LIVE && process.env.HTTPS_PROXY ? { proxy: { server: process.env.HTTPS_PROXY, bypass: '127.0.0.1' } } : {};
	const browser = await pw.chromium.launch(proxy);
	if (LIVE) {
		for (const [path, frame] of [['/ts', 'challenges.cloudflare.com'], ['/gg', 'google']]) {
			const { ctx, page, errors } = await open(browser, 1440);
			await page.goto(BASE + path);
			if (path === '/gg') {
				const f = page.frameLocator('iframe[src*="recaptcha"][src*="anchor"]');
				await f.locator('#recaptcha-anchor').waitFor({ timeout: 20000 });
				await shot(page, 'live-recaptcha-1440');
				await Promise.all([page.waitForEvent('load', { timeout: 30000 }).catch(() => 0), f.locator('#recaptcha-anchor').click()]);
				await sleep(1500);
				check('Google, for real: the widget loads under our policy, the answer is accepted and the page opens', await inside(page), (await page.locator('main').innerText().catch(() => '')).slice(0, 200));
			} else {
				await page.waitForResponse((r) => r.request().method() === 'POST' && r.url().startsWith(BASE), { timeout: 30000 }).then((r) => check('Turnstile, for real: the widget loads, answers, and our server asked Cloudflare (its test key returns no binding, so it is refused: 422)', r.status() === 422, String(r.status())));
				await shot(page, 'live-turnstile-1440');
			}
			check(path + ': no error in the browser', errors.filter((e) => !/Private Access Token|requestStorageAccess|status of 401|preload/.test(e)).length === 0, errors.join(' | ').slice(0, 600));
			await ctx.close();
		}
		await browser.close();
		console.log(`\n${passed} passed, ${failed} failed`);
		process.exit(failed ? 1 : 0);
	}

	for (const [path, svc] of [['/ts', 'turnstile'], ['/gg', 'recaptcha'], ['/arc', 'arcaptcha']]) {
		for (const width of [360, 1440]) {
			const { ctx, page, errors } = await open(browser, width, width === 360 ? 'dark' : 'light');
			await page.goto(BASE + path + '?a=1');
			await page.locator('#standin').waitFor();
			const d = await page.evaluate(() => ({ dir: document.documentElement.dir, lang: document.documentElement.lang, over: document.documentElement.scrollWidth - innerWidth, site: document.getElementById('standin').dataset.site, l: document.getElementById('standin').dataset.lang, fa: /[\u0600-\u06FF]/.test(document.body.innerText) }));
			check(`${svc} at ${width} px: the page is Persian, right to left, fits, and the widget gets the site key`, d.dir === 'rtl' && d.lang === 'fa' && d.fa && d.over <= 0 && d.site === 'site-' + svc && (svc === 'recaptcha' || d.l === 'fa'), JSON.stringify(d));
			await shot(page, `captcha-${svc}-${width}`);
			await Promise.all([page.waitForEvent('load'), page.click('#standin')]);
			check(`${svc} at ${width} px: solved, the same address opens`, await inside(page) && page.url().endsWith(path + '?a=1'));
			check(`${svc} at ${width} px: no script or policy error`, errors.length === 0, errors.join(' | '));
			if (width === 1440) {
				await page.goto(BASE + (path === '/ts' ? '/gg' : '/ts'));
				await Promise.all([page.waitForEvent('load'), page.click('#standin')]);
				const second = await inside(page);
				await page.goto(BASE + path);
				check(`${svc}: after solving another type on another page, both pages stay open`, second && await inside(page));
			}
			await ctx.close();
		}
	}

	// The script does not load: the page notices by itself, and the visitor goes on with the built-in puzzle.
	mode('noscript');
	for (const width of [360, 1440]) {
		const { ctx, page } = await open(browser, width);
		const n = calls();
		await page.goto(BASE + '/ts');
		await page.locator('#gv-b').waitFor({ timeout: 15000 });
		check(`script blocked at ${width} px: the strong puzzle comes by itself, without a call to the service`, /^Fub\./.test(await nonce(page)) && calls() === n);
		await shot(page, `captcha-fallback-${width}`);
		await solveShapes(page);
		check(`script blocked at ${width} px: solved once, the page opens`, await inside(page));
		// The pass is used up: this browser knows that the service does not load here, so the other way comes after 3 seconds.
		await ctx.clearCookies(); const t0 = Date.now();
		await page.goto(BASE + '/ts');
		await page.locator('#gv-b').waitFor({ timeout: 15000 });
		check(`script blocked at ${width} px: the next time it does not wait long`, /^Fub\./.test(await nonce(page)) && Date.now() - t0 < 8000, String(Date.now() - t0));
		await ctx.close();
	}
	{
		const { ctx, page } = await open(browser, 360);
		await page.goto(BASE + '/later');
		await page.locator('#gv-r').waitFor({ timeout: 15000 });
		check('script blocked, rule says "later": the visitor is asked to come back', /[\u0600-\u06FF]/.test(await page.locator('main').innerText()) && await page.locator('#gv-b').count() === 0);
		await shot(page, 'captcha-later-360');
		await ctx.close();
	}
	// The answer comes back "over quota": the puzzle, not a pass.
	mode('quota');
	{
		const { ctx, page } = await open(browser, 1440);
		await page.goto(BASE + '/gg');
		await page.locator('#standin').waitFor();
		await Promise.all([page.waitForEvent('load'), page.click('#standin')]);
		check('Google over its quota: the built-in puzzle takes over', /^Fgf\./.test(await nonce(page)));
		await solveShapes(page);
		check('and one solve opens the page', await inside(page));
		await ctx.close();
	}
	// ARCaptcha's hidden field (2026.12.41) holds the id of the puzzle before it is solved: nothing may be sent before the callback.
	const widget = (w) => { if (w) { fs.writeFileSync(WORK + '/standin/widget', w); } else { fs.rmSync(WORK + '/standin/widget', { force: true }); } };
	mode(''); widget('puzzle');
	const STEPS = { 'solved at the first try': [], 'closed and opened again': ['close', 'open'], 'solved wrong first': ['wrong', 'wrong'], 'expired and opened again': ['expire', 'open'] };
	await Promise.all(Object.entries(STEPS).map(async ([name, steps], i) => {
		const { ctx, page, errors } = await open(browser, i % 2 ? 1440 : 360), posts = [];
		page.on('request', (r) => { if (r.method() === 'POST') { posts.push(r.postData()); } });
		await page.goto(BASE + '/arc');
		await page.click('#standin'); await sleep(1300);
		const filled = await page.inputValue('[name=arcaptcha-token]') !== '';
		for (const s of steps) { await page.click(s === 'open' ? '#standin' : '#st-' + s); await sleep(1300); }
		const again = await page.inputValue('[name=arcaptcha-token]') !== '', load = page.waitForEvent('load', { timeout: 9000 }).catch(() => 0);
		await page.click('#st-solve'); await sleep(1800);
		const early = posts.length, open1 = await page.locator('#st-puzzle').isVisible();
		await load;
		check('ARCaptcha, ' + name + ': the field is filled, nothing is sent before the callback, then one answer opens the page', filled && again && open1 && early === 0 && posts.length === 1 && /^ok~/.test(posts[0]) && await inside(page), JSON.stringify([filled, again, open1, early, posts]));
		check('ARCaptcha, ' + name + ': no error in the browser', errors.length === 0, errors.join(' | '));
		await ctx.close();
	}));
	widget('blocked');
	{
		const { ctx, page } = await open(browser, 1440), n = calls();
		await page.goto(BASE + '/arc');
		await page.click('#standin');
		await page.locator('#gv-o').waitFor({ state: 'visible', timeout: 3000 });
		await sleep(1500);
		check('ARCaptcha blocks the visitor: its id is not sent, and the other way is offered at once', calls() === n);
		await ctx.close();
	}
	widget('');
	mode('no');
	{
		const { ctx, page } = await open(browser, 1440);
		await page.goto(BASE + '/arc');
		await page.locator('#standin').waitFor();
		await page.click('#standin');
		await page.locator('#gv-n').waitFor({ state: 'visible' });
		check('an answer the service refuses: said so, with a button to try again', await page.locator('#gv-m').isVisible());
		await ctx.close();
	}
	mode('');
	{
		const { ctx, page } = await open(browser, 1440);
		await page.goto(BASE + '/arc');
		await page.locator('#gv-o').waitFor({ state: 'visible', timeout: 12000 });
		check('"another way" is offered after some seconds', true);
		await shot(page, 'captcha-other-1440');
		await Promise.all([page.waitForEvent('load'), page.click('#gv-o')]);
		check('and gives the puzzle', /^Fab\./.test(await nonce(page)));
		await ctx.close();
	}
	await browser.close();
	console.log(`\n${passed} passed, ${failed} failed`);
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
