// Takes the screenshots in docs/screenshot from a running test site with
// the fixtures loaded (KEEP=1 tests/run.sh, or the compose file directly).
// It adds some sample rows first, so only point it at a throwaway database.
//
//   node tests/browser/screenshots.mjs [base] [output dir] [name filter]
//
// With a name filter only the pictures whose name contains it are written:
// "foreign" for foreign-browse.png and foreign-import.png.
//
// Not after BROWSER=1 tests/run.sh: that adds a server folder for its tests
// ("Browser folder"), which would be in the tree of every picture. Take them
// on a fresh stack.
import puppeteer from 'puppeteer-core';
import crypto from 'crypto';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const here = path.dirname(fileURLToPath(import.meta.url));
const BASE = (process.argv[2] || 'http://127.0.0.1:8080/').replace(/\/?$/, '/');
const OUT = path.resolve(process.argv[3] || path.join(here, '../../docs/screenshot'));
const ONLY = process.argv[4] || '';
fs.mkdirSync(OUT, { recursive: true });

const SERVER = 'db:5432:allow';
const Q = encodeURIComponent(SERVER);
const DB = `server=${Q}&database=ppa_test`;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const browser = await puppeteer.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', headless: true, args: ['--no-sandbox', '--hide-scrollbars'] });
const page = await browser.newPage();
await page.setExtraHTTPHeaders({'Remote-User': 'ppa-test', 'Remote-Groups': 'role-admin'});
await page.setViewport({ width: 1280, height: 760 });

async function shot(name) {
	if (!name.includes(ONLY)) return;
	await sleep(400);   // let dialogs and popups finish their animation
	await page.screenshot({ path: path.join(OUT, name + '.png') });
	console.log('wrote', path.join(OUT, name + '.png'));
}
async function go(url) {
	await page.goto(BASE + url, { waitUntil: 'networkidle0' });
}
async function sql(query, database = 'ppa_test') {
	await page.evaluate(async (q, server, database) => {
		await fetch('sql.php', { method: 'POST', body: new URLSearchParams({ ppa_csrf: document.querySelector('meta[name="ppa-csrf"]').content,  server, database, query: q, ppa_run_unsafe: "1" }) });
	}, query, SERVER, database);
}
async function openTree(...names) {
	for (const name of names) {
		const link = await page.evaluateHandle((t) => [...document.querySelectorAll('#ppa-tree .ppa-label')].find((a) => a.textContent === t && a.offsetParent), name);
		const li = await link.evaluateHandle((a) => a.closest('li'));
		const open = await li.evaluate((l) => l.getAttribute('aria-expanded') === 'true');
		if (!open) await li.evaluate((l) => l.querySelector('.ppa-twisty').click());
		await page.waitForNetworkIdle({ idleTime: 200 }).catch(() => {});
	}
}

// Log in and add sample data.
await go('intro.php');
await page.evaluate(async (server, pw) => {
	await fetch('redirect.php', { method: 'POST', body: new URLSearchParams({ ppa_csrf: document.querySelector('meta[name="ppa-csrf"]').content,  subject: 'server', server, loginServer: server, loginUsername: 'ppa', ['loginPassword_' + pw]: 'ppa', loginSubmit: 'Login' }) });
}, SERVER, crypto.createHash('md5').update(SERVER).digest('hex'));
await sql(`
	INSERT INTO shop.customer (name, email)
	SELECT n, lower(n) || '@example.com' FROM unnest(ARRAY['Dewi','Eko','Fatima','Gita','Hana','Ivan','Joko','Kartika']) AS n
	WHERE NOT EXISTS (SELECT 1 FROM shop.customer WHERE name = 'Dewi');
	INSERT INTO shop.orders (customer_id, status, total, note, data)
	SELECT 1 + (i * 7) % 11, (ARRAY['new','paid','shipped']::shop.order_status[])[1 + i % 3],
		round((5 + (i * 37) % 240)::numeric + 0.99, 2),
		CASE WHEN i % 4 = 0 THEN 'gift wrap' END,
		jsonb_build_object('items', 1 + i % 5)
	FROM generate_series(1, 40) i
	WHERE (SELECT count(*) FROM shop.orders) < 10;
	-- The fixtures have an HTML-escaping test name; not for the docs.
	UPDATE shop.customer SET name = 'Chen' WHERE name LIKE 'Chen%';
	REFRESH MATERIALIZED VIEW shop.order_totals;
	ANALYZE shop.orders;`);

// 1. Browsing a table, with the tree open.
await go(`display.php?${DB}&schema=shop&subject=table&table=orders`);
await openTree('Test', 'ppa_test', 'Schemas', 'shop', 'Tables');
await shot('browse');

// 2. The SQL editor suggesting tables.
await go(`database.php?${DB}&subject=database&action=sql`);
await page.evaluate(() => {
	const cm = document.querySelector('.CodeMirror').CodeMirror;
	cm.setValue('SELECT c.name, count(o.id) AS orders, sum(o.total) AS total\nFROM shop.customer c\nJOIN shop');
	cm.focus();
	cm.setCursor(cm.lineCount(), 0);
});
await page.keyboard.type('.');
await page.waitForSelector('.CodeMirror-hints').catch(() => {});
await shot('sql-editor');

