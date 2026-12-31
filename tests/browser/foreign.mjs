// Browser checks for the import page of foreign tables (foreign_import.php,
// js/foreign_import.js), against ppa_fdwnew and ppa_fdw of tests/fixtures.sql.
// node foreign.mjs [base]
import puppeteer from 'puppeteer-core';
import crypto from 'crypto';
import fs from 'fs';
import os from 'os';
import path from 'path';

const BASE = (process.argv[2] || 'http://127.0.0.1:8080/').replace(/\/?$/, '/');
const OUT = (process.env.SHOTS || path.join(os.tmpdir(), 'ppa-shots', 'foreign')) + '/';
fs.mkdirSync(OUT, { recursive: true });

const SERVER = 'db:5432:allow';
const DB = 'ppa_fdwnew';
const PASSWORD = 'Fdw-reader-1', WRONG = 'Wrong-pw-9471';
const urlOf = (page, db) => `${BASE}${page}?server=${encodeURIComponent(SERVER)}&database=${db}&schema=public&subject=schema`;
const BAD_RESPONSE = 'The server did not answer as expected. Your entries are still here; try again.';
const LOST_CREATE = 'The import may have finished. Check the Tables list before trying again.';

const browser = await puppeteer.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', headless: true, args: ['--no-sandbox'] });
const errors = [];
const posts = [];     // action and body of every step posted to foreign_import.php
const consoleTexts = [], urls = [];
const pageLoads = []; // the form posted by js/app.js or the browser itself, not as a step
let answerWith = null;   // answers the next step instead of the server
let holdNext = null;     // the next step waits for this promise

async function open(context) {
	const page = await context.newPage();
	await page.setExtraHTTPHeaders({ 'Remote-User': 'ppa-test', 'Remote-Groups': 'role-admin' });
	await page.setViewport({ width: 1280, height: 800 });
	page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
	page.on('console', (m) => { consoleTexts.push(m.text()); if (m.type() === 'error') errors.push('console.error: ' + m.text()); });
	await page.setRequestInterception(true);
	page.on('request', async (r) => {
		urls.push(r.url());
		if (r.method() !== 'POST' || !r.url().endsWith('/foreign_import.php')) return r.continue();
		const body = r.postData() || await r.fetchPostData() || '';
		const action = (body.match(/name="action"\r\n\r\n(\w+)/) || [])[1];
		if (!action || r.isNavigationRequest()) pageLoads.push(body.slice(0, 80));
		posts.push({ action, body, headers: r.headers() });
		if (holdNext) { const wait = holdNext; holdNext = null; await wait; }
		if (answerWith) { const a = answerWith; answerWith = null; return r.respond(a).catch(() => {}); }
		return r.continue().catch(() => {});
	});
	return page;
}

const results = [];
const check = (ok, what) => results.push((ok ? 'ok    ' : 'FAIL  ') + what);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let page = await open(browser.defaultBrowserContext());
const idle = () => page.waitForNetworkIdle({ idleTime: 300, timeout: 20000 }).catch(() => {});

async function login(user, password) {
	await page.goto(BASE + 'intro.php', { waitUntil: 'networkidle0' });
	await page.evaluate(async (server, pw, user, password) => {
		await fetch('redirect.php', { method: 'POST', body: new URLSearchParams({ ppa_csrf: document.querySelector('meta[name="ppa-csrf"]').content, subject: 'server', server, loginServer: server, loginUsername: user, ['loginPassword_' + pw]: password, loginSubmit: 'Login' }) });
	}, SERVER, crypto.createHash('md5').update(SERVER).digest('hex'), user, password);
	// The login renews the CSRF token, so take the page's new one.
	await page.goto(BASE + 'intro.php', { waitUntil: 'networkidle0' });
}
async function sql(query) {
	await page.evaluate(async (q, server, database) => {
		const body = new URLSearchParams({ ppa_csrf: document.querySelector('meta[name="ppa-csrf"]').content, server, database, query: q, ppa_run_unsafe: "1" });
		await fetch('sql.php', { method: 'POST', body });
	}, query, SERVER, DB);
}

