#!/usr/bin/env node
// Run by scripts/captypes-panel-test.sh:  node scripts/captypes-panel-test.js <INDEX_URL> <user> <password> <INSTALL> <STANDIN_DIR> [screenshot-dir] [live]
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path');
const [ROOT, USER, PASS, INSTALL, STANDIN, SHOTS, LIVE] = process.argv.slice(2);
if (!ROOT || !USER || !PASS || !INSTALL || !STANDIN) { console.error('Usage: see scripts/captypes-panel-test.sh'); process.exit(2); }
let passed = 0, failed = 0;
const check = (name, ok, extra) => { if (ok) { passed++; } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };
if (SHOTS) { fs.mkdirSync(SHOTS, { recursive: true }); }
const SECRET = 'secret-panel-turnstile-99';
const mode = (m) => { const f = path.join(STANDIN, 'mode'); if (m) { fs.writeFileSync(f, m); } else { fs.rmSync(f, { force: true }); } };
const login = async (page, user) => { await page.goto(ROOT); await page.fill('input[name=username],input[name=user]', user); await page.fill('input[type=password]', PASS); await page.click('button[type=submit]'); await page.waitForLoadState('networkidle'); };
const wide = (page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);
const shot = async (page, name, w, full) => { if (SHOTS) { await page.waitForTimeout(150); await page.screenshot({ path: SHOTS + '/' + name + '-' + w + '.png', fullPage: full !== false }); } };
const open = async (browser, w) => {
	const phone = w < 768, ctx = await browser.newContext({ viewport: { width: w, height: 900 }, isMobile: phone, hasTouch: phone, deviceScaleFactor: SHOTS ? 2 : 1 });
	const page = await ctx.newPage(), errs = [];
	page.on('pageerror', (e) => errs.push(e.message)); page.on('console', (m) => { if (m.type() === 'error') { errs.push(m.text()); } });
	await login(page, USER);
	return { ctx, page, errs };
};
// The page asks no other site for anything until the button is pressed.
const reached = async (page, ms) => page.click('#reach-again').then(() => page.waitForFunction(() => !document.getElementById('reach-again').disabled, null, { timeout: ms })).then(() => page.evaluate(() => Array.from(document.querySelectorAll('[data-reach]')).map((e) => [e.dataset.reach, e.querySelector('[data-reach-res]').textContent, e.querySelector('[data-reach-res]').className.indexOf('g-ok') > 0])));

