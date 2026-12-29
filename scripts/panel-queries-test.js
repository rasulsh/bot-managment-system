#!/usr/bin/env node
// System -> Export -> Queries in a real browser (Playwright, headless Chromium), 2026.12.44.
//
//   node scripts/panel-queries-test.js <BASE_URL> <panel-path> <user> <password> [screenshot-dir] <install-dir> [operator-user operator-password]
//
// Run by scripts/panel-layout-test.sh (part "queries") against its throw-away panel. The script starts the background job itself, as the
// worker's cron line does. Checks: paste, Run, "waiting", the result appears without a reload and typed text stays; an error in one query beside
// a result; Download gives the .txt; a cell with HTML is shown as text; Copy the schema fills the clipboard; the daily report; a text that is
// refused stays in the box; no CSRF token or a wrong one: nothing is asked for; the operator gets 403 for each button; one line in the Audit log
// per run; 360, 390 and 1440 px, light and dark, without a horizontal scroll.
const fs = require('fs');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');

const [BASE, PANEL, USER, PASS, SHOTS, DIR, OPUSER, OPPASS] = process.argv.slice(2);
if (!BASE || !USER || !PASS || !DIR) { console.error('Usage: node panel-queries-test.js BASE_URL PANEL_PATH USER PASSWORD SHOT_DIR INSTALL_DIR [OP_USER OP_PASS]'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
let failed = 0;
const check = (name, ok, extra) => { if (ok) { console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + String(extra).slice(0, 500) + ')' : '')); } };
const job = () => execFileSync('bash', [DIR + '/scripts/queries-cron.sh'], { stdio: 'inherit' });
const login = async (browser, user, pass, opt) => {
	const ctx = await browser.newContext(Object.assign({ viewport: { width: 1440, height: 900 }, acceptDownloads: true, permissions: ['clipboard-read', 'clipboard-write'] }, opt || {}));
	const page = await ctx.newPage();
	await page.goto(ROOT + '?r=login');
	await page.fill('input[name=username]', user);
	await page.fill('input[name=password]', pass);
	await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
	return { ctx, page };
};
const q = (n) => '[data-q=' + n + ']';
const press = (page, n) => Promise.all([page.waitForNavigation(), page.click(q(n))]);
const TEXT = "-- name: Busiest addresses\nSELECT ip, net(asn) AS network, count(*) AS n, max(ua) AS user_agent FROM log GROUP BY ip ORDER BY n DESC;\n-- name: A wrong one\nSELECT nope FROM log;\n"
	+ "-- name: Not allowed\nDELETE FROM requests;\n-- name: <b>HTML</b>\nSELECT '<img src=x onerror=alert(1)>' AS \"<i>c</i>\", '09121234567' AS tel, NULL AS none;\n-- name: Many rows\nSELECT id, at(id) AS time, ip, act FROM log ORDER BY id DESC;";

