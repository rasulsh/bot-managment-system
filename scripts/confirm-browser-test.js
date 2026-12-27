#!/usr/bin/env node
// A customer pays on a bank page of another site and comes back: which visitor does gv_confirm_customer() mark?
// Run by scripts/confirm-browser-test.sh (the shop, the guard and the log are set up there):
//
//   node scripts/confirm-browser-test.js <chromium|firefox> <shop port> <bank port> <work dir> <docs/16-ORDER-CONFIRMATION.md>
//
// The bank sends the customer back the way its page says: a form that posts itself (cross-site POST) or a redirect (GET). Checked in the
// guard's own log: the call in the callback marks a browser without a device id after a POST, the session flag and the call on the next
// page mark the visitor's device id, whatever SameSite the shop's session cookie has; one mark per payment; none without a payment.
const fs = require('fs');
const http = require('http');
const path = require('path');
const pw = require('playwright');

const [BROWSER, PORT, BPORT, WORK, GUIDE] = process.argv.slice(2);
if (!GUIDE) { console.error('Usage: node confirm-browser-test.js chromium|firefox SHOP_PORT BANK_PORT WORK_DIR GUIDE'); process.exit(2); }
const SHOP = 'http://shop.test:' + PORT, BANK = 'http://bank.test:' + BPORT;
let passed = 0, failed = 0;
const ok = (name, cond, extra) => { if (cond) { passed++; console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra !== undefined ? ' (' + extra + ')' : '')); } };

const rows = () => fs.readdirSync(WORK + '/logs').filter((f) => /^guard-\d+\.jsonl$/.test(f)).sort()
	.flatMap((f) => fs.readFileSync(path.join(WORK, 'logs', f), 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)));
const marks = () => rows().filter((r) => r.paid === 1);
const set = (name, value) => fs.writeFileSync(path.join(WORK, name), value);

// The gateway. Paying writes the file the shop's server asks for; cancelling does not, and still sends the customer back with "status=OK".
const bank = http.createServer((req, res) => {
	const u = new URL(req.url, BANK), ref = (u.searchParams.get('authority') || '').replace(/[^a-z0-9]/gi, ''), back = u.searchParams.get('back');
	const to = SHOP + '/index.php?route=payment/mygw/callback';
	if (u.pathname === '/pay') {
		res.setHeader('Content-Type', 'text/html');
		res.end('<!doctype html><title>Bank</title><a id="pay" href="/done?ok=1&authority=' + ref + '&back=' + back + '">Pay</a> <a id="cancel" href="/done?ok=0&authority=' + ref + '&back=' + back + '">Cancel</a>');
		return;
	}
	if (u.pathname === '/done') {
		if (u.searchParams.get('ok') === '1') { fs.writeFileSync(path.join(WORK, 'bank', ref + '.paid'), ''); }
		if (back === 'get') { res.writeHead(302, { Location: to + '&status=OK&authority=' + ref }); res.end(); return; }
		res.setHeader('Content-Type', 'text/html');
		res.end('<!doctype html><title>Bank</title><form method="post" action="' + to + '"><input name="authority" value="' + ref + '"><input name="status" value="OK"></form><script>document.forms[0].submit()</script>');
		return;
	}
	res.writeHead(404); res.end();
});