(async () => {
	const browser = await chromium.launch();
	if (LIVE === 'live') {
		const { page, errs } = await open(browser, 360);
		await page.goto(ROOT + '?r=captcha_reach');
		const r = await reached(page, 90000);
		console.log(JSON.stringify(r)); console.log(errs.slice(0, 8).join('\n'));
		check('live: the real scripts of Cloudflare and Google load in the frame', r.filter((x) => /^(turnstile|recaptcha)/.test(x[0])).every((x) => x[2]));
		await shot(page, 'reach-live', 360);
		await browser.close(); console.log(passed + ' passed, ' + failed + ' failed'); process.exit(failed ? 1 : 0);
	}
	const { ctx, page, errs } = await open(browser, 1440);
	// ---- keys, their test, switching on
	await page.goto(ROOT + '?r=captcha');
	const as = await page.evaluate(() => ({ m: document.getElementById('ct-types').dataset.ctMulti, dis: Array.from(document.querySelectorAll('#ct-types input[type=checkbox]')).filter((x) => x.disabled).map((x) => x.value), on: Array.from(document.querySelectorAll('#ct-types input:checked')).map((x) => x.value) }));
	check('as shipped: one type, no service can be ticked', as.m === '0' && as.dis.join() === 'arcaptcha,turnstile,recaptcha' && as.on.filter((x) => /arc|turn|recap/.test(x)).length === 0, JSON.stringify(as));
	await page.goto(ROOT + '?r=rules&new=1'); check('one type: the rule editor has no type field', await page.locator('[data-rules=captype]').count() === 0);
	await page.goto(ROOT + '?r=captcha#ct-turnstile');
	const f = page.locator('#ct-turnstile form').first();
	check('a link to one service opens its form', await f.isVisible());
	await f.locator('[name=site]').fill('site-panel'); await f.locator('[name=secret]').fill(SECRET); await f.locator('[name=hosts]').fill('shop.test');
	await f.locator('button[value=keys]').click(); await page.waitForLoadState('networkidle');
	check('saved, not tested', await page.locator('[data-ct-keys=untested]').count() === 1, await page.locator('#ct-keys').innerText());
	check('the secret is not in the page source', !(await page.content()).includes(SECRET));
	const run = async () => { await page.click('[data-ct-test=turnstile]'); await page.waitForSelector('#standin'); if (SHOTS) { await shot(page, 'try-turnstile', 1440, false); } const csp = await page.evaluate(async () => (await fetch(location.href)).headers.get('content-security-policy')).catch(() => null); await page.click('#standin'); await Promise.race([page.waitForURL(/r=captcha#/), page.waitForSelector('#gv-f:not([hidden])')]); if (/r=captcha#/.test(page.url())) { await page.waitForLoadState('networkidle'); } return csp; };
	mode('host'); await run();
	check('the test: solved for another host name is refused, with the reason', /did not accept the answer \(hostname evil/.test(await page.locator('#gv-f').innerText()) && /HTTP 200[\s\S]*hostname: "evil\.example"/.test(await page.locator('#gv-reply').innerText()), await page.locator('main').innerText());
	await page.goto(ROOT + '?r=captcha&open=turnstile'); check('...the keys stay untested, and the reply is not on another page', await page.locator('[data-ct-keys=untested]').count() === 1 && !/evil/.test(await page.content()));
	mode(''); await run();
	check('the test: a right answer marks the keys as tested', await page.locator('[data-ct-keys=ok]').count() === 1 && /works with these keys/.test(await page.locator('#ct-turnstile').innerText()), await page.locator('#ct-turnstile').innerText());
	await page.check('#ct-types input[type=checkbox][value=turnstile]'); await page.check('#ct-types input[type=checkbox][value=shapes]'); await page.check('#ct-types input[type=checkbox][value=text]');
	await page.click('#ct-types button[value=types]'); await page.waitForLoadState('networkidle');
	check('several types are in use', await page.getAttribute('#ct-types', 'data-ct-multi') === '1' && /Saved/.test(await page.locator('main').innerText()));
	// ---- the counted list and numbers: written as the background job writes them
	const data = path.join(INSTALL, 'data/panel'), now = Math.floor(Date.now() / 1000), c = (s, o, x, fb, k, sec) => ({ shown: s, solved: o, failed: x, fb: fb, fb_ok: k, sec: sec });
	const UA = 'Mozilla/5.0 (Windows NT 6.1) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/88.0.4324.96 Safari/537.36';
	const it = (o) => Object.assign({ g: null, asn: 24940, cc: 'DE', n: 5200, last: now - 900, asked: '', at: now - 600 }, o);
	fs.writeFileSync(path.join(data, 'captcha-types.json'), JSON.stringify({ at: now - 600, people: { limit: 84, week_limit: 588 }, items: [
		it({ key: 'dev:0123456789abcdef', kind: 'reader', who: '0123456789abcdef', why: { pages: 1212, devs: 1, limit: 84, week: false }, types: ['shapes'] }),
		it({ key: 'grp', kind: 'group', who: '', g: { ua: UA, by: 'net', asn: 24940, cc: 'DE', nets: 1 }, why: { pages: 904, devs: 7, limit: 84, week: false }, types: ['shapes'] }),
		it({ key: 'ip:203.0.113.77', kind: 'dropper', who: '203.0.113.77', why: { pages: 410, devs: 12, limit: 84, week: false }, types: ['shapes', 'text'], asked: 'turnstile' })],
		stats: { capped: false, types: { classic: c(420, 380, 31, 0, 0, 7), shapes: c(210, 140, 44, 0, 0, 11), turnstile: c(96, 81, 4, 6, 5, 3) }, rules: { '': { classic: c(400, 370, 25, 0, 0, 7) }, 'r-headless': { shapes: c(210, 140, 44, 0, 0, 11) }, override: { turnstile: c(96, 81, 4, 6, 5, 3) } } } }));
	// 2026.12.45: the browser check inside Android apps, as panel/appcheck.php counts it
	const app = (n, a, j, no, p) => ({ app: n, asked: a, js: j, nojs: no, passed: p, never: a - p }), arms = (a, p, b, q) => ({ 200: { asked: a, passed: p }, 503: { asked: b, passed: q } });
	const apps = (o) => fs.writeFileSync(path.join(data, 'app-check.json'), JSON.stringify(Object.assign({ at: now - 600, apps: [app('com.instagram.android', 640, 630, 2, 601), app('ir.example.shop.webview', 410, 212, 61, 118), Object.assign(app('', 37, 20, 3, 14), { more: 9 })],
		total: app('', 1087, 862, 66, 733), arms: arms(540, 431, 545, 302), scanners: 212, mixed: 2, capped: false }, o)));
	const part = async (sel) => (await page.goto(ROOT + '?r=captcha')) && page.locator(sel);
	fs.rmSync(path.join(data, 'app-check.json'), { force: true });
	check('apps: not counted yet', /Not counted yet/.test(await (await part('#ct-apps')).innerText()));
	apps({ apps: [], total: app('', 0, 0, 0, 0), arms: arms(0, 0, 0, 0), scanners: 3 });
	check('apps: nobody asked, the scanners are named', /No visitor inside an app/.test(await (await part('#ct-apps')).innerText()) && await page.getAttribute('[data-ac-scanners]', 'data-ac-scanners') === '3');
	apps({ arms: arms(99, 80, 545, 302) });
	check('apps: too few visitors to compare is said', /at least 100/.test(await (await part('[data-ac-res=few]')).innerText()));
	apps({}); await part('#ct-apps');
	const at = await page.evaluate(() => { const t = (x) => x.textContent.replace(/\s+/g, ' ').trim(), all = (q) => Array.from(document.querySelectorAll(q)).map(t);
		return { h: all('[data-ac-table=apps] th').join('|'), r: all('[data-ac-app]'), s: all('[data-ac-status]'), res: document.querySelector('[data-ac-res]').dataset.acRes, f: t(document.querySelector('#ct-apps .g-card-foot')), set: document.querySelector('[data-ac-set]').dataset.acSet }; });
	check('apps: the table, the rest as one row, the sum, both statuses with their rates and the result', at.h === 'App|Asked|Script started|No JavaScript|Passed|Never passed' && at.r.length === 4 && /^9 other apps/.test(at.r[2]) && /^All apps ?1,087 ?862 \(79 %\) ?66 \(6 %\) ?733 \(67 %\) ?354 \(33 %\)$/.test(at.r[3])
		&& /^200 ?540 ?431 \(80 %\)$/.test(at.s[0]) && /^503 ?545 ?302 \(55 %\)$/.test(at.s[1]) && at.res === '200' && /212 visitors/.test(at.f) && /2 visitors got both/.test(at.f) && at.set === 'test', JSON.stringify(at));
	if (SHOTS) { await page.locator('#ct-apps').screenshot({ path: SHOTS + '/apps-1440.png' }); }
	await page.click('[data-ac-set]'); await page.waitForLoadState('networkidle');
	const sel = page.locator('#f-challenge-app_status');
	check('apps: the link opens the setting, with three choices in words', await sel.isVisible() && await sel.inputValue() === 'test' && await sel.locator('option').count() === 3 && /503 for all/.test(await sel.textContent()));
	await sel.selectOption('200'); await Promise.all([page.waitForNavigation(), page.click('form[action="index.php?r=settings"] .gp-savebar button[type=submit]')]);
	check('apps: saved, the page shows it', await (await part('[data-ac-set]')).getAttribute('data-ac-set') === '200');
	// 2026.12.46: who tried the CAPTCHA and could not solve it, as panel/captchastuck.php counts it, at 1440 and 360 px, light and dark
	const IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
	const cs = (id, o) => Object.assign({ id: id.repeat(16), ip: '5.112.0.1', ua: IOS, asn: 197207, dev: '', devs: 0, type: 'shapes', n: 3, from: now - 33000, to: now - 600, by: 'settings', rule: '', score: 0, possible: '', products: 0, basket: 0, adds: 0 }, o);
	const stuck = (o) => fs.writeFileSync(path.join(data, 'captcha-stuck.json'), JSON.stringify(Object.assign({ at: now - 600, n: 131, possible: 3, looked: 131, capped: false, items: [
		cs('a', { dev: 'abcdefabcdef01234567abcd', devs: 1, n: 14, by: 'allowance', possible: 'session', products: 11 }), cs('b', { ip: '2001:db8:1234:5678:9abc:def0:1234:5678', ua: UA, asn: 58224, n: 4, by: 'rule', rule: 'r-headless', possible: 'basket', products: 7, basket: 2, adds: 2 }),
		cs('c', { devs: 2, by: 'override', possible: 'basket', basket: 1 }), cs('d', { ip: '10.3.0.1', ua: '<b>bot</b>', asn: 24940, n: 1240, by: 'score', score: 55 }), cs('e', { by: 'rule', rule: 'no-such-rule' })] }, o)));
	const dash = async () => { await page.goto(ROOT + '?r=dashboard'); return (await page.locator('[data-ov=stuck]').count()) ? page.locator('[data-ov=stuck]').innerText() : ''; };
	fs.rmSync(path.join(data, 'captcha-stuck.json'), { force: true });
	check('not solved: not counted yet is said, nothing on the Overview', /Not counted yet/.test(await (await part('#ct-stuck')).innerText()) && await dash() === '');
	stuck({ n: 0, possible: 0, looked: 0, items: [] }); check('not solved: nobody', /Nobody\. Every visitor/.test(await (await part('#ct-stuck')).innerText()) && await dash() === '');
	stuck({ n: 2, possible: 0, items: [cs('d', {})] }); check('not solved: only bots: nothing on the Overview', await dash() === '');
	stuck({}); const ovl = await dash(); check('not solved: one line on the Overview with the possible customers, and a link', /^3 possible customers tried the CAPTCHA in the last 7 days and could not solve it\. See who$/.test(ovl.trim()), ovl);
	if (SHOTS) { await page.locator('[data-ov=stuck]').screenshot({ path: SHOTS + '/overview-line.png' }); }
	await page.click('[data-ov=stuck] a'); await page.waitForLoadState('networkidle'); check('...that opens the list', /#ct-stuck$/.test(page.url()) && await page.locator('#ct-stuck').isVisible());
	const sk = await page.evaluate(() => { const t = (x) => x.innerText.replace(/\s+/g, ' ').trim(), all = (q) => Array.from(document.querySelectorAll('#ct-stuck ' + q)); return { h: all('th').map(t).join('|'), r: all('[data-cs-item]').map(t), by: all('[data-cs-item]').map((x) => x.dataset.csBy).join(), b: all('[data-cs-item]').map((x) => (x.querySelector('[data-cs-do],[data-cs-no]') || { dataset: {} }).dataset).map((d) => d.csDo || d.csNo || '').join(), x: t(document.querySelector('#ct-stuck')), html: all('b').length }; });
	check('not solved: every column that was asked for', /^Device\|IP address\|Network\|Browser\|Type\|Tries\|First and last\|Product pages\|Basket\|Asked by/i.test(sk.h), sk.h);
	check('...the rows, their cause and their buttons', sk.r.length === 5 && /Possible customer Normal browser session/.test(sk.r[0]) && / 14 /.test(sk.r[0]) && /Reading allowance/.test(sk.r[0]) && /Has a basket/.test(sk.r[1]) && /2 added/.test(sk.r[1]) && /2 devices/.test(sk.r[2]) && /Opened/.test(sk.r[2]) && /1,240/.test(sk.r[3]) && /\(55\)/.test(sk.r[3]) && !/Possible/.test(sk.r[3]) && /deleted rule/i.test(sk.r[4]) && sk.b === 'allow,allow,devices,allow,shared' && sk.html === 0, JSON.stringify(sk));
	check('...the joining by address and browser, that nothing is decided from it, and the sums are said', /joined by IP address and User-Agent/.test(sk.x) && /nothing is decided from it/.test(sk.x) && /131 visitors, 3 of them possible customers\. Shown: 5/.test(sk.x), sk.x);
	const m0 = await open(browser, 360); const looks = [];
	for (const [w, p] of [[1440, page], [360, m0.page]]) { for (const mode of ['light', 'dark']) {
		await p.goto(ROOT + '?r=captcha#ct-stuck'); await p.evaluate((m) => { document.documentElement.dataset.mode = m; }, mode);
		const s = await p.evaluate(() => { const c = document.querySelector('#ct-stuck').getBoundingClientRect(), off = Array.from(document.querySelectorAll('#ct-stuck button, #ct-stuck h2')).filter((e) => { const r = e.getBoundingClientRect(); return r.width && (r.left < c.left - 1 || (innerWidth < 500 && r.right > innerWidth + 1)); }).length; const t = document.querySelector('#ct-stuck .gp-table-wrap'); return { off, cut: t.scrollWidth > t.clientWidth + 1, wide: document.documentElement.scrollWidth > innerWidth }; });
		looks.push([w, mode, s.off, s.wide || s.cut]); if (SHOTS) { await p.locator('#ct-stuck').screenshot({ path: `${SHOTS}/stuck-${w}-${mode}.png` }); }
	} }
	check('not solved: fits at 1440 and 360 px, light and dark', looks.every((x) => x[2] === 0 && !x[3]), JSON.stringify(looks)); await m0.ctx.close();
	await page.goto(ROOT + '?r=captcha'); await page.click('[data-cs-item^=bbbb] [data-cs-do=allow]'); await page.waitForLoadState('networkidle');
	const done = await page.locator('#ct-stuck').innerText(); check('"Allow for 7 days": done, said beside the list, with an Undo', /is allowed without any check for 7 days/.test(done) && await page.locator('[data-cs-item^=bbbb] [data-cs-done=allowed]').count() === 1 && await page.locator('#ct-stuck [data-undo]').count() === 1, done.slice(0, 300));
	check('...and the Overview counts one less', /^2 possible customers/.test((await dash()).trim()));
	await page.goto(ROOT + '?r=overrides'); check('...it is a temporary override like any other', /2001:db8:1234:5678:9abc:def0:1234:5678/.test(await page.locator('main').innerText()));
	await page.goto(ROOT + '?r=settings#set-captcha'); check('settings: the support message can be set whatever the CAPTCHA mode is', await page.locator('[name="strings.sc_help"], #f-strings-sc_help').count() > 0);
	await page.goto(ROOT + '?r=captcha');
	const li = await page.evaluate(() => ({ n: document.querySelectorAll('[data-ct-item]').length, give: document.querySelectorAll('[data-ct-give]').length, st: document.querySelectorAll('[data-ct-stat]').length, ru: document.querySelectorAll('[data-ct-rule]').length, given: document.querySelectorAll('[data-ct-given]').length }));
	check('the list and the numbers are shown', li.n === 3 && li.give >= 2 && li.st === 3 && li.ru === 3 && li.given === 1, JSON.stringify(li));
	await shot(page, 'types', 1440);
	// ---- the order of the types (2026.12.40): two places changed, saved, shown again; a place twice is still an order
	const order = () => page.evaluate(() => Array.from(document.querySelectorAll('#ct-types input[name^="ord["]')).map((x) => [x.name.slice(4, -1), +x.value]).sort((a, b) => a[1] - b[1]).map((x) => x[0]).join());
	check('the order as shipped', await order() === 'shapes,text,turnstile,arcaptcha,recaptcha,classic', await order());
	await page.fill('#ct-types input[name="ord[text]"]', '1'); await page.fill('#ct-types input[name="ord[shapes]"]', '2');
	await page.click('#ct-types button[value=types]'); await page.waitForLoadState('networkidle');
	check('the order is saved', await order() === 'text,shapes,turnstile,arcaptcha,recaptcha,classic', await order());
	await page.fill('#ct-types input[name="ord[text]"]', '2'); await page.fill('#ct-types input[name="ord[shapes]"]', '1');
	await page.click('#ct-types button[value=types]'); await page.waitForLoadState('networkidle');
	// ---- Autopilot's fourth decision, with files as its job writes them
	const grp = { ua: UA, by: 'net', asn: 24940, cc: 'DE', nets: 1 }, met = { n: 1680, visitors: 6, passed: 6, basket: 0, paid: 0 };
	const why = (o) => Object.assign({ pages: 875, devs: 6, limit: 84, week: false, top: 28, source: 'paid', solved: ['shapes'] }, o), ap = (o) => Object.assign({ d: 4, who: '', g: null, asn: 24940, cc: 'DE', n: 1831, celse: '', from: now - 86400, to: now - 900, days: 2, stats: met }, o);
	const items = [ap({ key: 'grp:x', kind: 'group', act: 'rule', g: grp, ctype: 'text', why: why({}) }), ap({ key: 'dev:0123456789abcdef', kind: 'reader', act: 'captcha', who: '0123456789abcdef', ctype: 'turnstile', celse: 'later', why: why({ devs: 1, solved: ['shapes', 'text'] }) })];
	const left = [{ who: 'fedcba9876543210', why: 'notype', kind: 'reader' }, { who: grp, why: 'notype', kind: 'group' }, { who: '00112233445566aa', why: 'second', kind: 'reader' }];
	fs.writeFileSync(path.join(data, 'autopilot-preview.json'), JSON.stringify({ key: '', days: { now: { items: items, left: left, day: '' } }, items: items, at: now - 60, people: { limit: 84, week_limit: 197, source: 'paid', n: 400, top: 28, week_top: 66 } }));
	await page.goto(ROOT + '?r=autopilot');
	const pa = await page.evaluate(() => ({ types: document.querySelector('[data-ap-types]').innerText, sum: (document.querySelector('[data-ap-sum="4"]') || {}).innerText || '', no: (document.getElementById('ap-notype') || {}).innerText || '', t: (document.querySelector('[data-ap-table=preview]') || {}).innerText || '' }));
	check('Autopilot: the order of the types, the line of the decision, each action with its types, and who has solved them all', /shapes.*text.*Turnstile/is.test(pa.types) && /2 actions/.test(pa.sum) && /Turnstile/.test(pa.t) && /fedcba/.test(pa.no), JSON.stringify(pa));
	check('Autopilot: fits', await wide(page));
	await shot(page, 'autopilot', 1440);
	// ---- a known bot nothing verifies (2026.12.40)
	await page.goto(ROOT + '?r=settings#set-bots');
	const kb = page.locator('[name="f[known_bots]"]'), saveBots = async () => { await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), kb.evaluate((e) => e.form.requestSubmit())]); };
	await kb.evaluate((e) => { e.value = e.value.trim() + '\nshopbot'; e.dispatchEvent(new Event('input', { bubbles: true })); }); await saveBots();
	check('settings: a bot nothing verifies is asked about before it is saved', /Not saved yet: nothing would verify shopbot/.test(await page.locator('main').innerText()) && /shopbot/.test(await kb.inputValue()), (await page.locator('main').innerText()).slice(0, 500));
	await shot(page, 'bots-ask', 1440, false);
	await saveBots(); await page.goto(ROOT + '?r=settings#set-bots');
	check('settings: saved the second time, and the warning stays next to Known bots', await page.locator('[data-bots-open="shopbot"]').count() === 1);
	if (await page.locator('[data-bots-open]').isVisible()) { await page.locator('[data-bots-open]').scrollIntoViewIfNeeded(); }
	await shot(page, 'bots-open', 1440, false);
	await page.goto(ROOT + '?r=captcha');
	// ---- "Give it another CAPTCHA": a rule for the group, an override for the device; the owner confirms
	const rules = () => JSON.parse(fs.readFileSync(path.join(INSTALL, 'guard/rules.json'), 'utf8')).rules;
	const before = rules().length;
	await page.locator('[data-ct-item=group] [data-ct-give]').click(); await page.waitForLoadState('networkidle');
	const ed = await page.evaluate(() => { const b = document.querySelector('[data-rules=captype]'), f = b && b.closest('form').elements; return b ? { vis: b.checkVisibility(), t: f.captcha_type.value, a: (f.action && f.action.value) || '', opts: Array.from(f.captcha_type.options).map((o) => o.value) } : null; });
	check('the group: the rule editor opens with the CAPTCHA action and the next type, nothing saved yet', !!ed && ed.vis && ed.t === 'text' && ed.a === 'captcha' && rules().length === before, JSON.stringify(ed));
	check('...and offers the types in use only', !!ed && ed.opts.join() === ',classic,shapes,text,turnstile', JSON.stringify(ed));
	await shot(page, 'rule-editor', 1440);
	await page.goto(ROOT + '?r=rules&new=1&ctg=grp&ctype=turnstile#rule-editor');
	check('...for an outside service it says what takes its place: a puzzle the group has not solved', await page.inputValue('[name=captcha_else]') === 'text' && await page.locator('[data-rules=capelse]').isVisible());
	await shot(page, 'rule-editor-else', 1440);
	await page.selectOption('[name=captcha_else]', 'later');
	await page.locator('button[type=submit]:visible').filter({ hasText: /^Save/ }).first().click();
	await page.waitForLoadState('networkidle'); await page.waitForTimeout(300);
	let sv = rules().find((r) => r.captcha_type === 'turnstile');
	const warn = sv ? '' : (await page.locator('.gp-flash, .gp-error, .g-note').allInnerTexts()).join(' | '), any = page.locator('button[type=submit]:visible').filter({ hasText: /anyway/ });
	if (!sv && await any.count()) { const ack = page.locator('input[name=ack]'); await ack.check(); await any.first().click(); await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); sv = rules().find((r) => r.captcha_type === 'turnstile'); }
	check('saved by the owner: type, "try again later", this browser on this network', !!sv && sv.captcha_else === 'later' && sv.ua.values[0] === UA && sv.asn.values[0] === '24940' && sv.mode === 'enforce', JSON.stringify(sv) + ' ' + page.url() + ' ' + warn);
	// The fields follow the action.
	await page.goto(ROOT + '?r=rules&new=1');
	const act = await page.evaluate(() => { const b = document.querySelector('[data-rules=captype]'), f = b.closest('form'), e = f.querySelectorAll('[name=action]'), out = []; const set = (v) => { e.forEach((x) => { if (x.tagName === 'SELECT') { x.value = v; x.dispatchEvent(new Event('change', { bubbles: true })); } else if (x.value === v) { x.checked = true; x.dispatchEvent(new Event('change', { bubbles: true })); } }); out.push(b.checkVisibility()); }; ['block', 'captcha', 'challenge', 'captcha'].forEach(set); return out; });
	check('the "CAPTCHA type" field is there only while the action is CAPTCHA', act.join() === 'false,true,false,true', act.join());
	await page.goto(ROOT + '?r=captcha'); await page.locator('[data-ct-item=reader] [data-ct-give]').click(); await page.waitForLoadState('networkidle');
	const ov = await page.evaluate(() => { const s = document.querySelector('[data-ovr=ctype] select'); return s ? { t: s.value, id: s.closest('form').querySelector('[name=identity]').value } : null; });
	check('the device: the override form opens with it and the next type', !!ov && ov.t === 'text' && ov.id === '0123456789abcdef', JSON.stringify(ov));
	check('...and says what happens when an outside service does not load', /If it does not load, Strong text takes its place/.test(await page.locator('[data-ct-else]').first().innerText()));
	await shot(page, 'override', 1440, false);
	await page.locator('[data-ovr=ctype]').evaluate((e) => { e.closest('form').querySelector('button[value=captcha]').click(); }); await page.waitForLoadState('networkidle'); await page.waitForTimeout(300);
	const mk = page.locator('dialog[open] button[type=submit]').first(); if (await mk.count()) { await mk.click(); await page.waitForLoadState('networkidle'); }
	check('the override is listed with its type', /Strong text/.test(await page.locator('main').innerText()), page.url());
	// ---- the Block / allow menu
	await page.goto(ROOT + '?r=dashboard&view=details');
	await page.evaluate(() => { let e = document.querySelector('#dash-top'); while (e) { if (e.tagName === 'DETAILS') { e.open = true; } e = e.parentElement; } });
	await page.locator('#dash-top table[data-top=ips] a[data-qm]').first().click();
	await page.waitForFunction(() => { const d = document.getElementById('g-qm'); return d.open && d.querySelector('[data-qm-root]') && !d.hasAttribute('aria-busy'); });
	const more = page.locator('#g-qm .g-qm-more > summary'); if (await more.count()) { await more.first().click(); }
	await page.locator('#g-qm [data-qm-step=captcha] > summary').click();
	const qm = await page.evaluate(() => { const d = document.querySelector('#g-qm [data-qm-step=captcha]'); return { t: Array.from(d.querySelectorAll('[name=ctype] option, [name=ctype][type=radio]')).map((x) => x.value), dur: d.querySelectorAll('[name=ttl], [name=n], [name=unit]').length }; });
	check('the menu: CAPTCHA with a choice of type and duration', qm.t.includes('turnstile') && qm.t.includes('text') && qm.dur > 0, JSON.stringify(qm));
	check('...and what happens when a service does not load', await page.locator('#g-qm [data-ct-else]').isVisible());
	await shot(page, 'menu', 1440, false);
	await page.locator('#g-qm [data-qm-step=captcha] [name=ctype]').selectOption('turnstile'); await page.locator('#g-qm [data-qm-step=captcha] button[value=custom]').click();
	await page.locator('#g-qm [data-qm-msg]').waitFor();
	const said = await page.locator('#g-qm [data-qm-msg]').innerText();
	check('...said again when it is set', /Cloudflare Turnstile/.test(said) && /If it does not load, Strong (text|shapes) takes its place/.test(said), said);
	await shot(page, 'menu-set', 1440, false);
	await page.keyboard.press('Escape');
	// ---- reachability, one script not loading
	mode('');
	await page.goto(ROOT + '?r=captcha_reach');
	check('reachability: opening the page loads nothing from a service', await page.locator('#reach-frames iframe').count() === 0 && /Not tested/.test(await page.locator('#reach-browser').innerText()));
	let rr = await reached(page, 30000);
	check('reachability: every script loads in its frame and is timed', rr.length === 3 && rr.every((x) => x[2] && /ms/.test(x[1])), JSON.stringify(rr));
	mode('noscript'); rr = await reached(page, 30000);
	check('...a script that does not load is shown as such', rr.every((x) => !x[2]), JSON.stringify(rr)); mode('');
	await page.click('button[value=server]'); await page.waitForLoadState('networkidle');
	check('...from the server too', await page.locator('[data-reach-server] .g-ok').count() === 3, await page.locator('#reach-server').innerText());
	await reached(page, 30000); await page.waitForFunction(() => document.getElementById('reach-kept').textContent !== ''); await page.goto(ROOT + '?r=captcha_reach'); await reached(page, 30000);
	check('...earlier tests are kept', await page.locator('#reach-list tbody tr').count() >= 3);
	await shot(page, 'reach', 1440);
	// ---- ARCaptcha (2026.12.41): its hidden field is filled before the solve; a refused test shows the reply on its own page
	const ASEC = 'secret-panel-arc-77', widget = (w) => { const f = path.join(STANDIN, 'widget'); if (w) { fs.writeFileSync(f, w); } else { fs.rmSync(f, { force: true }); } };
	await page.goto(ROOT + '?r=captcha#ct-arcaptcha'); const af = page.locator('#ct-arcaptcha form').first();
	check('ARCaptcha: the help recommends the puzzle only', /puzzle only: the smart mode can let a client through/.test(await page.locator('#ct-arcaptcha').innerText()));
	await af.locator('[name=site]').fill('arc-site-panel'); await af.locator('[name=secret]').fill(ASEC); await af.locator('[name=hosts]').fill('shop.test');
	await af.locator('button[value=keys]').click(); await page.waitForLoadState('networkidle');
	for (const w of [1440, 360]) {
		mode('nocode'); await page.setViewportSize({ width: w, height: 900 });
		await page.goto(ROOT + '?r=captcha_try&type=arcaptcha'); await page.click('#standin'); await page.waitForSelector('#gv-reply');
		const t = await page.locator('main').innerText();
		check(w + ' px: success:false without a code: the reply, and what to check', /HTTP 200\s+success: false/.test(t) && /mode \(choose the puzzle only\)/.test(t) && /strictness/.test(t) && /domain of the site: shop\.test/.test(t) && await wide(page), t);
		await shot(page, 'try-refused', w);
	}
	await page.setViewportSize({ width: 1440, height: 900 });
	mode('echo'); await page.goto(ROOT + '?r=captcha_try&type=arcaptcha'); await page.click('#standin'); await page.waitForSelector('#gv-reply');
	const rep = await page.locator('#gv-reply').innerText();
	check('the reply is text, not markup, and names neither key nor the answer', rep.includes('<b>refused</b>') && await page.locator('#gv-reply b').count() === 0 && !/arc-site|secret-panel|echo~/.test(rep), rep);
	await page.goto(ROOT + '?r=captcha'); check('...and is on no other page', !/refused<|refused&lt;|HTTP 200/.test(await page.content()));
	mode(''); widget('puzzle');
	const STEPS = { 'solved at the first try': [], 'closed and opened again': ['close', 'open'], 'solved wrong first': ['wrong', 'wrong'], 'expired and opened again': ['expire', 'open'] };
	const tried = await Promise.all(Object.entries(STEPS).map(async ([name, steps]) => {
		const p = await ctx.newPage(), sent = []; p.setDefaultTimeout(9000);
		try { const open1 = async () => { await p.click('#standin'); await p.waitForTimeout(1300); };
		p.on('request', (r) => { if (r.method() === 'POST') { sent.push(r.postData()); } });
		await p.goto(ROOT + '?r=captcha_try&type=arcaptcha'); await open1();
		const filled = await p.inputValue('[name=arcaptcha-token]') !== '';
		for (const s of steps) { if (s === 'open') { await open1(); } else { await p.click('#st-' + s); await p.waitForTimeout(1300); } }
		const quiet = !await p.locator('#gv-m').isVisible();
		await p.click('#st-solve'); await p.waitForTimeout(1800);
		const early = sent.length, here = /captcha_try/.test(p.url());
		await p.waitForURL(/r=captcha#/); await p.close();
		return [name, filled && quiet && early === 0 && here && sent.length === 1 && /answer=ok~/.test(sent[0]), JSON.stringify([filled, quiet, early, here, sent])];
		} catch (e) { return [name, false, sent.join() + ' ' + p.url() + ' ' + e.message.slice(0, 80)]; }
	}));
	for (const [name, ok, x] of tried) { check('test the keys, ARCaptcha, ' + name + ': the page stays, nothing is sent before the callback, then one answer', ok, x); }
	await page.goto(ROOT + '?r=captcha&open=arcaptcha'); check('...and the keys pass', await page.locator('#ct-arcaptcha[data-ct-keys=ok]').count() === 1);
	widget('');
	// ---- the settings page points to the types
	await page.goto(ROOT + '?r=settings#set-captcha'); check('settings: the link opens the CAPTCHA tab', await page.locator('[data-set=captcha-types]').isVisible()); check('settings: a link to the types page and what is in use', await page.locator('[data-set=captcha-types]').count() === 1 && /Cloudflare Turnstile/.test(await page.locator('[data-set=captcha-types]').locator('..').innerText()));
	check('no error in the browser', errs.filter((e) => !/503/.test(e)).length === 0, errs.join(' | '));
	// ---- classic "Try it"
	await page.goto(ROOT + '?r=captcha_try&type=classic'); check('try it: the classic type has its picture', await page.locator('#try-classic img').count() === 1);
	// ---- a phone
	const m = await open(browser, 360);
	for (const [n, u] of [['types', '?r=captcha'], ['autopilot', '?r=autopilot'], ['bots-open', '?r=settings#set-bots'], ['reach', '?r=captcha_reach'], ['rule-editor', '?r=rules&new=1&ctg=grp&ctype=text#rule-editor'], ['override', '?r=overrides&new=0123456789abcdef&ctype=text#override-add'], ['rules', '?r=rules'], ['try-classic', '?r=captcha_try&type=classic']]) {
		await m.page.goto(ROOT + u); if (n === 'reach') { await reached(m.page, 30000); }
		check('360 px: ' + n + ' fits', await wide(m.page));
		if (SHOTS && n === 'types') { await m.page.locator('#ct-apps').screenshot({ path: SHOTS + '/apps-360.png' }); }
		await shot(m.page, n, 360);
	}
	check('360 px: no error in the browser', m.errs.length === 0, m.errs.join(' | '));
	await m.ctx.close();
	// ---- the Monitoring operator reads and changes nothing
	const o = await browser.newContext(), op = await o.newPage(); await login(op, 'viewer');
	await op.goto(ROOT + '?r=captcha');
	check('operator: sees who could not solve it, and has no button for them', await op.locator('[data-cs-item]').count() === 5 && await op.locator('#ct-stuck button').count() === 0);
	check('operator: sees the page, no keys form, no button to save', await op.locator('#ct-types').count() === 1 && await op.locator('#ct-keys form').count() === 0 && await op.locator('#ct-types button').count() === 0 && await op.locator('[data-ct-give]').count() === 0 && !(await op.content()).includes(SECRET));
	const st = (await op.goto(ROOT + '?r=captcha_reach')).status(); check('operator: no reachability page', st === 403, String(st));
	await o.close();
	// ---- switched off while a rule names it
	await page.goto(ROOT + '?r=captcha'); await page.uncheck('#ct-types input[type=checkbox][value=turnstile]'); await page.click('#ct-types button[value=types]'); await page.waitForLoadState('networkidle');
	check('switched off while a rule names it: the page says so, and the rule list too', await page.locator('[data-ct-unusable]').count() === 1);
	await shot(page, 'switched-off', 1440, false);
	await page.goto(ROOT + '?r=dashboard'); const al = await page.locator('main').innerText();
	check('...and an alert', /CAPTCHA type/i.test(al), al.slice(0, 400));
	await ctx.close(); await browser.close();
	console.log(passed + ' passed, ' + failed + ' failed');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.log('FAIL  ' + e.stack); process.exit(1); });