(async () => {
	const browser = await chromium.launch();
	const problems = [];
	const { ctx, page } = await login(browser, USER, PASS);
	page.on('pageerror', (e) => problems.push('pageerror: ' + e.message));
	page.on('console', (m) => { if (m.type() === 'error') { problems.push('console: ' + m.text()); } });
	page.on('dialog', (d) => { problems.push('dialog'); d.dismiss(); });
	await page.goto(ROOT + '?r=export');
	check('the section is on the Export page; the mask option is off; nothing to download yet', (await page.locator('#queries h2').textContent()) === 'Queries' && !(await page.isChecked(q('mask'))) && (await page.locator(q('download')).count()) === 0);

	await page.click(q('copy'));
	await page.waitForFunction(() => document.querySelector('[data-q=copy]').textContent === 'Copied', null, { timeout: 5000 }).catch(() => {});
	const clip = await page.evaluate(() => navigator.clipboard.readText());
	check('Copy the schema: version, days, tables with rows, functions', /^Bot Guard \d/.test(clip) && /Days: \d{8} to \d{8}/.test(clip) && /log \([\d,]+ rows\)/.test(clip) && /since\(days\)/.test(clip) && /  allowance: /.test(clip), clip);

	await page.fill('#q-text', '-- only a comment');
	await press(page, 'run');
	check('a text without a query is refused with a message, and stays in the box', /There is no query/.test(await page.locator('#queries .gp-msg').textContent()) && (await page.inputValue('#q-text')) === '-- only a comment');

	await page.fill('#q-text', TEXT);
	await press(page, 'run');
	check('Run: the page says that it waits for the job', /Waiting for the background job/.test(await page.locator(q('status')).textContent()) && /within a minute/.test(await page.locator('#queries .gp-msg').textContent()));
	await page.fill('#q-text', TEXT + '\n-- typed while waiting');
	job();
	await page.waitForSelector(q('query'), { timeout: 15000 });
	const notes = await page.locator(q('note')).allTextContents();
	check('the result appears without a reload, and what was typed meanwhile is still there', notes.length === 5 && (await page.inputValue('#q-text')).endsWith('typed while waiting'), JSON.stringify(notes));
	check('an error is shown at its query, the others have their rows', /^\d+ rows? in/.test(notes[0]) && /nope/.test(notes[1]) && /Only SELECT/.test(notes[2]) && /^1 row in/.test(notes[3]) && /first 300 rows/.test(notes[4]), JSON.stringify(notes));
	const cells = await page.locator('#queries table').nth(1).locator('th, td').allTextContents();
	check('HTML in a title, a column or a cell is text; the phone number is hidden; NULL is shown', JSON.stringify(cells) === JSON.stringify(['<i>c</i>', 'tel', 'none', '<img src=x onerror=alert(1)>', '[phone]', 'NULL']), JSON.stringify(cells));
	check('the page shows 50 rows of a long result and says so', (await page.locator('#queries table').nth(2).locator('tbody tr').count()) === 50 && /first 50 rows/.test(await page.locator(q('result')).textContent()));

	const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 15000 }), page.click(q('download'))]);
	const txt = fs.readFileSync(await dl.path(), 'utf8');
	check('Download: one .txt with every query, its text and result', /^bot-guard-queries-\d{8}-\d{4}\.txt$/.test(dl.suggestedFilename()) && (txt.match(/^======== \d of 5: /gm) || []).length === 5 && /^ip\tnetwork\tn\tuser_agent$/m.test(txt)
		&& /Cut: queries 5\. Without a result: queries 2, 3\./.test(txt) && txt.indexOf('09121234567') < 0, dl.suggestedFilename() + ' ' + txt.slice(0, 600));

	await press(page, 'daily');
	job();
	await page.waitForFunction(() => document.querySelectorAll('[data-q=query]').length > 8, null, { timeout: 15000 });
	const bad = await page.locator('#queries .gp-q-bad').allTextContents();
	check('Daily report: more than 8 queries, no error', bad.length === 0, JSON.stringify(bad));

	for (const [label, form] of [['without the CSRF token', {}], ['with a wrong CSRF token', { csrf: 'x'.repeat(64) }]]) {
		for (const what of ['run', 'daily', 'download']) {
			const r = await ctx.request.post(ROOT + '?r=export', { form: Object.assign({ q_do: what, q_text: 'SELECT 1' }, form), maxRedirects: 0 });
			check(what + ' ' + label + ' is refused', !r.headers()['content-disposition'] && (await r.text()).indexOf('The request was not valid') >= 0 && !fs.existsSync(DIR + '/panel/data/queries-request.json'), r.status());
		}
	}
	await page.goto(ROOT + '?r=audit&event=queries_run');
	check('the Audit log has one line per run (2), none for the download or a refused text', (await page.locator('main [data-aud=event]').allTextContents()).filter((t) => t === 'queries_run').length === 2);
	await page.goto(ROOT + '?r=settings&q=query_rows');
	check('Settings has "Rows per query"', /Rows per query/.test(await page.locator('main').textContent()));

	if (OPUSER && OPPASS) {
		const o = await login(browser, OPUSER, OPPASS);
		await o.page.goto(ROOT + '?r=account');
		const tok = await o.page.locator('input[name=csrf]').first().getAttribute('value');
		const got = [];
		for (const what of ['run', 'daily', 'download']) {
			const r = await o.ctx.request.post(ROOT + '?r=export', { form: { csrf: tok || '', q_do: what, q_text: 'SELECT 1' }, maxRedirects: 0 });
			got.push(r.status() + (r.headers()['content-disposition'] || ''));
		}
		check('operator: 403 for Run, Daily report and Download with a valid token of their own', got.join() === '403,403,403' && !fs.existsSync(DIR + '/panel/data/queries-request.json'), got.join());
		await o.ctx.close();
	}

	// The page with a result, a long error and a wide table.
	await page.goto(ROOT + '?r=export');
	await page.fill('#q-text', TEXT);
	await press(page, 'run');
	job();
	for (const w of [360, 390, 1440]) {
		for (const scheme of ['light', 'dark']) {
			const v = await browser.newContext({ viewport: { width: w, height: 900 }, colorScheme: scheme, deviceScaleFactor: SHOTS ? 2 : 1, storageState: await ctx.storageState() });
			const p = await v.newPage();
			await p.goto(ROOT + '?r=export');
			const m = await p.evaluate(() => {
				const card = document.querySelector('#queries').getBoundingClientRect();
				const out = [...document.querySelectorAll('#queries button, #queries textarea, #queries .gp-table-wrap, #queries h3, #queries [data-q=note]')].filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && (r.right > card.right + 1 || r.left < card.left - 1); });
				const b = [...document.querySelectorAll('#queries .gp-actions button')].map((e) => e.getBoundingClientRect());
				return { over: document.documentElement.scrollWidth - innerWidth, out: out.map((e) => e.outerHTML.slice(0, 80)), low: b.filter((r) => r.height < 36).length, dark: getComputedStyle(document.body).backgroundColor };
			});
			check(w + ' px, ' + scheme + ': no horizontal scroll, everything inside the card', m.over <= 1 && !m.out.length && !m.low, JSON.stringify(m));
			if (SHOTS) {
				await p.setViewportSize({ width: w, height: Math.min(4000, await p.evaluate(() => document.documentElement.scrollHeight)) });
				await p.screenshot({ path: SHOTS + '/queries-' + w + '-' + scheme + '.png' });
			}
			await v.close();
		}
	}
	check('no console error, page error or dialog', problems.length === 0, problems.slice(0, 3).join(' | '));
	await browser.close();
	console.log(failed ? 'FAILED: ' + failed + ' check(s)' : 'OK: panel queries test passed.');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
