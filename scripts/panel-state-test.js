#!/usr/bin/env node
// What the panel says and does in the states that need the server changed between page loads (Playwright, headless Chromium).
//
//   node scripts/panel-state-test.js <BASE_URL> <panel-path> <user> <password> <install-dir> <demo-user> <demo-password>
//
// Run by scripts/panel-layout-test.sh, last, against its throw-away install (it rewrites that install's settings, rules and
// kill switch). Checks:
//   * the four protection states (paused, monitor mode, partially active, active): the side menu, Overview, its full view, Cases and the
//     demo view say the same, each with its own light;
//   * a line of guard/config.local.json that the guard ignores is named on Settings, on Health and jobs and in Cases;
//   * the table "Set in the panel" on Settings shows each value at 360, 390 and 1440 px, light and dark;
//   * the full view fits: no table scrolls sideways and no Details button is cut off on a desktop;
//   * the Config file is validated before the question; a refused or unchanged file is not asked about;
//   * resetting a setting that switches protection asks and names the effect;
//   * Escape in a dialog opened from a row menu gives the focus back to that menu.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const [BASE, PANEL, USER, PASS, DIR, DMUSER, DMPASS] = process.argv.slice(2);
if (!BASE || !USER || !PASS || !DIR || !DMUSER || !DMPASS) { console.error('Usage: node panel-state-test.js BASE_URL PANEL_PATH USER PASSWORD INSTALL_DIR DEMO_USER DEMO_PASSWORD'); process.exit(2); }
const ROOT = BASE.replace(/\/$/, '') + '/' + (PANEL || '/panel').replace(/^\/|\/$/g, '') + '/index.php';
const PHP = process.env.GV_PHP || 'php';
const SHOTS = process.env.STATE_SHOTS || '';           // a directory: screenshots of the "Set in the panel" table
let failed = 0;
const check = (name, ok, extra) => { if (ok) { console.log('PASS  ' + name); } else { failed++; console.log('FAIL  ' + name + (extra ? ' (' + extra + ')' : '')); } };

const overlayPath = path.join(DIR, 'guard', 'config.local.json');
const overlay = (o) => fs.writeFileSync(overlayPath, typeof o === 'string' ? o : JSON.stringify(o));
// Rules, lists and the kill switch of the install, written by the panel's own functions.
const php = (code) => execFileSync(PHP, ['-r', 'define("GP_BOOT",1);define("GV_BOOT",1);define("GV_NO_AUTORUN",1);'
	+ 'foreach (array("config_io","auth","acl","data","jobs","rules","iplists","feeds") as $f) { require_once "panel/$f.php"; } ' + code], { cwd: DIR }).toString();
// Every rule in monitor mode but the ones named here (only the sample's one enforced rule can be left on).
const rules = (on) => php('$rs = gp_rules_state()["rules"]; foreach ($rs as &$r) { $r["mode"] = in_array($r["id"], ' + JSON.stringify(on).replace('[', 'array(').replace(/\]$/, ')') + ', true) ? "enforce" : "monitor"; } $w = gp_rules_write($rs); if (!$w[0]) { fwrite(STDERR, json_encode($w[1])); exit(1); }');
// Every IP list in monitor mode: a block list left enforcing by an earlier test makes protection "partially active" by itself.
const quietLists = () => php('$s = gp_iplists_state(); $ls = $s["lists"]; foreach ($ls as &$l) { $l["mode"] = "monitor"; } if (!gp_iplists_write($ls, $s["next_idx"], $s["own"])) { exit(1); }');
const pause = (on) => php('gp_killswitch_set(' + (on ? 'true' : 'false') + ');');
const switches = (v) => overlay({ 'enforce.block': v, 'enforce.challenge': v, 'enforce.ratelimit': v });

const login = async (browser, user, pass, width) => {
	const ctx = await browser.newContext({ viewport: { width: width || 1440, height: 900 } });
	const page = await ctx.newPage();
	await page.goto(ROOT + '?r=login');
	await page.fill('[name=username]', user); await page.fill('[name=password]', pass);
	await Promise.all([page.waitForNavigation(), page.press('[name=password]', 'Enter')]);
	return page;
};

