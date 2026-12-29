#!/usr/bin/env node
// The page over captcha.ip_budget and the support message (2026.12.46) in Chromium: Persian and English, 360 and 1440 px, light and dark.
//   node scripts/captcha-budget-browser.js STRONG_URL CLASSIC_URL [SHOT_DIR]     run by scripts/captcha-help-test.sh browser
const { chromium } = require('playwright');
const fs = require('fs');
const [STRONG, CLASSIC, SHOTS] = process.argv.slice(2);
let passed = 0, failed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };
if (SHOTS) { fs.mkdirSync(SHOTS, { recursive: true }); }

// What is on the screen: nothing outside the window, no text cut, and the contrast of every text (WCAG: 4.5 to 1).
const look = () => {
	const rgb = (c) => (c.match(/[\d.]+/g) || []).map(Number), lum = (c) => { const v = c.slice(0, 3).map((x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
	const back = (e) => { for (; e; e = e.parentElement) { const c = rgb(getComputedStyle(e).backgroundColor); if (c.length === 3 || c[3] > 0) { return c; } } return [255, 255, 255]; };
	const out = { wide: document.documentElement.scrollWidth > innerWidth, dir: document.documentElement.dir, lang: document.documentElement.lang, text: document.body.innerText, poor: [], off: [], imgs: document.images.length, scripts: document.scripts.length };
	document.querySelectorAll('h1,p,a,button,label').forEach((e) => {
		const r = e.getBoundingClientRect(); if (!e.innerText.trim() || !r.width || getComputedStyle(e).clip !== 'auto') { return; }
		if (r.left < 0 || r.right > innerWidth + 0.5 || e.scrollWidth > e.clientWidth + 1 && getComputedStyle(e).display !== 'inline') { out.off.push(e.innerText.slice(0, 30)); }
		const a = lum(rgb(getComputedStyle(e).color)), b = lum(back(e)), c = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
		if (c < 4.5) { out.poor.push(e.innerText.slice(0, 30) + ' ' + c.toFixed(1)); }
	});
	const num = document.querySelector('bdi'), t = num && num.firstChild;       // the first digit of the telephone number stands left of the last
	if (t) { const at = (i) => { const r = document.createRange(); r.setStart(t, i); r.setEnd(t, i + 1); return r.getBoundingClientRect().left; }; out.num = at(0) < at(t.length - 1); }
	return out;
};

(async () => {
	const browser = await chromium.launch(); let n = 10;
	for (const scheme of ['light', 'dark']) { for (const width of [360, 1440]) { for (const [name, base, locale] of [['fa', STRONG, 'fa-IR'], ['en', STRONG, 'en-US'], ['classic site, en', CLASSIC, 'en-US'], ['classic site, fa', CLASSIC, 'fa-IR']]) {
		const l = locale.slice(0, 2), id = `${name}, ${width} px, ${scheme}`, ctx = await browser.newContext({ colorScheme: scheme, locale, viewport: { width, height: width === 360 ? 740 : 900 }, isMobile: width === 360, deviceScaleFactor: SHOTS ? 2 : 1, extraHTTPHeaders: { 'X-Forwarded-For': '192.0.2.' + (n++) } });
		const errs = [], page = await ctx.newPage(); page.on('pageerror', (e) => errs.push(e.message)); page.on('console', (m) => { if (m.type() === 'error' && !/status of (429|503)/.test(m.text())) { errs.push(m.text()); } });
		if (base === STRONG) {
			let r; for (let i = 0; i < 3; i++) { r = await page.goto(base + '/shop/' + i); }
			const s = await page.evaluate(look);
			check(id + ': the page fits, every text can be read', r.status() === 429 && !s.wide && !s.off.length && !s.poor.length && !errs.length, JSON.stringify([r.status(), s, errs]));
			check('...its language, the 15 minutes, the support message, no image, no script', s.lang === l && s.dir === (l === 'fa' ? 'rtl' : 'ltr') && (l === 'fa' ? /۱۵ دقیقه صبر کنید/ : /wait 15 minutes/).test(s.text) && /021-1234/.test(s.text) && s.num === true && s.imgs === 0 && s.scripts === 0, s.text);
			if (SHOTS) { await page.screenshot({ path: `${SHOTS}/budget-${l}-${width}-${scheme}.png` }); }
			const [again] = await Promise.all([page.waitForNavigation(), page.click('a')]); check('...its link loads the same address again', again.status() === 429 && /\/shop\/2$/.test(page.url()), again.status() + page.url());
		} else {
			// The classic page has one (light) look; its support message is as readable as the rest.
			const r = await page.goto(base + '/shop/x'), s = await page.evaluate(look), h = await page.locator('.gv p[dir=auto]').innerText();
			check(id + ': the classic CAPTCHA page with a long support message fits', r.status() === 503 && !s.wide && !s.off.some((x) => /call/.test(x)) && !s.poor.some((x) => /call/.test(x)) && /021-1234/.test(h) && s.num === true && !errs.length, JSON.stringify([r.status(), s, errs]));
			if (SHOTS && l === 'en') { await page.screenshot({ path: `${SHOTS}/classic-${width}-${scheme}.png` }); }
		}
		await ctx.close();
	} } }
	await browser.close();
	console.log('\n' + passed + ' passed, ' + failed + ' failed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.log('FAIL  ' + e.stack); process.exit(1); });
