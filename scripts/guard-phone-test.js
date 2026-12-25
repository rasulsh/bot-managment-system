#!/usr/bin/env node
// The guard's own pages on a phone (scripts/guard-phone-test.sh starts the servers).
//
//   node scripts/guard-phone-test.js SHOTS_DIR|'' MODE DIR URL [MODE DIR URL ...]
//
// For every server (a CAPTCHA mode and a page direction) and a Pixel and an iPhone size: the CAPTCHA page, the JavaScript
// challenge page and the block pages are not wider than the screen, and everything a visitor needs is inside it. A label
// hidden with left:-9999px made a right-to-left page about 10,000 px wide and blank on Android Chrome.
const { chromium, devices } = require('playwright');

const [, , shots, ...rest] = process.argv;
const servers = [];
for (let i = 0; i + 2 < rest.length; i += 3) { servers.push({ mode: rest[i], dir: rest[i + 1], url: rest[i + 2] }); }
const PHONES = ['Pixel 7', 'iPhone 13', 'iPhone SE'];
let failed = 0;
const check = (name, ok, extra) => {
	console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (ok || !extra ? '' : ' (' + extra + ')'));
	if (!ok) { failed++; }
};

// Inside the screen as it is first shown (no scrolling), and really drawn there.
const onScreen = (page, selector) => page.evaluate((sel) => {
	const e = document.querySelector(sel);
	if (!e) { return { ok: false, why: 'missing ' + sel }; }
	const r = e.getBoundingClientRect(), w = document.documentElement.clientWidth, h = window.innerHeight;
	const inside = r.width > 20 && r.height > 20 && r.left >= 0 && r.right <= w + 0.5 && r.top >= 0 && r.bottom <= h + 0.5;
	const at = inside ? document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) : null;
	// The pictures to tap take no pointer events: the box around one is then what is found there.
	const drawn = !!at && (at === e || e.contains(at) || at === e.parentElement) && getComputedStyle(e).visibility === 'visible';
	return { ok: inside && drawn, why: JSON.stringify({ l: Math.round(r.left), r: Math.round(r.right), t: Math.round(r.top), b: Math.round(r.bottom), w, h }) };
}, selector);
const width = (page) => page.evaluate(() => ({ page: Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0), screen: document.documentElement.clientWidth,
	left: window.scrollX, dir: document.documentElement.getAttribute('dir') || 'ltr' }));
const fits = (w) => w.page <= w.screen + 1 && w.left === 0;

(async () => {
	const browser = await chromium.launch();
	try {
		for (const s of servers) {
			for (const name of PHONES) {
				const tag = s.mode + ' ' + s.dir + ', ' + name + ': ';
				const ctx = await browser.newContext(Object.assign({}, devices[name]));
				const page = await ctx.newPage();
				const errors = [];
				page.on('pageerror', (e) => errors.push(e.message));

				// The CAPTCHA page (the rule "captcha" on /shop).
				await page.goto(s.url + '/shop/item', { waitUntil: 'load' });
				const parts = s.mode === 'classic' ? [['the picture', 'img'], ['the field', '#gv-ca'], ['the button', '#gv-cs']]
					: [['the pictures to tap', '#gv-b img'], ['the order strip', '.strip img'], ['the button', '#gv-s']];
				await page.waitForSelector(parts[0][1], { timeout: 15000 });
				const w = await width(page);
				check(tag + 'the CAPTCHA page is ' + s.dir + ' and not wider than the screen', w.dir === s.dir && fits(w), JSON.stringify(w));
				for (const [what, sel] of parts) {
					const r = await onScreen(page, sel);
					check(tag + 'CAPTCHA: ' + what + ' is on the screen', r.ok, r.why);
				}
				if (s.mode === 'classic') {
					check(tag + 'CAPTCHA: the field still has its label (hidden from the eye only)', (await page.getByLabel('Characters', { exact: true }).count()) === 1);
				}
				if (shots) { await page.screenshot({ path: shots + '/captcha-' + s.mode + '-' + s.dir + '-' + name.replace(/ /g, '-') + '.png' }); }

				// The JavaScript challenge page (the rule "challenge" on /check), without its script, so that the page stays put.
				const still = await browser.newContext(Object.assign({}, devices[name], { javaScriptEnabled: false }));
				const p2 = await still.newPage();
				const res = await p2.goto(s.url + '/check/page');
				const w2 = await width(p2);
				const text = await p2.evaluate(() => {
					const bad = [];
					for (const e of document.body.querySelectorAll('*')) {
						const r = e.getBoundingClientRect(), st = getComputedStyle(e);
						if (r.width > 1 && r.height > 1 && st.visibility !== 'hidden' && (r.left < -0.5 || r.right > document.documentElement.clientWidth + 0.5)) { bad.push(e.tagName + '.' + e.className); }
					}
					return { bad, len: document.body.innerText.trim().length };
				});
				check(tag + 'the challenge page fits the screen, with its text on it', res.status() === 503 && fits(w2) && text.bad.length === 0 && text.len > 0, JSON.stringify([res.status(), w2, text]));

				// The block pages (403 from a block rule; the text is all there is).
				const res3 = await p2.goto(s.url + '/blocked');
				const w3 = await width(p2);
				check(tag + 'the block page fits the screen', res3.status() === 403 && fits(w3), JSON.stringify([res3.status(), w3]));
				await still.close();
				check(tag + 'no script error', errors.length === 0, errors.join(' | '));
				await ctx.close();
			}
		}
	} finally {
		await browser.close();
	}
	console.log(failed ? '\n' + failed + ' check(s) failed' : '\nall phone checks passed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