const value = (id) => page.$eval('#' + id, (f) => f.value);
const shown = (id) => page.$eval('#' + id, (e) => e.offsetParent !== null).catch(() => false);
const text = (id) => page.$eval('#' + id, (e) => e.textContent);
const press = async (selector) => { await page.click(selector); await idle(); };
async function fill(id, v) {
	await page.click('#' + id, { clickCount: 3 });
	await page.keyboard.press('Backspace');
	if (v) await page.type('#' + id, v);
}
// Name => the row in the list of tables, only of the rows to be seen
const rows = () => page.$$eval('#fi-list li', (l) => Object.fromEntries(l.filter((li) => li.offsetParent).map((li) => {
	const box = li.querySelector('input');
	return [box.value, { ticked: box.checked, disabled: box.disabled, text: li.innerText.replace(/\s+/g, ' ').trim() }];
})));
const ticked = () => page.$$eval('#fi-list input', (l) => l.filter((b) => b.checked).map((b) => b.value).sort().join());
const tick = (name) => page.evaluate((name) => [...document.querySelectorAll('#fi-list input')].find((b) => b.value === name).click(), name);
const SHOW = '#foreign-import input[type=submit]';
const focusIn = (selector) => page.evaluate((s) => !!document.activeElement.closest(s), selector);

