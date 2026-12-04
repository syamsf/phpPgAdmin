// Browser checks for the saved-login dropdown on the login page (board 1,
// js/vault.js).  node vault.mjs [base]
// Signs in as alice (sso headers). tests/vault.py leaves her saved logins
// for ppa_other; without one, this saves one first.
import puppeteer from 'puppeteer-core';
import fs from 'fs';
import os from 'os';
import path from 'path';

const BASE = (process.argv[2] || 'http://127.0.0.1:8080/').replace(/\/?$/, '/');
const OUT = (process.env.SHOTS || path.join(os.tmpdir(), 'ppa-shots', 'vault')) + '/';
fs.mkdirSync(OUT, { recursive: true });

const SERVER = 'db:5432:allow:ppa_other';
const LOGIN = `${BASE}redirect.php?subject=database&server=${encodeURIComponent(SERVER)}&database=ppa_other`;
const LOGOUT = `${BASE}servers.php?action=logout&logoutServer=${encodeURIComponent(SERVER)}`;

const browser = await puppeteer.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', headless: true, args: ['--no-sandbox'] });
const page = await browser.newPage();
await page.setExtraHTTPHeaders({ 'Remote-User': 'alice', 'Remote-Groups': '' });
await page.setViewport({ width: 1280, height: 860 });

const errors = [];
page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
page.on('console', (m) => { if (m.type() === 'error') errors.push('console.error: ' + m.text()); });

const results = [];
const check = (ok, what) => results.push((ok ? 'ok    ' : 'FAIL  ') + what);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const idle = () => page.waitForNetworkIdle({ idleTime: 300, timeout: 15000 }).catch(() => {});
const BUTTON = 'button[aria-haspopup="listbox"]';
const expanded = () => page.$eval(BUTTON, (b) => b.getAttribute('aria-expanded'));
const listVisible = () => page.$eval('ul[role="listbox"]', (l) => !l.hidden && l.offsetParent !== null);