(async () => {
	await new Promise((r) => bank.listen(+BPORT, '127.0.0.1', r));
	// The two names exist in this browser only. Two registrable domains: two sites, as a shop and a bank are.
	const browser = await pw[BROWSER].launch(BROWSER === 'firefox'
		? { firefoxUserPrefs: { 'network.dns.localDomains': 'shop.test,bank.test', 'network.proxy.type': 0 } }
		: { args: ['--host-resolver-rules=MAP *.test 127.0.0.1', '--no-proxy-server'] });
	const ua = BROWSER === 'firefox' ? undefined : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/' + browser.version().split('.')[0] + '.0.0.0 Safari/537.36';
	let n = 0;
	// A new visitor who opens the shop and passes the JS challenge.
	const visitor = async () => {
		const ctx = await browser.newContext({ userAgent: ua, locale: 'en-US' });
		const page = await ctx.newPage();
		page.setDefaultTimeout(20000);
		await page.goto(SHOP + '/index.php?route=checkout/checkout&v=' + (++n));
		await page.waitForSelector('#sid');
		const gv = (await ctx.cookies(SHOP)).find((c) => c.name === '_gv');
		const mine = rows().filter((r) => r.act === 'allow' && (r.q || '').endsWith('checkout&v=' + n));
		return { ctx, page, gv, dev: mine.length ? mine[mine.length - 1].dev : '', sid: await page.textContent('#sid') };
	};
	// The visitor goes to the bank, pays (or cancels) and is sent back. Returns what this added to the log.
	const pay = async (v, way, back, button = '#pay') => {
		set('way', way);
		const before = marks().length, ref = 'r' + (++n);
		await v.page.goto(BANK + '/pay?authority=' + ref + '&back=' + back);
		await v.page.click(button);
		await v.page.waitForURL(/route=checkout\/(success|failure)/);
		await v.page.waitForSelector('h1');
		return { ref, title: await v.page.title(), cb: JSON.parse(fs.readFileSync(path.join(WORK, 'callback.json'), 'utf8')), marks: marks().slice(before) };
	};
	const PLACED = 'Your order has been placed!';
	const request = (r) => rows().find((x) => x.act && x.rid === r.of) || {};

	set('samesite', '');
	const v1 = await visitor(), v2 = await visitor();
	ok('the browser passed the JS challenge: it holds the token cookie (SameSite=Lax) and has a device id', !!v1.gv && v1.gv.sameSite === 'Lax' && !!v1.dev && v1.dev !== v2.dev, JSON.stringify([v1.gv && v1.gv.sameSite, v1.dev, v2.dev]));

	console.log('\n-- the call in the callback');
	let r = await pay(v1, 'direct', 'get');
	ok('a gateway that comes back with a GET: the token cookie travels, the mark holds the device id', r.title === PLACED && r.cb.m === 'GET' && r.cb.gv && r.marks.length === 1 && r.marks[0].who === 'browser' && r.marks[0].dev === v1.dev, JSON.stringify(r));
	r = await pay(v1, 'direct', 'post');
	ok('a gateway that comes back with a cross-site POST: the callback gets no token cookie', r.title === PLACED && r.cb.m === 'POST' && r.cb.gv === false, JSON.stringify(r.cb));
	ok('... so the mark is a browser WITHOUT a device id', r.marks.length === 1 && r.marks[0].who === 'browser' && r.marks[0].dev === '', JSON.stringify(r.marks));
	const same = new Set(rows().filter((x) => x.act && x.dev && x.ua === r.marks[0].ua && x.ip === r.marks[0].ip).map((x) => x.dev));
	ok('... and with a second visitor behind the same address, nothing tells which of the two devices paid', same.size === 2, same.size);

	for (const samesite of ['', 'Lax']) {
		console.log('\n-- the session flag and the call on the next page; session cookie ' + (samesite ? 'SameSite=' + samesite : 'without SameSite'));
		set('samesite', samesite);
		const v = await visitor();
		r = await pay(v, 'direct', 'post');
		ok('the call in the callback, for comparison: one mark WITHOUT a device id', r.marks.length === 1 && r.marks[0].who === 'browser' && r.marks[0].dev === '', JSON.stringify(r.marks));
		r = await pay(v, 'flag', 'post');
		ok('the callback is the same cross-site POST without the token cookie', r.title === PLACED && r.cb.m === 'POST' && r.cb.gv === false, JSON.stringify(r.cb));
		if (samesite) { ok('... in a new session: the shop\'s own cookie does not travel either, and the flag still arrives', r.cb.sid !== v.sid, r.cb.sid); }
		ok('... one mark, WITH this visitor\'s device id', r.marks.length === 1 && r.marks[0].who === 'browser' && r.marks[0].dev === v.dev && v.dev !== '', JSON.stringify([v.dev, r.marks]));
		ok('... made in the success page\'s request, not in the callback', r.marks.length === 1 && /route=checkout\/success/.test(request(r.marks[0]).q || '') && request(r.marks[0]).tok === 'v', JSON.stringify(request(r.marks[0] || {})));
		let before = marks().length;
		await v.page.reload(); await v.page.goto(SHOP + '/index.php?route=checkout/success');
		ok('... reloading the success page or opening it again marks nothing more', marks().length === before, marks().length - before);
		r = await pay(v, 'flag', 'post', '#cancel');
		ok('a payment that was not made ("status=OK" all the same): no mark', r.title === 'Payment failed' && r.marks.length === 0, JSON.stringify(r));
		before = marks().length;
		await v.page.goto(SHOP + '/index.php?route=checkout/success&gv_paid=1');
		ok('... nor on the success page after it, with the flag\'s name in the address', await v.page.title() === PLACED && marks().length === before);
		r = await pay(v, 'flag', 'get');
		ok('the flag also works for a gateway that comes back with a GET', r.marks.length === 1 && r.marks[0].dev === v.dev, JSON.stringify(r.marks));
		await v.ctx.close();
	}

	// The lines tested here are the lines of the guide.
	const shop = fs.readFileSync(WORK + '/shop/index.php', 'utf8'), guide = fs.readFileSync(GUIDE, 'utf8').split('\n').map((l) => l.trim());
	const part = (a, b) => shop.split('// guide: ' + a + '\n')[1].split(b)[0].split('\n').map((l) => l.trim()).filter(Boolean);
	const has = (lines) => guide.some((_, i) => lines.every((l, k) => guide[i + k] === l));
	ok('docs/16-ORDER-CONFIRMATION.md holds the same lines for the callback and for the success page', has(part('callback', '\n\t\t}')) && has(part('success', '// guide: end')) && has(part('direct', '\n\t\t}')));

	await browser.close();
	bank.close();
	console.log('\nPASS ' + passed + '  FAIL ' + failed + '  (' + BROWSER + ')');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error('FAIL  ' + (e && e.stack || e)); process.exit(1); });