(async () => {
	const cfgFile = path.join(DIR, 'guard', 'config.php');
	const keep = { cfg: fs.readFileSync(cfgFile), rules: null, overlay: fs.existsSync(overlayPath) ? fs.readFileSync(overlayPath) : null };
	const rulesFile = php('echo gv_rules_path();');
	if (rulesFile && fs.existsSync(rulesFile)) { keep.rules = fs.readFileSync(rulesFile); }
	const listsFile = php('echo gv_iplist_meta_path();');
	if (listsFile && fs.existsSync(listsFile)) { keep.lists = fs.readFileSync(listsFile); }
	quietLists();
	// "Partially active" below is one enforced rule of the sample install: it has to be there.
	check('the sample install has the rule enf1abc', php('echo in_array("enf1abc", array_column(gp_rules_state()["rules"], "id"), true) ? "yes" : "no";') === 'yes');
	// A set secret (with the placeholder the guard switches everything off) and a Redis port nothing listens on, so that no
	// temporary decision of the machine running the test decides the state.
	fs.writeFileSync(cfgFile, keep.cfg.toString().replace(/CHANGE_ME[A-Z_]*/g, 'state-test-secret-not-real-0123456789').replace(/'port'(\s*)=> \d+/, "'port'$1=> 1"));
	// The web server keeps a compiled config.php for up to opcache.revalidate_freq (2 s): wait past it, or the first state is
	// still judged with the old Redis port and whatever temporary decision the earlier tests left there.
	await new Promise((r) => setTimeout(r, 2500));
	const browser = await chromium.launch();
	try {
		const admin = await login(browser, USER, PASS);
		const demo = await login(browser, DMUSER, DMPASS);
		// ---- the four states
		const states = [
			['test', 'Monitor mode, nothing is blocked', () => { pause(false); switches(false); rules([]); }],
			['partial', 'Protection is partially active', () => { pause(false); switches(false); rules(['enf1abc']); }],
			['on', 'Protection is active', () => { pause(false); switches(true); rules(['enf1abc']); }],
			['paused', 'Protection is paused', () => { pause(true); switches(true); rules(['enf1abc']); }],
		];
		const lights = {};
		for (const [state, title, set] of states) {
			set();
			const seen = {};
			await admin.goto(ROOT + '?r=dashboard');
			seen.menu = await admin.getAttribute('[data-shell=protection]', 'data-state');
			const menuTitle = (await admin.locator('[data-shell=protection] > div').first().innerText()).trim();
			lights[state] = await admin.$eval('[data-shell=protection] i', (e) => { const s = getComputedStyle(e); return [s.backgroundColor, s.backgroundImage, s.borderTopStyle, s.borderTopWidth, s.borderTopColor, s.borderRadius, s.boxShadow].join('|'); });
			seen.overview = await admin.getAttribute('[data-ov=state]', 'data-state');
			await admin.goto(ROOT + '?r=dashboard&view=details');
			seen.details = await admin.getAttribute('[data-dash=mode-pill]', 'data-state');
			await admin.goto(ROOT + '?r=dashboard&view=cases');
			// Cases draws no line while protection is fully on; the side menu is on every page.
			const bar = await admin.locator('[data-ov=state]').count();
			seen.cases = bar ? await admin.getAttribute('[data-ov=state]', 'data-state') : await admin.getAttribute('[data-shell=protection]', 'data-state');
			await demo.goto(ROOT + '?r=dashboard');
			seen.demo = await demo.getAttribute('[data-dash=mode-pill]', 'data-state');
			check('state ' + state + ': the side menu, Overview, the full view, Cases and the demo view agree, and the menu says "' + title + '"',
				Object.values(seen).every((v) => v === state) && menuTitle === title && (state === 'on' ? bar === 0 : bar === 1), JSON.stringify(seen) + ' ' + menuTitle);
		}
		check('each of the four states has its own light in the side menu', new Set(Object.values(lights)).size === 4, JSON.stringify(lights));
		pause(false); rules(['enf1abc']);
		// ---- ignored lines of the settings file
		overlay({ enforce: { block: true }, 'enforce.blok': true, 'token_ttl': 7200 });
		for (const r of ['settings', 'jobs']) {
			await admin.goto(ROOT + '?r=' + r);
			const note = admin.locator('[data-overlay-ignored]');
			const text = (await note.count()) ? await note.innerText() : '';
			check('?r=' + r + ' names the lines of the settings file that change nothing (a nested object and a misspelled key), and not the good one',
				/\benforce\b/.test(text) && /enforce\.blok/.test(text) && !/token_ttl/.test(text), text.replace(/\s+/g, ' '));
		}
		await admin.goto(ROOT + '?r=dashboard&view=cases');
		await admin.goto(ROOT + '?r=dashboard&view=cases&case=al_overlay_ignored');
		const detail = (await admin.locator('[data-case-detail]').textContent()).replace(/\s+/g, ' ').trim();
		check('Cases has a case for the ignored lines, and its detail names them', /Ignored settings in config\.local\.json/.test(detail) && /enforce\.blok/.test(detail), detail.slice(0, 300));
		switches(true);
		await admin.goto(ROOT + '?r=settings');
		check('a clean settings file draws no such note', (await admin.locator('[data-overlay-ignored]').count()) === 0);
		// ---- "Set in the panel": every value can be read, a long one shortened to one line, also where the table is a stack of blocks
		overlay({ 'enforce.block': true, token_ttl: 7200, known_bots: JSON.parse(php('$c = require "guard/config.php"; echo json_encode($c["known_bots"]);')) });
		for (const scheme of ['light', 'dark']) {
			await admin.emulateMedia({ colorScheme: scheme });
			for (const width of [360, 390, 1440]) {
				await admin.setViewportSize({ width, height: 900 });
				await admin.goto(ROOT + '?r=settings');
				await admin.evaluate(() => document.fonts.ready);
				const vals = await admin.evaluate(() => [...document.querySelectorAll('section[aria-labelledby=set-over-h] tbody tr')].map((tr) => {
					const td = tr.querySelector('td.g-el'), code = td.querySelector('code'), box = td.getBoundingClientRect(), parts = [...code.getClientRects()];
					const left = Math.min(...parts.map((q) => q.left)), right = Math.max(...parts.map((q) => q.right));
					return { text: code.textContent.slice(0, 20), shown: Math.round(Math.min(box.right, right) - left), full: Math.round(right - left), high: Math.round(box.height),
						inside: box.right <= document.documentElement.clientWidth };
				}));
				check('Settings, "Set in the panel" at ' + width + ' px, ' + scheme + ': each value is shown on one line, the long one shortened',
					vals.length === 3 && vals.every((v) => v.high <= 60 && v.inside && v.shown >= Math.min(v.full, 200)), JSON.stringify(vals));
				if (SHOTS) { await admin.locator('section[aria-labelledby=set-over-h]').screenshot({ path: path.join(SHOTS, 'settings-over-' + width + '-' + scheme + '.png') }); }
			}
		}
		await admin.emulateMedia({ colorScheme: null });
		await admin.setViewportSize({ width: 1440, height: 900 });
		switches(true);
		// ---- the full view fits
		for (const width of [1440, 1366, 1280, 1024]) {
			await admin.setViewportSize({ width, height: 900 });
			await admin.goto(ROOT + '?r=dashboard&view=details');
			const fit = await admin.evaluate(() => {
				const scroll = [...document.querySelectorAll('main .gp-table-wrap')].filter((w) => w.clientWidth > 0 && w.scrollWidth > w.clientWidth + 1).map((w) => w.scrollWidth + '>' + w.clientWidth);
				const buttons = [...document.querySelectorAll('#dash-bots tbody a.gp-btn')];
				const cut = buttons.filter((a) => a.getBoundingClientRect().right > a.closest('.gp-table-wrap').getBoundingClientRect().right + 1).length;
				return { scroll, cut, buttons: buttons.length };
			});
			check('view=details at ' + width + ' px: no table scrolls sideways, no Details button of "Top bots today" is cut off', !fit.scroll.length && !fit.cut && fit.buttons > 0, JSON.stringify(fit));
		}
		await admin.setViewportSize({ width: 1440, height: 900 });
		// ---- Config file: validate, then ask
		const save = 'main form.g-cf-main button[type=submit]';
		const asked = () => admin.locator('#g-confirm[open]').count();
		const press = async () => {   // press Save and wait for what comes: the dialog, or the next page
			const nav = admin.waitForNavigation({ timeout: 8000 }).then(() => 'page', () => '');
			const dlg = admin.waitForSelector('#g-confirm[open]', { timeout: 8000 }).then(() => 'dialog', () => '');
			await admin.click(save);
			return Promise.race([nav, dlg]);
		};
		const file = () => fs.readFileSync(overlayPath).toString();
		await admin.goto(ROOT + '?r=config_file');
		await admin.fill('textarea[name=content]', '{\n  "token_ttl": 7200,\n}');
		let got = await press();
		let body = await admin.locator('main').innerText();
		check('Config file: a file that is refused is not asked about; the page says why and nothing is saved', got === 'page' && (await asked()) === 0 && /Line 3/.test(body) && /Nothing was saved/.test(body), got);
		await admin.goto(ROOT + '?r=config_file');
		got = await press();
		check('Config file: saving it unchanged is not asked about', got === 'page' && (await asked()) === 0, got);
		await admin.goto(ROOT + '?r=config_file');
		const before = file();
		await admin.fill('textarea[name=content]', '{\n  "token_ttl": 7300\n}\n');
		got = await press();
		check('Config file: a valid change is asked about', got === 'dialog', got);
		await admin.keyboard.press('Escape');
		check('...and Escape saves nothing', file() === before && (await asked()) === 0);
		await admin.evaluate(() => { document.querySelector('input[name=base_hash]').value = '0'.repeat(64); });
		got = await press();
		check('Config file: a file that changed since the page was opened is refused without a question', got === 'page' && (await asked()) === 0 && file() === before, got);
		// ---- resetting a switch asks
		switches(true);
		await admin.goto(ROOT + '?r=settings#set-enforce');
		await admin.click('[data-reset="enforce.block"]');
		const open = await asked();
		const question = open ? await admin.locator('#g-confirm-m').innerText() : '';
		check('Settings: Reset of the Score blocking switch asks and names the effect', open === 1 && /becomes Off/.test(question) && /no longer get a 403/.test(question), question);
		await admin.keyboard.press('Escape');
		check('...and Escape changes nothing', /"enforce\.block":true/.test(file()) && (await asked()) === 0);
		// ---- focus after a dialog from a row menu
		await admin.goto(ROOT + '?r=iplists');
		const menu = admin.locator('[data-list] td.g-act [data-gp-dropdown] > summary').first();
		await menu.click();
		await admin.locator('[data-list] td.g-act [data-gp-dropdown][open] button[value=delete]').click();
		check('a row menu\'s Delete asks', (await asked()) === 1);
		await admin.keyboard.press('Escape');
		await admin.waitForTimeout(100);
		check('...and after Escape the focus is back on that row\'s menu button', await menu.evaluate((e) => e === document.activeElement), await admin.evaluate(() => document.activeElement ? document.activeElement.outerHTML.slice(0, 120) : 'nothing'));
	} finally {
		await browser.close();
		fs.writeFileSync(cfgFile, keep.cfg);
		if (keep.overlay === null) { fs.rmSync(overlayPath, { force: true }); } else { fs.writeFileSync(overlayPath, keep.overlay); }
		if (keep.rules !== null) { fs.writeFileSync(rulesFile, keep.rules); }
		if (keep.lists !== undefined) { fs.writeFileSync(listsFile, keep.lists); }
		pause(false);
	}
	console.log(failed ? 'FAILED: ' + failed + ' check(s)' : 'OK: panel state test passed.');
	process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