try {
	await login('ppa', 'ppa');
	await sql('DROP EXTENSION IF EXISTS postgres_fdw CASCADE; DROP VIEW IF EXISTS public.customer_names; CREATE VIEW public.customer_names AS SELECT 1 AS x');

	// The tree, opened down to the tables: a reload keeps what the user opened
	await page.goto(BASE + 'intro.php', { waitUntil: 'networkidle0' });
	for (const branch of ['Test', DB, 'Schemas', 'public', 'Tables']) {
		const twisty = await page.evaluateHandle((t) => [...document.querySelectorAll('#ppa-tree .ppa-label')].find((a) => a.textContent === t && a.offsetParent)?.closest('li').querySelector('.ppa-twisty'), branch);
		if (!twisty.asElement()) throw new Error('no tree node ' + branch);
		await twisty.asElement().click();
		await idle();
	}

	// Reached as a user does: over the link, in place
	await page.goto(urlOf('tables.php', DB), { waitUntil: 'networkidle0' });
	await page.evaluate(() => { window.__marker = 1; });
	const LINK = '#ppa-main a[href^="foreign_import.php"]';
	await press(LINK);
	check(await page.evaluate(() => window.__marker === 1) && await shown('foreign-import'), 'the link opens the page in place');
	check(!(await page.$eval(SHOW, (b) => b.disabled)), 'the button works once the script is there');
	check(!(await shown('fi-tables')) && !(await shown('fi-review')), 'only step 1 shows');

	// The picker
	const pick = async (label) => page.select('#app_server', await page.$$eval('#app_server option', (l, t) => l.find((o) => o.text === t).value, label));
	await pick('Scoped / ppa_other');
	check(await value('fi-dbname') === 'ppa_other' && await value('fi-new-name') === 'scoped_ppa_other', 'a server for one database fills that in: ' + await value('fi-new-name'));
	await pick('Test');
	check(await value('fi-host') === 'db' && await value('fi-port') === '5432' && await value('fi-sslmode') === 'allow',
		`"Test" fills the address: ${await value('fi-host')}, ${await value('fi-port')}, ${await value('fi-sslmode')}`);
	await fill('fi-dbname', 'ppa_remote');
	check(await value('fi-new-name') === 'test_ppa_remote', 'and suggests a name: ' + await value('fi-new-name'));
	await fill('fi-new-name', 'br_test');
	await pick('Test');
	await fill('fi-dbname', 'ppa_remote');
	check(await value('fi-new-name') === 'br_test', 'a name the user wrote stays');

	// Wrong password
	await page.type('#fi-user', 'fdw_reader');
	await page.type('#fi-password', WRONG);
	await press(SHOW);
	check(await shown('fi-error') && /password authentication failed/.test(await text('fi-error')), 'a wrong password shows the error: ' + (await text('fi-error')).replace(/\s+/g, ' ').slice(0, 80));
	check(await focusIn('#fi-login') && !(await shown('fi-tables')), 'at step 1, with the focus there');
	check(await value('fi-host') === 'db' && await value('fi-user') === 'fdw_reader' && await value('fi-password') === WRONG, 'everything is still filled in');
	await page.screenshot({ path: OUT + 'error.png', fullPage: true });

	// Right password, sent with Enter
	await fill('fi-password', PASSWORD);
	await page.keyboard.press('Enter');
	await idle();
	let list = await rows();
	check(!!list.customers && !(await shown('fi-error')), 'the right password lists the tables: ' + Object.keys(list).join());
	check(await focusIn('#fi-tables'), 'the focus moves to step 2');
	check(await value('fi-schema') === 'public', 'public is chosen');
	check(list.customer_names?.disabled && /already here/.test(list.customer_names.text) && /View/.test(list.customer_names.text), 'a taken name is disabled: ' + list.customer_names?.text);

	// Filter and "Select all"
	await page.type('#fi-filter', 'CUST');
	list = await rows();
	check(Object.keys(list).sort().join() === 'customer_names,customers', 'the filter narrows the list: ' + Object.keys(list).join());
	let sent = posts.length;
	await page.keyboard.press('Enter'); await sleep(300);
	check(posts.length === sent && await shown('fi-tables'), 'Enter in the filter does not start over');
	await page.click('#fi-all');
	check(await ticked() === 'customers', '"Select all" ticks the visible ones that can be: ' + await ticked());
	await fill('fi-filter', 'no such table');
	check(await shown('fi-none') && !(await shown('fi-list')), 'an empty list says so');
	await fill('fi-filter', '');
	check(await ticked() === 'customers' && await page.$eval('#fi-all', (b) => b.indeterminate), 'and nothing else');

	// Another schema
	await page.select('#fi-schema', 'Odd "S"');
	check(Object.keys(await rows()).includes('Order "x"'), 'the other schema lists its tables');
	await page.select('#fi-schema', 'public');
	check(await ticked() === '', 'changing the schema clears the ticks');
	await press('#fi-to-review');
	check(/Select at least one table/.test(await text('fi-error')) && await focusIn('#fi-tables'), 'Review without a table: an error at step 2');

	// Review
	await tick('customers');
	await press('#fi-to-review');
	check(await shown('fi-review') && !(await shown('fi-error')), 'Review shows step 3');
	const reviewed = await text('fi-sql');
	check(reviewed.includes("password '********'") && !reviewed.includes(PASSWORD) && reviewed.includes('LIMIT TO ("customers")'), 'with the password masked');
	await page.screenshot({ path: OUT + 'light-1280.png', fullPage: true });

	// Anything the SQL was made from
	await tick('mv_open');
	check(!(await shown('fi-review')) && await shown('fi-tables'), 'another tick hides the SQL');
	await tick('mv_open');
	await press('#fi-to-review');
	await page.type('#fi-host', 'x');
	check(!(await shown('fi-tables')) && !(await shown('fi-review')), 'changing the host hides steps 2 and 3');
	await fill('fi-host', 'db');

	// An answer for a connection that has been changed since
	let release;
	holdNext = new Promise((r) => { release = r; });
	await page.click(SHOW);
	await page.waitForFunction((s) => document.querySelector(s).disabled, { timeout: 5000 }, SHOW);
	await page.type('#fi-user', 'x');
	check(!(await page.$eval(SHOW, (b) => b.disabled)), 'a change while the tables load gives the button back');
	release();
	await idle();
	check(!(await shown('fi-tables')) && !(await shown('fi-error')), 'and the late answer is not shown');
	await fill('fi-user', 'fdw_reader');

	// Not JSON
	const html = { status: 200, contentType: 'text/html; charset=utf-8', body: '<!DOCTYPE html><title>Login</title><p>Log in' };
	answerWith = html;
	await press(SHOW);
	check(await text('fi-error') === BAD_RESPONSE && await focusIn('#fi-login'), 'an HTML answer: ' + await text('fi-error'));
	check(await value('fi-host') === 'db' && await value('fi-user') === 'fdw_reader' && await value('fi-password') === PASSWORD, 'the entries stay');
	await press(SHOW);
	await tick('customers');
	answerWith = html;
	await press('#fi-to-review');
	check(await text('fi-error') === BAD_RESPONSE && await ticked() === 'customers', 'an HTML answer to Review: the ticks stay');

	// Signed out of phpPgAdmin: the answer says where to go
	const before = page.url();
	answerWith = { status: 200, contentType: 'text/plain', headers: { 'X-PPA-Signin': 'intro.php?signin-test=1' }, body: 'Sign in again.' };
	await Promise.all([page.waitForNavigation({ timeout: 10000 }).catch(() => {}), page.click(SHOW)]);
	await idle();
	check(page.url().endsWith('intro.php?signin-test=1'), 'X-PPA-Signin goes there: ' + page.url());

	// Reached a second and a third time without a full load
	await page.goto(before.replace('foreign_import.php', 'tables.php'), { waitUntil: 'networkidle0' });
	for (let i = 0; i < 2; i++) {
		await press(LINK);
		if (i === 0) { await page.goBack(); await idle(); }
	}
	check(await value('fi-password') === '' && await value('fi-host') === '', 'the page comes back empty');
	await pick('Test');
	await fill('fi-dbname', 'ppa_remote');
	await fill('fi-new-name', 'br_test');
	await page.type('#fi-user', 'fdw_reader');
	await page.type('#fi-password', PASSWORD);
	sent = posts.length;
	await press(SHOW);
	check(posts.length === sent + 1 && await shown('fi-tables'), 'and works: one request for one click');
	await tick('customers');
	await press('#fi-to-review');

	// Nothing of the page holds the password but its field
	const found = await page.evaluate((secrets) => {
		const places = { html: document.documentElement.outerHTML, url: location.href, history: JSON.stringify(history.state),
			local: JSON.stringify(localStorage), session: JSON.stringify(sessionStorage), cookie: document.cookie };
		return Object.keys(places).filter((k) => secrets.some((s) => (places[k] || '').includes(s)));
	}, [PASSWORD, WRONG]);
	check(found.length === 0, 'the password is not in the page or its storage: ' + found.join());

	// The answer to Create gets lost: it may have been done
	answerWith = html;
	await press('#fi-create');
	check(await text('fi-error') === LOST_CREATE && await focusIn('#fi-tables'), 'an HTML answer to Create: ' + await text('fi-error'));
	check(await ticked() === 'customers' && await value('fi-password') === PASSWORD, 'and the entries stay');

	// Create, with a double click
	sent = posts.length;
	await page.click('#fi-create', { count: 2 });   // clickCount would be one click
	await page.waitForFunction(() => /tables\.php/.test(location.href), { timeout: 15000 }).catch(() => {});
	await idle();
	const creates = posts.slice(sent).filter((p) => p.action === 'create').length;
	check(creates === 1, 'a double click on Create sends one request: ' + creates);
	const mainText = () => page.$eval('#ppa-main', (m) => m.innerText);
	const main = await mainText();
	check(main.includes('Imported 1 foreign table.') && main.includes('Foreign table (br_test)'), 'the Tables list says what was imported');
	const labels = await page.$$eval('#ppa-tree .ppa-label', (l) => l.filter((a) => a.offsetParent).map((a) => a.textContent));
	check(labels.includes('customers'), 'the tree has the new table: ' + labels.join());

	// The message is for once: it isn't in the address any more
	const address = () => page.evaluate(() => ({ url: location.href, state: history.state }));
	let at = await address();
	check(/tables\.php\?.*schema=public/.test(at.url) && !at.url.includes('imported'), 'the address does not have the message: ' + at.url);
	check(at.state && at.state.ppa === 1 && at.state.id > 0, 'and keeps the state of the app shell: ' + JSON.stringify(at.state));
	await page.goBack(); await idle();
	check(await shown('foreign-import'), 'Back goes to the import page');
	await page.goForward(); await idle();
	check(/tables\.php/.test(page.url()) && (await mainText()).includes('Foreign table (br_test)') && !(await mainText()).includes('Imported'), 'Forward to the Tables list, without the message');
	await page.reload({ waitUntil: 'networkidle0' });
	check((await mainText()).includes('Foreign table (br_test)') && !(await mainText()).includes('Imported'), 'a reload does not repeat it');
	// The same as a full page load
	await page.goto(urlOf('tables.php', DB) + '&imported=2', { waitUntil: 'networkidle0' });
	at = await address();
	check((await mainText()).includes('Imported 2 foreign tables.') && !at.url.includes('imported') && at.state?.ppa === 1, 'loaded in full: shown, and out of the address');
	await page.reload({ waitUntil: 'networkidle0' });
	check(!(await mainText()).includes('Imported') && new URL(page.url()).searchParams.get('server') === SERVER, 'and gone after a reload');
	await press(LINK);
	await page.goBack(); await idle();
	check((await mainText()).includes('Foreign table (br_test)') && !(await mainText()).includes('Imported'), 'and when coming back to it');

	// Left while Create runs: it is not called off, and the page being read stays
	await page.goto(urlOf('foreign_import.php', DB), { waitUntil: 'networkidle0' });
	await press(SHOW);
	await tick('mv_open');
	await press('#fi-to-review');
	holdNext = new Promise((r) => { release = r; });
	sent = posts.length;
	await page.click('#fi-create');
	for (let i = 0; i < 50 && posts.length === sent; i++) await sleep(100);
	await page.click('#ppa-main .trail a[href*="subject=database"], #ppa-main .trail a[href*="subject=server"]');
	await page.waitForFunction(() => !document.querySelector('#foreign-import'), { timeout: 10000 });
	const elsewhere = page.url();
	release();
	const inTree = await page.waitForFunction(() => [...document.querySelectorAll('#ppa-tree .ppa-label')].some((a) => a.offsetParent && a.textContent === 'mv_open'), { timeout: 10000 }).then(() => true, () => false);
	check(posts.length === sent + 1 && inTree, 'Create goes on when the page is left, and the tree shows the table');
	check(page.url() === elsewhere && !(await page.$eval('#ppa-main', (m) => m.innerText)).includes('Imported'), 'without taking the user back');

	// An existing connection
	await page.goto(urlOf('foreign_import.php', 'ppa_fdw'), { waitUntil: 'networkidle0' });
	check(await shown('fi-existing') && !(await shown('fi-new')) && !(await shown('fi-login')), 'an existing connection with a login needs nothing else');
	await page.click('input[name=mode][value=new]');
	check(!(await shown('fi-existing')) && await shown('fi-new') && await shown('fi-login'), '"New" shows its fields');
	await page.type('#fi-password', PASSWORD);
	await fill('fi-port', '99999');   // the browser must not hold up the form for a field out of sight
	await page.click('input[name=mode][value=existing]');
	await press(SHOW);
	check(await shown('fi-tables') && !posts[posts.length - 1].body.includes(PASSWORD), 'back to "Existing": the tables, without sending the typed password');
	await page.click('input[name=mode][value=new]');
	check(await value('fi-port') === '99999' && await value('fi-password') === PASSWORD, 'and back to "New": still filled in');

	// The same connection for a role without a login of its own
	const admin = page;
	const other = await browser.createBrowserContext();
	page = await open(other);
	await login('fdw_dev', 'fdw-dev');
	await page.goto(urlOf('foreign_import.php', 'ppa_fdw'), { waitUntil: 'networkidle0' });
	check(await shown('fi-existing') && await shown('fi-login') && await page.$('#fi-new') === null, 'a role without a login is asked for one');
	await page.type('#fi-user', 'fdw_reader');
	await page.type('#fi-password', PASSWORD);
	await press(SHOW);
	check('customers' in await rows(), 'and gets the tables with it');
	await other.close();
	page = admin;

	// Themes and phone, for the eye
	for (const theme of ['dark', 'default']) {
		await page.setViewport({ width: 1280, height: 800 });
		await page.goto(BASE + 'intro.php?theme=' + theme, { waitUntil: 'networkidle0' });
		await page.goto(urlOf('foreign_import.php', 'ppa_fdw'), { waitUntil: 'networkidle0' });
		await page.click('input[name=mode][value=new]');
		await pick('Test');
		await fill('fi-dbname', 'ppa_remote');
		await page.type('#fi-user', 'fdw_reader');
		await page.type('#fi-password', PASSWORD);
		await press(SHOW);
		await tick('customers');
		await tick('mv_open');
		await press('#fi-to-review');
		const name = theme === 'default' ? 'light' : theme;
		await page.screenshot({ path: `${OUT}${name}-1280-new.png`, fullPage: true });
		await page.setViewport({ width: 400, height: 860 });
		await sleep(200);
		const wide = await page.evaluate(() => document.documentElement.scrollWidth);
		check(wide <= 400, `${name}, 400 px: nothing sticks out (${wide} px)`);
		await page.screenshot({ path: `${OUT}${name}-400.png`, fullPage: true });
		await page.type('#fi-password', 'x');
		await press(SHOW);
		await page.screenshot({ path: `${OUT}${name}-400-error.png`, fullPage: true });
	}

	// Without the first one the server redirects instead of sending X-PPA-Signin
	check(posts.every((p) => p.headers['x-ppa-partial'] === '1' && p.headers['x-ppa-csrf']), 'every step has the headers of the app shell');
	check(pageLoads.length === 0, 'the form was never submitted as a page: ' + pageLoads.length);
	check(![...urls, ...consoleTexts].some((t) => t.includes(PASSWORD) || t.includes(WRONG)), 'the password is in no URL and not in the console');
} catch (e) {
	results.push('ERROR ' + (e && e.stack || e));
	await page.screenshot({ path: OUT + 'exception.png' }).catch(() => {});
} finally {
	try {
		page = (await browser.pages()).find((p) => p.url().startsWith(BASE)) || page;
		await page.goto(BASE + 'intro.php?theme=default', { waitUntil: 'networkidle0' });
		await sql('DROP EXTENSION IF EXISTS postgres_fdw CASCADE; DROP VIEW IF EXISTS public.customer_names');
	} catch (e) {
		results.push('ERROR cleanup: ' + e.message);
	}
}

console.log(results.join('\n'));
console.log('\nJS errors:\n' + (errors.length ? errors.join('\n') : '(none)'));
await browser.close();
process.exit(results.some((r) => !r.startsWith('ok')) || errors.length ? 1 : 0);
