#!/usr/bin/env node
// The Request log's index search in a real browser (Playwright, headless Chromium), 2026.12.18.
//
//   node scripts/panel-logsearch-test.js <phase> <BASE_URL> <expect.json> [screenshot-dir]
//
// Run by scripts/panel-logsearch-test.sh, which writes the sample log and runs the background job between the phases (see there):
//   fallback, coverage, search, fresh, nodriver. Every check prints PASS / FAIL; the exit code is 1 when one failed.
const fs = require('fs');
const { chromium } = require('playwright');

const [PHASE, BASE, EXPECT, SHOTS] = process.argv.slice(2);
if (!PHASE || !BASE || !EXPECT) { console.error('Usage: node panel-logsearch-test.js PHASE BASE_URL EXPECT_JSON [SHOT_DIR]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/panel/index.php';
const EX = JSON.parse(fs.readFileSync(EXPECT, 'utf8'));
const USERS = { admin: ['admin', 'search-pass-12345'], op: ['search-op', 'op-search-pass-12345'], demo: ['search-demo', 'demo-search-pass-12345'] };
let failed = 0;
const check = (name, ok, extra) => { if (ok) { console.log('PASS  [' + PHASE + '] ' + name); } else { failed++; console.log('FAIL  [' + PHASE + '] ' + name + (extra !== undefined ? ' (' + extra + ')' : '')); } };
const shot = async (page, name) => { if (SHOTS) { await page.screenshot({ path: SHOTS + '/logsearch-' + name + '.png', fullPage: true }); } };

const login = async (browser, who, opt) => {
	const ctx = await browser.newContext(Object.assign({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: SHOTS ? 2 : 1, acceptDownloads: true }, opt || {}));
	const page = await ctx.newPage();
	page.on('pageerror', (e) => { failed++; console.log('FAIL  [' + PHASE + '] a script error on ' + page.url() + ': ' + e.message); });
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', USERS[who][0]);
	await page.fill('input[name=password]', USERS[who][1]);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
	return { ctx, page };
};
// The rows of the table (2026.12.22, Traffic): one <tr data-key> each; the address is the text of its link (the rest of the link is for a
// screen reader).
const ROWS = '[data-logs="rows"] > tr[data-key]';
const rowCount = (page) => page.locator('[data-lx="list"] ' + ROWS).count();
const rowIds = (page) => page.$$eval('[data-lx="list"] ' + ROWS, (els) => els.map((e) => e.getAttribute('data-key')));
const rowTimes = (page) => page.$$eval('[data-lx="list"] ' + ROWS + ' time', (els) => els.map((e) => Date.parse(e.getAttribute('datetime'))));
const ips = (page) => page.$$eval('[data-lx="list"] ' + ROWS + ' a[data-open]', (els) => els.map((e) => e.firstChild.textContent.trim()));
// The filters are a panel that the toolbar's button opens (a <details> with its own summary without JavaScript).
const openFilters = async (page) => {
	if (!(await page.locator('#tr-filters').evaluate((d) => d.open))) {
		const btn = page.locator('[data-tr="filters-open"]');
		await (await btn.isVisible() ? btn : page.locator('#tr-filters > summary')).click();
	}
};
// The request panel of the n-th row (its link), loaded.
const openRow = async (page, n) => {
	const link = page.locator('[data-lx="list"] ' + ROWS + ' a[data-open], [data-tr="list-body"] ' + ROWS + ' a[data-open]').nth(n);
	const key = await link.evaluate((a) => a.closest('tr').getAttribute('data-key'));
	await link.click();
	await page.waitForSelector('#g-dw .g-dw-body');
	return key;
};
const waitIdle = (page) => page.waitForFunction(() => { const b = document.querySelector('[data-lx="results"]'); return b && b.getAttribute('aria-busy') === 'false'; }, null, { timeout: 15000 });
const apiGet = async (ctx, qs) => { const r = await ctx.request.get(ROOT + '?r=logs&api=search' + (qs || ''), { maxRedirects: 0 }); let j = null; try { j = await r.json(); } catch (e) { j = null; } return { status: r.status(), j, type: r.headers()['content-type'] || '' }; };
const clearFilters = async (page) => { await page.goto(ROOT + '?r=logs'); };
const submitFilter = async (page, field, value) => {
	await openFilters(page);
	await page.fill('#fbar-logs [name="' + field + '"]', value);
	await page.click('#fbar-logs [data-fbar-apply]');
	await waitIdle(page);
};

// How far a page scrolls sideways at a phone width (0 = it fits). The viewport is put back after.
const sideways = async (page, width, url) => {
	const vp = page.viewportSize();
	await page.setViewportSize({ width, height: 800 });
	await page.goto(ROOT + url);
	const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	await page.setViewportSize(vp);
	return over;
};

(async () => {
	const browser = await chromium.launch();
	try {
		if (PHASE === 'fallback') {
			const { ctx, page } = await login(browser, 'admin');
			await page.goto(ROOT + '?r=logs');
			check('no index yet: the Request log is the day view, with a one-line notice that says why (not built yet)',
				await page.locator('[data-logs="lx-mode"][data-lx-mode="fallback"][data-lx-why="missing"]').count() === 1 && await page.locator('[data-logs="rows"] > tr[data-key]').count() > 0);
			check('...and the day view still pages by position (Older / Newer)', await page.locator('[data-logs="nav-bottom"]').count() === 1);
			const a = await apiGet(ctx);
			check('the JSON search answers 503 {ok:false, error:"index"} while there is no index', a.status === 503 && a.j && a.j.ok === false && a.j.error === 'index' && /json/.test(a.type), a.status);
			await page.goto(ROOT + '?r=jobs');
			check('Health and jobs: the index card says "Not built yet"', await page.locator('#jobs-logindex[data-lx-card="missing"]').count() === 1);
			await shot(page, 'fallback-jobs');
			const ow = await sideways(page, 360, '?r=jobs');
			check('Health and jobs at 360 px, card "Not built yet" (the long file path wraps): no sideways scroll', ow <= 1, ow);
			await ctx.close();
			const anon = await browser.newContext();
			const u = await apiGet(anon);
			check('auth required: without a session the JSON search answers 401 JSON (no redirect to the login page)', u.status === 401 && u.j && u.j.error === 'login' && /json/.test(u.type), u.status);
			const ud = await anon.request.get(ROOT + '?r=logs&ix=1&frag=1', { maxRedirects: 0 });
			check('...and a Details fragment without a session is a redirect to the login page, not data', ud.status() === 303);
			await anon.close();
			const demo = await login(browser, 'demo');
			const d = await apiGet(demo.ctx);
			check('role check: the Demo role gets 403 JSON from the search (the Request log is operator and admin only)', d.status === 403 && d.j && d.j.error === 'denied', d.status);
			await demo.ctx.close();
		}

		if (PHASE === 'coverage') {
			const { ctx, page } = await login(browser, 'admin');
			await page.goto(ROOT + '?r=logs');
			check('after the first job run: the Request log searches the index (badge), every retained day by default',
				await page.locator('[data-logs="lx-mode"][data-lx-mode="index"]').count() === 1 && /All retained days/.test(await page.locator('[data-lx="range"]').textContent()));
			check('...and says which retained days the index does not hold yet, with the way to build them', await page.locator('[data-lx="coverage"]').count() === 1
				&& await page.locator('[data-lx="coverage"] a[href*="r=jobs"]').count() === 1);
			await submitFilter(page, 'ip', '198.51.100.66');
			check('...a request of a day not indexed yet is not found by the search (empty state)', await page.locator('[data-lx="empty"]').count() === 1);
			await page.goto(ROOT + '?r=jobs');
			check('Health and jobs: the card shows index mode, the rows, the days and the PHP / SQLite of the web server',
				await page.locator('#jobs-logindex[data-lx-card="index"]').count() === 1 && /\d/.test(await page.locator('[data-lx="card-rows"]').textContent())
				&& /SQLite \d/.test(await page.locator('#jobs-logindex').textContent()));
			check('...older retained days missing: said so', await page.locator('[data-lx="card-missing"]').count() === 1);
			await shot(page, 'coverage-jobs');
			const oc = await sideways(page, 360, '?r=jobs');
			check('...at 360 px, in index mode with the missing days and the buttons: no sideways scroll', oc <= 1, oc);
			await page.goto(ROOT + '?r=jobs');
			await Promise.all([page.waitForNavigation(), page.click('[data-lx="card-backfill-btn"]')]);
			check('the admin\'s "Build for all retained days": a message in the card, the request shown until the job takes it',
				/Requested/.test(await page.locator('#jobs-logindex .gp-msg').textContent()) && /Requested/.test(await page.locator('[data-lx="card-backfill"]').textContent()));
			await page.goto(ROOT + '?r=audit');
			check('...and it is in Change history', /logindex_backfill|index/i.test(await page.locator('main').textContent()));
			await ctx.close();
			const op = await login(browser, 'op');
			await op.page.goto(ROOT + '?r=jobs');
			check('the operator sees the card but no buttons (the actions are admin only)', await op.page.locator('#jobs-logindex').count() === 1 && await op.page.locator('[data-lx="card-actions"]').count() === 0);
			const token = await op.page.getAttribute('input[name=csrf]', 'value').catch(() => '');
			const r = await op.ctx.request.post(ROOT + '?r=jobs', { form: { csrf: token || 'x', logindex: 'rebuild' }, maxRedirects: 0 });
			check('...and the operator\'s POST of an action is refused (403)', r.status() === 403, r.status());
			const s = await apiGet(op.ctx, '&ip=203.0.113.7');
			check('the operator may search (the Request log\'s own GET permission): 200 JSON with rows', s.status === 200 && s.j && s.j.ok === true && s.j.shown > 0, s.status);
			await op.ctx.close();
		}

		if (PHASE === 'search') {
			const { ctx, page } = await login(browser, 'admin');
			await page.goto(ROOT + '?r=logs');
			check('backfill done: no coverage notice any more', await page.locator('[data-lx="coverage"]').count() === 0);
			check('all retained days, newest first: 100 rows, the total, the search time', await rowCount(page) === 100
				&& (await page.locator('[data-lx="total"]').textContent()).includes(EX.total.toLocaleString('en-US')) && /Search time: \d/.test(await page.locator('[data-lx="took"]').textContent()),
				await page.locator('[data-lx="total"]').textContent());
			const t0 = await rowTimes(page);
			// Every row has its full date on hover; a row of an earlier day shows it too (today's rows show the time alone).
			const dated = await page.$$eval('[data-lx="list"] ' + ROWS + ' time', (els) => els.map((e) => ({ text: e.textContent.trim(), title: e.getAttribute('title') })));
			const newestDay = dated.length ? dated[0].title.slice(0, 10) : '';
			check('...the rows carry the date (they span days; today\'s the time alone) and are newest first', t0.every((t, i) => i === 0 || t <= t0[i - 1]) && dated.length === 100
				&& dated.every((d) => /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(d.title)
					&& (d.text === d.title.slice(11) ? d.title.slice(0, 10) === newestDay : d.text === d.title.slice(5, 10) + ' ' + d.title.slice(11))), JSON.stringify(dated.slice(0, 3)));
			if (SHOTS) { await page.screenshot({ path: SHOTS + '/logsearch-search-all.png' }); }

			// 1. AJAX: no page load, the loading state while the answer is on its way, the address bar follows.
			await page.evaluate(() => { window.__noReload = 1; });
			let release;
			const gate = new Promise((res) => { release = res; });
			await page.route(/api=search/, async (route) => { await gate; await route.continue(); });
			await openFilters(page);
			await page.fill('#fbar-logs [name="ip"]', '203.0.113.7');
			await page.click('#fbar-logs [data-fbar-apply]');
			await page.waitForSelector('[data-lx="busy"]:not([hidden])');
			check('Apply fetches the search: a spinner with "Searching…", Apply disabled, the results marked busy',
				/Searching/.test(await page.locator('[data-lx="busy"]').textContent()) && await page.locator('[data-lx="busy"] .g-spin').count() === 1
				&& await page.locator('#fbar-logs [data-fbar-apply]').isDisabled() && await page.getAttribute('[data-lx="results"]', 'aria-busy') === 'true');
			await shot(page, 'search-busy');
			release();
			await waitIdle(page);
			await page.unroute(/api=search/);
			const ipsShown = await ips(page);
			check('...the answer replaces the rows: every row of that address on every day (' + EX.ip7 + ')', ipsShown.length === EX.ip7 && ipsShown.every((x) => x === '203.0.113.7'), ipsShown.length);
			check('...without a page load, Apply enabled again, the spinner gone', await page.evaluate(() => window.__noReload === 1) && !(await page.locator('#fbar-logs [data-fbar-apply]').isDisabled())
				&& await page.locator('[data-lx="busy"]').isHidden());
			check('...the address bar has the filter (history.replaceState), so a reload and Share link reproduce it', /[?&]ip=203\.0\.113\.7/.test(page.url())
				&& /ip=203\.0\.113\.7/.test(await page.getAttribute('[data-logs="share"]', 'href')) && /ip=203\.0\.113\.7.*export=csv|export=csv.*ip=203\.0\.113\.7/.test(await page.getAttribute('[data-logs="export"]', 'href')));
			check('...the filter is a chip of the bar', await page.locator('[data-tr="chips"] [data-chip="ip"]').count() === 1);
			check('...the total is exact: ' + EX.ip7, (await page.locator('[data-lx="total"]').textContent()).trim() === 'Matches: ' + EX.ip7);
			await page.reload();
			check('a reload of that address: the same search, rendered by the server', (await ips(page)).length === EX.ip7 && await page.inputValue('#fbar-logs [name="ip"]') === '203.0.113.7');

			// 2. A new search cancels the one still running.
			const aborted = [];
			page.on('requestfailed', (rq) => { if (/api=search/.test(rq.url())) { aborted.push(rq.url()); } });
			let slow = true;
			await page.route(/api=search/, async (route) => { if (slow) { slow = false; await new Promise((r) => setTimeout(r, 1500)); } await route.continue().catch(() => {}); });
			await openFilters(page);
			await page.fill('#fbar-logs [name="ip"]', '203.0.113.21');
			await page.click('#fbar-logs [data-fbar-apply]');
			await page.waitForSelector('[data-lx="busy"]:not([hidden])');
			await page.fill('#fbar-logs [name="ip"]', '');
			await page.evaluate(() => { const f = document.getElementById('fbar-logs'); f.requestSubmit ? f.requestSubmit() : f.dispatchEvent(new Event('submit', { cancelable: true })); });
			await waitIdle(page);
			await page.waitForTimeout(1700);
			await page.unroute(/api=search/);
			check('a second search while the first runs aborts the first (AbortController) and shows only its own result',
				aborted.some((u) => /ip=203\.0\.113\.21/.test(u)) && !/ip=203\.0\.113\.21/.test(page.url()) && await rowCount(page) === 100, aborted.length + ' aborted, url ' + page.url());

			// 3. An error: a message with Retry; Retry repeats the search.
			await page.route(/api=search/, (route) => route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>oops</h1>' }));
			await submitFilter(page, 'ip', '203.0.113.7');
			check('a failed search: an error with a Retry button, the earlier rows left alone', await page.locator('[data-lx="error"]').isVisible() && await page.locator('[data-lx="retry"]').isVisible()
				&& /failed/.test(await page.locator('[data-lx="error-text"]').textContent()));
			await shot(page, 'search-error');
			await page.unroute(/api=search/);
			await page.click('[data-lx="retry"]');
			await waitIdle(page);
			check('...Retry runs it again: the rows, the error gone', await page.locator('[data-lx="error"]').isHidden() && (await ips(page)).length === EX.ip7);

			// 4. The empty state.
			await clearFilters(page);
			await submitFilter(page, 'ua', 'no-such-agent-zzz');
			check('no match: the empty state, 0 shown, no Load more', await page.locator('[data-lx="empty"]').count() === 1 && (await page.locator('[data-lx="shown"]').textContent()).trim() === '0'
				&& await page.locator('[data-lx="more"]').count() === 0);

			// 5. LIKE wildcards are text: "Weird_Bot%" finds only that user agent, not WeirdXBotZ.
			await submitFilter(page, 'ua', 'Weird_Bot%');
			check('User-Agent contains "Weird_Bot%": only the ' + EX.weird + ' rows with that text (% and _ are not wildcards)', await rowCount(page) === EX.weird, await rowCount(page));

			// 6. Load more: keyset pages of 100, appended, nothing twice, newest first, to the end.
			await clearFilters(page);
			await openFilters(page);
			await page.selectOption('#fbar-logs [name="act"]', 'allow').catch(async () => { await page.fill('#fbar-logs [name="act"]', 'allow'); });
			await page.click('#fbar-logs [data-fbar-apply]');
			await waitIdle(page);
			check('Action is allow: 100 rows and a Load more button', await rowCount(page) === 100 && await page.locator('[data-lx="more"]').count() === 1);
			let guard = 0;
			while (await page.locator('[data-lx="more"]').count() === 1 && guard++ < 20) {
				const before = await rowCount(page);
				await page.click('[data-lx="more"]');
				await page.waitForFunction((n) => document.querySelectorAll('[data-lx="list"] [data-logs="rows"] > tr[data-key]').length > n || !document.querySelector('[data-lx="more"]'), before, { timeout: 15000 });
				await waitIdle(page);
			}
			const all = await rowIds(page), times = await rowTimes(page);
			check('Load more appends the next pages until the end: every allow row once (' + EX.allow + '), newest first, "No more matching requests"',
				all.length === EX.allow && new Set(all).size === all.length && times.every((t, i) => i === 0 || t <= times[i - 1]) && await page.locator('[data-lx="end"]').count() === 1, all.length);
			check('...the shown count follows (' + EX.allow + '), every row in one table (a real one, so assistive technology counts them), and the phone list has them too',
				(await page.locator('[data-lx="shown"]').textContent()).replace(/,/g, '') === String(EX.allow) && await page.locator('[data-lx="list"] table[data-logs="table"]').count() === 1
				&& await page.locator('[data-lx="list"] [data-logs="cards"] a[data-key]').count() === EX.allow);
			check('...the address bar stays the search, not a page of it (no before=)', !/before=/.test(page.url()) && /act=allow/.test(page.url()));

			// 7. The request panel from the index, then the original line on demand (on a row added by Load more).
			await openRow(page, (await rowCount(page)) - 1);
			await page.click('#g-dw [data-logs="all-fields"] > summary');
			await page.waitForSelector('#g-dw [data-lx="ix-note"]');
			check('A row added by Load more opens the request panel beside the list, built from the index (said so), with "Load the full original line"',
				await page.locator('#g-dw a[data-lx-raw]').count() === 1 && await page.locator('#g-dw').getAttribute('role') === 'dialog'
				&& /Built from the search index/.test(await page.locator('#g-dw [data-lx="ix-note"]').innerText()));
			await page.click('#g-dw a[data-lx-raw]');
			await page.waitForSelector('#g-dw [data-lx="raw"]');
			const rawText = await page.locator('#g-dw [data-lx="raw-line"]').textContent();
			const outText = await page.locator('#g-dw [data-lx="raw-out"]').textContent().catch(() => '');
			check('...the original line loads by file and offset: every field the guard wrote (referer, counters), and its outcome', /"ref": "https:\/\/example\.test\/r\d+"/.test(rawText) && /"cdh": 2/.test(rawText)
				&& (() => { const m = /"rid": "[a-z0-9]{2}(\d{6})"/.exec(rawText); return m && (Number(m[1]) % 3 === 2 ? outText === '' : /"st":\s*200/.test(outText)); })()
				&& /"rid": "(td|yd|d3|d6)\d{6}"/.test(rawText) && /guard-\d{8}\.jsonl/.test(await page.locator('#g-dw [data-lx="raw"]').textContent()));
			if (SHOTS) { await page.locator('#g-dw').screenshot({ path: SHOTS + '/logsearch-search-details.png' }); }
			await page.keyboard.press('Escape');
			check('...Escape closes the panel', await page.locator('#g-dw').isHidden());

			// 8. Older days found after the backfill; the hour link of the dashboard chart; the quick links of Look up.
			await page.goto(ROOT + '?r=logs&ip=198.51.100.66');
			check('after the backfill a request of a 6-day-old (compressed) day is found: ' + EX.ip66, (await ips(page)).length === EX.ip66);
			const old = (await page.locator('[data-lx="list"] ' + ROWS + ' time').first().textContent()).trim();
			check('...and its row shows the day, not only the time', /^\d\d-\d\d \d\d:\d\d:\d\d$/.test(old), old);
			const hours = Object.keys(EX.ip7_hour).sort();
			const yday = EX.days[1];
			if (hours.length) {
				const h = hours[0];
				await page.goto(ROOT + '?r=logs&ip=203.0.113.7&date=' + yday + '&t=' + h + ':00');
				check('the dashboard chart\'s hour link (date=YYYYMMDD&t=HH:00) opens that hour: ' + EX.ip7_hour[h] + ' rows', (await ips(page)).length === EX.ip7_hour[h]
					&& /\d{4}-\d{2}-\d{2} \d{2}:00 to/.test(await page.locator('[data-lx="range"]').textContent()), (await ips(page)).length);
			}
			await page.goto(ROOT + '?r=identity&id=203.0.113.7');
			const lk = page.locator('main a[href*="r=logs"][href*="ip=203.0.113.7"]').first();
			const hasLink = await lk.count() === 1;
			if (hasLink) { await Promise.all([page.waitForNavigation(), lk.click()]); }
			check('Look up a visitor: its link into the Request log opens the index search with the filter applied', hasLink && await page.locator('[data-logs="lx-mode"][data-lx-mode="index"]').count() === 1
				&& (await ips(page)).length === EX.ip7);
			await page.goto(ROOT + '?r=logs&act=403');
			check('a Dashboard top-list style link (r=logs&act=403): the index search with the filter applied', await page.locator('[data-tr="chips"] [data-chip="act"]').count() === 1 && await rowCount(page) === 100);

			// 8b. F-22 (2026.12.21): an action from a row's panel comes back to the same search, the same page of it and the row, with the
			// message at the row. (Without a Redis the message is the refusal; the way back is the same.)
			const apply = async () => {
				const quick = '#g-dw form[data-logs="quick"]';
				await page.click(quick + ' label:has(input[name="override"][value="deny"])');
				await page.selectOption(quick + ' select[name="ttl"]', '900');
				await Promise.all([page.waitForNavigation(), page.click(quick + ' button[type="submit"]')]);
				await page.waitForTimeout(300);
			};
			// Where the message landed: the row right above it, and whether it is on screen (not behind the sticky header).
			const landed = () => page.evaluate(() => {
				const m = Array.from(document.querySelectorAll('[data-gp-msg]')).find((x) => x.getClientRects().length > 0), tr = m ? m.closest('tr.g-msgrow') : null;
				const above = tr ? tr.previousElementSibling : null, r = m ? m.getBoundingClientRect() : null;
				const head = document.querySelector('.g-top'), under = head ? head.getBoundingClientRect().bottom : 0;
				return { url: location.search, key: above ? above.getAttribute('data-key') : null, seen: !!r && r.top >= under && r.bottom <= innerHeight };
			});
			const block = async (n) => {
				const key = await openRow(page, n);
				await apply();
				const l = await landed();
				return Object.assign(l, { inRow: l.key === key });
			};
			await page.goto(ROOT + '?r=logs&act=allow&x=0');
			let bk = await block(60);
			check('F-22 a block from a row of a filtered search returns to that search, with the message at the row, on screen', /[?&]r=logs/.test(bk.url) && /act=allow/.test(bk.url) && /x=0/.test(bk.url) && bk.inRow && bk.seen, JSON.stringify(bk));
			await page.goto(ROOT + '?r=logs&act=allow&x=0');
			await page.click('[data-lx="more"]'); await waitIdle(page);
			await page.waitForFunction(() => document.querySelectorAll('[data-lx="list"] [data-logs="rows"] > tr[data-key]').length > 160);
			const deepKey = await openRow(page, 150);
			await page.click('#g-dw [data-logs="all-fields"] > summary');
			await page.click('#g-dw a[data-lx-raw]');
			await page.waitForSelector('#g-dw [data-lx="raw"]');
			await apply();
			const deep = await landed();
			check('F-22 ...from a row that Load more added (and from its original line): the page of the search that has the row', /act=allow/.test(deep.url) && /before=\d+/.test(deep.url) && deep.key === deepKey, JSON.stringify([deep, deepKey]));
			await page.goto(ROOT + '?r=logs&view=day&act=allow&x=0&n=100');
			const older = page.locator('[data-logs="older"]').first();
			if (await older.count()) { await Promise.all([page.waitForNavigation(), older.click()]); }
			const dayFirst = await page.locator('[data-logs="rows"] time').first().getAttribute('datetime');
			bk = await block(60);
			check('F-22 ...and in the Day view: the same filter, page size and position in the day', /act=allow/.test(bk.url) && /n=100/.test(bk.url) && /pos=\d+/.test(bk.url) && bk.inRow && bk.seen
				&& await page.locator('[data-logs="rows"] time').first().getAttribute('datetime') === dayFirst, JSON.stringify(bk));
			await page.goto(ROOT + '?r=logs&act=403');

			// 9. Export CSV of the page: the rows read back from their original lines.
			const [dl] = await Promise.all([page.waitForEvent('download'), page.click('[data-logs="export"]')]);
			const csv = fs.readFileSync(await dl.path(), 'utf8').trim().split('\n');
			check('Export CSV (this page): a header and 100 rows, with the columns only the original line has (rep, by)', csv.length === 101 && /rep/.test(csv[0]) && csv.slice(1).every((l) => /,403,/.test(l) && /,7,/.test(l)), csv.length);

			// 10. Without JavaScript: the form and Load more still work as plain links.
			const nojs = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 1280, height: 900 } });
			for (const c of await ctx.cookies()) { await nojs.addCookies([c]); }
			const np = await nojs.newPage();
			await np.goto(ROOT + '?r=logs&act=allow');
			const firstPage = await rowIds(np);
			await Promise.all([np.waitForNavigation(), np.click('[data-lx="more"]')]);
			const second = await rowIds(np);
			check('without JavaScript: Load more is a link to the next page (before=<id>): 100 older rows, none of the first page, a way back',
				/before=\d+/.test(np.url()) && second.length === 100 && second.every((id) => !firstPage.includes(id)) && await np.locator('[data-lx="newest"]').count() === 1);
			await openFilters(np);
			await np.selectOption('#fbar-logs [name="act"]', '').catch(async () => { await np.fill('#fbar-logs [name="act"]', ''); });
			await np.fill('#fbar-logs [name="ip"]', '203.0.113.7');
			await Promise.all([np.waitForNavigation(), np.click('#fbar-logs [data-fbar-apply]')]);
			check('...and Apply submits the form as a page: the filter in the address, its rows', /ip=203\.0\.113\.7/.test(np.url()) && (await ips(np)).length === EX.ip7);
			await nojs.close();

			// 11. Turn the index off (Health and jobs): the day view and its notice; on again: the search.
			await page.goto(ROOT + '?r=jobs');
			await page.locator('#jobs-logindex details.g-fold').evaluate((d) => { if (!d.open) { d.querySelector('summary').click(); } });      // folded while all is well
			await Promise.all([page.waitForNavigation(), page.click('[data-lx="card-off-btn"]')]);
			check('Turn the index off: the card says so', await page.locator('#jobs-logindex[data-lx-card="off"]').count() === 1 && await page.locator('[data-lx="card-on-btn"]').count() === 1);
			await page.goto(ROOT + '?r=logs');
			check('...the Request log is the day view with the notice (turned off)', await page.locator('[data-logs="lx-mode"][data-lx-why="off"]').count() === 1 && await page.locator('[data-logs="nav-bottom"]').count() === 1);
			const off = await apiGet(ctx);
			check('...the JSON search answers 503 error "index"', off.status === 503 && off.j && off.j.error === 'index');
			await page.goto(ROOT + '?r=jobs');
			await Promise.all([page.waitForNavigation(), page.click('[data-lx="card-on-btn"]')]);
			await page.goto(ROOT + '?r=logs');
			check('Turn it on again: the search is back', await page.locator('[data-logs="lx-mode"][data-lx-mode="index"]').count() === 1);
			await page.goto(ROOT + '?r=logs&view=day');
			check('the Day view link: the day pager on purpose, with a link back to the search', await page.locator('[data-logs="lx-mode"][data-lx-mode="day"] a[data-logs="lx-all"]').count() === 1
				&& await page.locator('[data-logs="nav-bottom"]').count() === 1);
			await page.setViewportSize({ width: 390, height: 844 });
			await page.goto(ROOT + '?r=logs');
			const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
			check('at 390 px the search page does not scroll sideways', over <= 1, over);
			await shot(page, 'search-390');
			await ctx.close();
		}

		if (PHASE === 'fresh') {
			// 2026.12.18: "Index up to HH:MM:SS". A request the guard logs after the job's last run is not in the results yet, and the line above
			// them says up to when they go; after the job's next run the same page (Apply, no reload) finds it and the line moves on.
			const { execFileSync } = require('child_process');
			const { ctx, page } = await login(browser, 'admin');
			const at = (sel) => page.getAttribute(sel, 'datetime').then((v) => Date.parse(v));
			const d = new Date();
			const logFile = process.env.LX_BG + '/logs/guard-' + d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0') + '.jsonl';
			const tsNew = Date.now() / 1000;
			fs.appendFileSync(logFile, JSON.stringify({ v: 5, rid: 'fresh00000001', ts: Math.round(tsNew * 1000) / 1000, ip: '203.0.113.251', ua: 'fresh-test', uah: 'f'.repeat(12), m: 'GET', p: '/fresh',
				q: '', aj: 0, nav: 1, gate: 1, tok: 'v', dev: 'dev-fresh', sf: 'navigate', al: 1, hc: 9, sc: 0, esc: 0, rs: [], rd: 0, hp: 0, bot: '', ref: '', botv: '', rep: 0, ml: -1, clf: -1,
				hold: 0, ovr: '', act: 'allow', sh: 0, ms: 1.5 }) + '\n');
			await page.goto(ROOT + '?r=logs');
			const line = (await page.locator('[data-lx="fresh-wrap"]').innerText()).replace(/\s+/g, ' ').replace(/^\s*·\s*/, '').trim();
			const t1 = await at('[data-lx="fresh-at"]');
			const api1 = await apiGet(ctx, '');
			check('the results card says up to when the index goes: "' + line + '"', await page.locator('[data-lx="bar"] [data-lx="fresh-wrap"]').isVisible()
				&& /^Index up to \d\d:\d\d:\d\d ?· ?newer requests appear within a minute/.test(line), line);
			check('...the time is the job\'s last complete read (the JSON answer\'s fresh_at), before the request just logged', t1 === api1.j.fresh_at * 1000 && t1 <= tsNew * 1000, [t1, api1.j.fresh_at, tsNew]);
			await page.evaluate(() => { window.__noReload = 1; });
			await submitFilter(page, 'ip', '203.0.113.251');
			check('...and that request is not found yet (the empty state), the line still shown', await page.locator('[data-lx="empty"]').count() === 1 && await page.locator('[data-lx="fresh-wrap"]').isVisible());
			await shot(page, 'fresh-before');
			execFileSync(process.env.LX_PHP, ['scripts/logindex.php', 'cron'], { cwd: process.env.LX_BG, stdio: 'ignore' });
			await openFilters(page);
			await page.click('#fbar-logs [data-fbar-apply]');
			await waitIdle(page);
			const t2 = await at('[data-lx="fresh-at"]');
			check('after the job\'s next run, Apply on the same page (no reload) finds it, and the line moved on to a time after it', await rowCount(page) === 1
				&& (await ips(page))[0] === '203.0.113.251' && t2 > t1 && t2 >= Math.floor(tsNew) * 1000 && await page.evaluate(() => window.__noReload === 1), [t1, t2, tsNew]);
			await shot(page, 'fresh-after');
			await ctx.close();
		}

		if (PHASE === 'nodriver') {
			const { ctx, page } = await login(browser, 'admin');
			await page.goto(ROOT + '?r=logs');
			check('a PHP without pdo_sqlite and sqlite3 (simulated): the Request log is the day view with its notice, nothing fatal',
				await page.locator('[data-logs="lx-mode"][data-lx-why="no_driver"]').count() === 1 && await page.locator('[data-logs="rows"] > tr[data-key]').count() > 0);
			const a = await apiGet(ctx);
			check('...the JSON search answers 503 error "index"', a.status === 503 && a.j && a.j.error === 'index');
			await page.goto(ROOT + '?r=jobs');
			check('...Health and jobs says the extension is missing', await page.locator('#jobs-logindex[data-lx-card="no_driver"]').count() === 1 && await page.locator('[data-lx="card-driver"]').count() === 1);
			await shot(page, 'nodriver-jobs');
			await ctx.close();
		}
	} catch (e) {
		failed++;
		console.log('FAIL  [' + PHASE + '] the test stopped: ' + (e && e.stack ? e.stack.split('\n').slice(0, 3).join(' | ') : e));
	}
	await browser.close();
	process.exit(failed ? 1 : 0);
})();