// 3. Results under the editor.
await page.keyboard.press('Escape');
await page.evaluate(() => {
	const cm = document.querySelector('.CodeMirror').CodeMirror;
	cm.setValue('SELECT c.name, count(o.id) AS orders, sum(o.total) AS total\nFROM shop.customer c\nJOIN shop.orders o ON o.customer_id = c.id\nGROUP BY c.name\nORDER BY total DESC;');
	const p = document.querySelector('input[name=paginate]');
	if (p) p.checked = false;
});
await Promise.all([page.click('input[name=execute]'), page.waitForNetworkIdle({ idleTime: 300 })]);
await shot('sql-results');

// 4. Editing a row in the side panel.
await go(`display.php?${DB}&schema=shop&subject=table&table=orders`);
await page.click('a[href*="action=confeditrow"]');
await page.waitForSelector('dialog.ppa-dialog-panel[open]');
await shot('edit-panel');

// 5. Dark theme.
await go(`display.php?${DB}&schema=shop&subject=table&table=orders&theme=dark`);
await shot('dark');
await go('intro.php?theme=default');

// 6. Browsing a foreign table. Its remote side is a small CRM in ppa_remote.
await sql(`
	CREATE SCHEMA IF NOT EXISTS crm;
	CREATE TABLE IF NOT EXISTS crm.clients (id int PRIMARY KEY, name text NOT NULL, city text, plan text, since date);
	CREATE TABLE IF NOT EXISTS crm.contacts (id int PRIMARY KEY, client_id int, name text, email text);
	CREATE TABLE IF NOT EXISTS crm.deals (id int PRIMARY KEY, client_id int, title text, amount numeric(12,2));
	CREATE TABLE IF NOT EXISTS crm.invoices (id int PRIMARY KEY, client_id int, total numeric(12,2), paid boolean);
	CREATE TABLE IF NOT EXISTS crm.products (id int PRIMARY KEY, name text, price numeric(12,2));
	CREATE OR REPLACE VIEW crm.open_invoices AS SELECT id, client_id, total FROM crm.invoices WHERE NOT paid;
	INSERT INTO crm.clients
	SELECT i, (ARRAY['Harbor','Maple','Summit','Lotus','Cedar'])[1 + i % 5] || ' ' || (ARRAY['Coffee','Books','Travel','Design','Foods','Cycles','Studio'])[1 + i % 7],
		(ARRAY['Jakarta','Bandung','Surabaya','Medan'])[1 + i % 4], (ARRAY['free','team','business'])[1 + i % 3], date '2025-01-06' + i * 9
	FROM generate_series(1, 35) i
	WHERE NOT EXISTS (SELECT 1 FROM crm.clients);
	GRANT USAGE ON SCHEMA crm TO fdw_reader;
	GRANT SELECT ON ALL TABLES IN SCHEMA crm TO fdw_reader;`, 'ppa_remote');
await sql(`
	CREATE SCHEMA IF NOT EXISTS crm;
	CREATE FOREIGN TABLE IF NOT EXISTS crm.clients (id int, name text, city text, plan text, since date) SERVER crm_server;
	CREATE FOREIGN TABLE IF NOT EXISTS crm.deals (id int, client_id int, title text, amount numeric(12,2)) SERVER crm_server;`, 'ppa_fdw');
await go(`display.php?server=${Q}&database=ppa_fdw&schema=crm&subject=table&table=clients`);
await openTree('Test', 'ppa_fdw', 'Schemas', 'crm', 'Tables');
// This tree is longer than the picture: wide enough for all its names, and
// without the line that the bottom edge would cut through
await page.evaluate(() => {
	document.getElementById('ppa-app').style.setProperty('--ppa-sidebar-width', '235px');
	document.querySelectorAll('#ppa-tree .ppa-label').forEach((a) => {
		if (a.getBoundingClientRect().bottom > window.innerHeight) a.closest('li').style.visibility = 'hidden';
	});
});
await shot('foreign-browse');

// 7. Importing foreign tables, up to the review: nothing gets created.
await go(`foreign_import.php?server=${Q}&database=ppa_fdwnew&schema=public&subject=schema`);
await page.select('#app_server', 'Test');
await page.type('#fi-dbname', 'ppa_remote');
await page.$eval('#fi-new-name', (f) => f.select());   // over the suggested name
await page.type('#fi-new-name', 'crm_server');
await page.type('#fi-user', 'fdw_reader');
await page.type('#fi-password', 'Fdw-reader-1');
await page.click('#foreign-import input[type=submit]');
await page.waitForSelector('#fi-tables:not([hidden])');
await page.select('#fi-schema', 'crm');
for (const table of ['clients', 'contacts', 'deals', 'invoices']) await page.click(`#fi-list input[value="${table}"]`);
await page.click('#fi-to-review');
await page.waitForSelector('#fi-review:not([hidden])');
await page.evaluate(() => window.scrollBy(0, document.getElementById('fi-tables').getBoundingClientRect().top));
await shot('foreign-import');

// 8. Phone: a page, and the sidebar slid in over it.
await page.setViewport({ width: 390, height: 780, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
await go(`display.php?${DB}&schema=shop&subject=table&table=orders`);
await shot('phone');
await page.tap('#ppa-sidebar-toggle');
await shot('phone-sidebar');

await browser.close();