try {
	await page.goto(LOGOUT, { waitUntil: 'networkidle0' });
	await page.goto(LOGIN, { waitUntil: 'networkidle0' });
	if (!(await page.$('#loginCredential'))) {
		// No saved login yet: log in by hand with "Save this login", then out.
		await page.type('#loginUsername', 'vault_rot');
		await page.type('#loginPassword', 'Rot-pass-1');
		await page.click('#loginSave');
		await page.type('#loginSaveLabel', 'rot');
		await Promise.all([page.click('input[name=loginSubmit]'), idle()]);
		await page.goto(LOGOUT, { waitUntil: 'networkidle0' });
		await page.goto(LOGIN, { waitUntil: 'networkidle0' });
	}

	check(await page.$(BUTTON) !== null, 'the saved-login button is there');
	check(await page.$eval('#loginCredential', (s) => s.hidden && s.offsetParent === null), 'the native select is hidden');
	check(await page.$eval('ul[role="listbox"] [role="presentation"]', (li) => li.textContent.trim() === 'Mine').catch(() => false),
		'the list has a Mine group header');
	check(await expanded() === 'false' && !(await listVisible()), 'the list starts closed');
	check(await page.$eval('label[for="loginCredential-button"]', (l) => l.textContent.trim() === 'Saved login').catch(() => false),
		'the field label names the button');

	// ArrowDown opens, Enter picks the first item.
	await page.focus(BUTTON);
	await page.keyboard.press('ArrowDown');
	await sleep(100);
	check(await expanded() === 'true' && await listVisible(), 'ArrowDown opens the list');
	await page.screenshot({ path: OUT + 'vault-login.png' });
	const first = await page.$eval('ul[role="listbox"] [role="option"]', (li) => li.getAttribute('data-value'));
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('ArrowUp');
	await page.keyboard.press('Enter');
	await sleep(100);
	check(await page.$eval('#loginCredential', (s) => s.value) === first, '#loginCredential has the first item\'s value');
	check(await expanded() === 'false' && !(await listVisible()), 'Enter closes the list');
	check(await page.evaluate((b) => document.activeElement === document.querySelector(b), BUTTON), 'focus is back on the button');
	check((await page.$eval(BUTTON, (b) => b.textContent)).includes('vault_rot'), 'the button shows the chosen login');

	// Escape closes and returns focus.
	await page.keyboard.press('Enter');
	await sleep(100);
	check(await listVisible(), 'Enter on the button opens the list');
	await page.keyboard.press('Escape');
	await sleep(100);
	check(await expanded() === 'false' && !(await listVisible()), 'Escape closes the list');
	check(await page.evaluate((b) => document.activeElement === document.querySelector(b), BUTTON), 'Escape returns focus to the button');

	// A click outside closes it.
	await page.click(BUTTON);
	await sleep(100);
	check(await listVisible(), 'a click opens the list');
	await page.click('#vault-manual-h');
	await sleep(100);
	check(!(await listVisible()), 'a click outside closes the list');

	// The page swapped in by the app shell gets the dropdown too.
	await page.goto(BASE + 'intro.php', { waitUntil: 'networkidle0' });
	await page.evaluate((href) => {
		window.__marker = 1;
		const a = document.createElement('a');
		a.href = href;
		a.id = 'vault-test-link';
		a.textContent = 'go';
		document.getElementById('ppa-main').appendChild(a);
	}, LOGIN);
	await Promise.all([page.click('#vault-test-link'), idle()]);
	await sleep(200);
	check(await page.evaluate(() => window.__marker === 1), 'the login page came in place (app shell)');
	check(await page.$(BUTTON) !== null && await page.$eval('#loginCredential', (s) => s.hidden), 'the swapped-in page has the dropdown');

	// Submitting logs in with the chosen saved login.
	await Promise.all([page.click('#login_saved_form button[type=submit]'), idle()]);
	await idle();
	check(await page.$('#loginUsername') === null, 'the saved login logs in');
	check(await page.$eval('.topbar .username', (u) => u.textContent).catch(() => '') === 'vault_rot', 'the top bar shows vault_rot');
	check(!(await page.content()).includes('Rot-pass-1'), 'the password is nowhere in the page');
	await page.goto(LOGOUT, { waitUntil: 'networkidle0' });

	// Manage servers (board 6): the delete dialog's button waits for the typed key.
	await page.setExtraHTTPHeaders({ 'Remote-User': 'boss', 'Remote-Groups': 'role-admin' });
	// Shared login form (board 5): the Database field follows the server.
	await page.goto(BASE + 'vault_admin.php?action=edit', { waitUntil: 'networkidle0' });
	const dbField = () => page.$eval('#vault-database', (f) => ({ tag: f.tagName, value: f.value, list: f.getAttribute('list'),
		options: f.tagName === 'SELECT' ? [...f.options].map((o) => o.value) : null }));
	await page.select('#vault-server', 'scoped');
	let field = await dbField();
	check(field.tag === 'SELECT' && JSON.stringify(field.options) === '["ppa_other","ppa_test"]',
		'a per-database server gets a select of its databases: ' + JSON.stringify(field));
	await page.select('#vault-server', 'test');
	field = await dbField();
	check(field.tag === 'INPUT' && field.value === 'postgres' && field.list === null,
		'another server gets a plain text box with its default database: ' + JSON.stringify(field));
	await page.select('#vault-server', 'scoped');
	await page.select('#vault-database', 'ppa_test');
	check((await dbField()).value === 'ppa_test', 'the select can be changed');
	await page.screenshot({ path: OUT + 'shared-form-database.png' });

	// Sharing panel (board 4): User is the default; the User / Group choice
	// shows and enables its own name dropdown, and hides and disables the other.
	await page.goto(BASE + 'vault_admin.php', { waitUntil: 'networkidle0' });
	const shared = await page.$eval('td.vault-label a', (a) => a.href).catch(() => null);
	check(shared !== null, 'there is a shared login to open');
	if (shared) {
		await page.goto(shared, { waitUntil: 'networkidle0' });
		// The one name dropdown that is shown and enabled, with its label.
		const principal = () => page.evaluate(() => {
			const live = ['user', 'group'].filter((t) => {
				const s = document.getElementById('vault-principal-' + t);
				return s && !s.disabled && !s.closest('.vault-field').hidden;
			});
			const field = live.length === 1 ? document.getElementById('vault-principal-' + live[0]).closest('.vault-field') : null;
			const label = field && field.querySelector('label');
			return {
				type: document.querySelector('input[name=type]:checked').value,
				live: live,
				// The label names the field's search box (the picker).
				label: label && field.querySelector('#' + label.htmlFor + ':not([disabled])') ? label.textContent : null,
			};
		});
		let p = await principal();
		check(p.type === 'user' && p.live.join() === 'user' && p.label === 'User name',
			'the share form starts on User with the users dropdown: ' + JSON.stringify(p));
		await page.click('input[name=type][value=group]');
		p = await principal();
		check(p.live.join() === 'group' && p.label === 'Group name', 'Group switches to the groups dropdown: ' + JSON.stringify(p));
		await page.click('input[name=type][value=user]');
		p = await principal();
		check(p.live.join() === 'user' && p.label === 'User name', 'User switches back: ' + JSON.stringify(p));
	}

	await page.goto(BASE + 'servers_admin.php', { waitUntil: 'networkidle0' });
	if (!(await page.$('a[href*="key=br-db"]'))) {
		await page.goto(BASE + 'servers_admin.php?action=add', { waitUntil: 'networkidle0' });
		await page.type('#vault-skey', 'br-db');
		await page.type('#vault-sname', 'Browser DB');
		await page.type('#vault-shost', 'db');
		await page.select('#vault-sssl', 'disable');
		await page.$eval('#vault-sdb', (i) => { i.value = 'ppa_other'; });
		await Promise.all([page.click('button[value=save]'), idle()]);
	}
	check(await page.$('a[href*="key=br-db"]') !== null, 'the added server is in the list');
	await page.click('a[href*="action=delete"][href*="key=br-db"]');
	await page.waitForSelector('dialog[open] #vault-confirm-key', { timeout: 10000 });
	const go = () => page.$eval('#vault-confirm-go', (b) => b.disabled);
	check(await go() === true, 'the delete button starts disabled');
	await page.type('#vault-confirm-key', 'br-d');
	check(await go() === true, 'a partial key leaves it disabled');
	await page.type('#vault-confirm-key', 'b');
	check(await go() === false, 'the full key enables it');
	await page.screenshot({ path: OUT + 'servers-delete.png' });
	await Promise.all([page.click('#vault-confirm-go'), idle()]);
	await sleep(300);
	check(await page.$('a[href*="key=br-db"]') === null, 'the server is deleted');

	// Share panel: the user picker is a search box with a list under it, not
	// a native dropdown (whose popup, opened upward over the box on a long
	// list, picked whatever name was under the pointer and closed).
	await page.setViewport({ width: 1550, height: 650 });
	await page.goto(BASE + 'vault_admin.php', { waitUntil: 'networkidle0' });
	const panelLink = await page.$('td.vault-label a[href*="vault_admin.php?id="]');
	check(panelLink !== null, 'a shared login is listed');
	await Promise.all([panelLink.click(), idle()]);
	await sleep(200);
	const COMBO = '.vault-share-form input[role="combobox"][aria-controls="vault-principal-user-list"]';
	const LIST = '#vault-principal-user-list';
	check(await page.$(COMBO) !== null, 'the user field is a search box');
	check(await page.$eval('#vault-principal-user', (s) => s.hidden), 'the native dropdown is hidden');
	const listState = () => page.evaluate((c, l) => {
		const i = document.querySelector(c), u = document.querySelector(l);
		const ir = i.getBoundingClientRect(), ur = u.getBoundingClientRect();
		return { open: !u.hidden && u.offsetParent !== null, expanded: i.getAttribute('aria-expanded'), below: ur.top >= ir.bottom - 1,
			value: document.getElementById('vault-principal-user').value,
			shown: [...u.querySelectorAll('[role="option"]')].filter((o) => !o.hidden).map((o) => o.textContent) };
	}, COMBO, LIST);
	const openAndHold = async (what) => {
		await page.click(COMBO);
		await sleep(400);
		const st = await listState();
		check(st.open && st.expanded === 'true', what + ': the list opens and stays open: ' + JSON.stringify(st));
		check(st.below, what + ': the list opens under the box');
		check(st.value === '', what + ': opening picks nobody: ' + st.value);
		return st;
	};
	let st = await openAndHold('first open');
	check(st.shown.length > 1, 'the list shows the users: ' + st.shown.length);
	await page.keyboard.press('Escape');
	check(!(await listState()).open, 'Escape closes the list');

	// Search by email (tests/vault.py signs in a mailer-* user with one).
	await page.click(COMBO);
	await page.keyboard.type('@example.com');
	await sleep(100);
	st = await listState();
	check(st.shown.length >= 1 && st.shown.every((t) => t.includes('@example.com')), 'typing an email filters the list: ' + st.shown.join(' | '));
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('Enter');
	st = await listState();
	const picked = st.value;
	check(/^mailer-/.test(picked) && !st.open, 'arrow + Enter picks the user: ' + picked);
	check(await page.$eval(COMBO, (i) => i.value) === picked, 'the box shows the picked username');
	await Promise.all([page.click('.vault-share-form input[type=submit]'), idle()]);
	await sleep(300);
	check((await page.$eval('#ppa-main', (m) => m.innerText)).includes('Shared with user ' + picked + '.'), 'sharing with the picked user works');

	// The reported bug: after a share (message above the panel) it still opens and stays open.
	await openAndHold('after a share');
	await page.keyboard.type('zzz-nobody');
	await sleep(100);
	st = await listState();
	check(st.shown.length === 0 && await page.$eval(LIST, (u) => u.textContent.includes('No match')), 'no match says so');
	await page.keyboard.press('Escape');
	// Nothing picked: the form says so instead of posting.
	await page.$eval(COMBO, (i) => { i.value = ''; i.dispatchEvent(new Event('input', { bubbles: true })); });
	await page.keyboard.press('Escape');
	const before = page.url();
	let posted = false;
	const onReq = (r) => { if (r.method() === 'POST') posted = true; };
	page.on('request', onReq);
	await page.click('.vault-share-form input[type=submit]');
	await sleep(400);
	page.off('request', onReq);
	check(!posted && page.url() === before, 'an empty pick does not post');
	check(await page.$eval(COMBO, (i) => i.validationMessage) === 'Pick a name from the list.', 'an empty pick explains why');
	// Typed text that isn't a name in the list doesn't count either.
	await page.click(COMBO);
	await page.keyboard.type('mailer');
	await page.keyboard.press('Tab');
	await sleep(100);
	check(await page.$eval('#vault-principal-user', (s) => s.value) === '', 'typed text alone picks nobody');

	// Group: its own picker, the user one hidden.
	await page.click('input[data-vault-share-type][value=group]');
	await sleep(100);
	check(await page.$eval(COMBO, (i) => i.offsetParent === null), 'Group hides the user picker');
	check(await page.$('.vault-share-form input[role="combobox"][aria-controls="vault-principal-group-list"]') !== null, 'the group field is a search box too');
	await page.screenshot({ path: OUT + 'share-picker.png' });
} catch (e) {
	results.push('ERROR ' + (e && e.stack || e));
	await page.screenshot({ path: OUT + 'error.png' }).catch(() => {});
}

console.log(results.join('\n'));
console.log('\nJS errors:\n' + (errors.length ? errors.join('\n') : '(none)'));
await browser.close();
process.exit(results.some((r) => !r.startsWith('ok')) || errors.length ? 1 : 0);
