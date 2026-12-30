/*
 * The import page for foreign tables (foreign_import.php).
 *
 * The page is one form with three steps: the connection, the tables and the
 * SQL to review. Each step posts the whole form in the background and gets
 * JSON back, so the typed password only ever sits in its field and in those
 * requests. The form must never be submitted as a page: its submit is always
 * cancelled here, and its button is off until this script is ready.
 *
 * Names from the remote server are only written with textContent or value.
 *
 * The handlers are delegated and bound once, at the top level.
 */
(function () {
	'use strict';

	// The page being shown, null on any other one:
	//  form, schemas (from the server), rows (of the chosen schema),
	//  named (whether the user wrote the connection name),
	//  request and action (what is being waited for)
	var page = null;

	function byId(id) { return document.getElementById(id); }

	/** The page, if the element is in its form */
	function pageOf(el) {
		return page && el && page.form.contains(el) ? page : null;
	}

	/* ---- Step 1: the connection ---- */

	/**
	 * Shows the fields that the chosen connection needs. The others are also
	 * turned off: they keep what was typed, but it isn't sent, and a bad port
	 * nobody can see doesn't keep the browser from submitting the form.
	 */
	function showGroups(p) {
		var isNew = p.form.elements.mode.value === 'new';
		var server = byId('fi-server');
		var option = server ? server.options[server.selectedIndex] : null;
		setShown(byId('fi-existing'), !isNew);
		setShown(byId('fi-new'), isNew);
		setShown(byId('fi-login'), isNew || !!option && option.getAttribute('data-mapped') === '0');
	}

	/** @param group null when this role has no such choice */
	function setShown(group, shown) {
		if (!group) return;
		group.hidden = !shown;
		group.querySelectorAll('input, select').forEach(function (f) { f.disabled = !shown; });
	}

	/** The picked server's address goes into the fields */
	function fillAddress() {
		var picker = byId('app_server');
		if (picker.selectedIndex < 1) return;
		var option = picker.options[picker.selectedIndex];
		byId('fi-host').value = option.getAttribute('data-host');
		byId('fi-port').value = option.getAttribute('data-port');
		byId('fi-sslmode').value = option.getAttribute('data-sslmode') || 'unspecified';
		if (option.getAttribute('data-dbname')) byId('fi-dbname').value = option.getAttribute('data-dbname');
	}

	/** A connection name from the picked server and the database */
	function suggestName(p) {
		var picker = byId('app_server');
		if (p.named || !picker || picker.selectedIndex < 1) return;
		var option = picker.options[picker.selectedIndex];
		var server = option.text;
		var database = byId('fi-dbname').value;
		// One of a single database is listed as "server / database"
		var suffix = ' / ' + option.getAttribute('data-dbname');
		if (server.slice(-suffix.length) === suffix) server = server.slice(0, -suffix.length);
		byId('fi-new-name').value = (server + (database ? '_' + database : ''))
			.toLowerCase().replace(/[^a-z0-9_]/gu, '_').slice(0, 63);
	}

	/* ---- Step 2: the tables ---- */

	function showTables(p) {
		var select = byId('fi-schema');
		select.textContent = '';
		p.schemas.forEach(function (schema) {
			var option = document.createElement('option');
			option.value = option.textContent = schema.name;
			select.appendChild(option);
		});
		byId('fi-filter').value = '';
		byId('fi-choose').hidden = byId('fi-to-review').hidden = p.schemas.length === 0;
		listTables(p);
		byId('fi-tables').hidden = false;
	}

	/** Fills the list with the chosen schema's tables, none ticked */
	function listTables(p) {
		var list = byId('fi-list');
		var texts = byId('fi-tables');
		var schema = p.schemas[byId('fi-schema').selectedIndex];
		var all = document.createDocumentFragment();
		p.rows = (schema ? schema.tables : []).map(function (table) {
			var item = document.createElement('li');
			var label = document.createElement('label');
			var box = document.createElement('input');
			label.className = 'foreign-row';
			box.type = 'checkbox';
			box.value = table.name;
			box.disabled = table.taken;
			label.appendChild(box);
			addText(label, '', table.name);
			// Nothing for a table: most of them are
			if (table.kind !== 'table') addText(label, 'vault-hint', texts.getAttribute('data-' + table.kind));
			if (table.taken) addText(label, 'vault-hint', texts.getAttribute('data-taken'));
			item.appendChild(label);
			all.appendChild(item);
			return { table: table, item: item, box: box };
		});
		list.textContent = '';
		list.appendChild(all);
		list.scrollTop = 0;
		filterTables(p);
	}

	function addText(label, cls, text) {
		var span = document.createElement('span');
		if (cls) span.className = cls;
		span.textContent = text;
		label.appendChild(span);
	}

	function filterTables(p) {
		var text = byId('fi-filter').value.trim().toLowerCase();
		var shown = 0;
		p.rows.forEach(function (row) {
			row.item.hidden = row.table.name.toLowerCase().indexOf(text) === -1;
			if (!row.item.hidden) shown++;
		});
		byId('fi-list').hidden = shown === 0;
		byId('fi-none').hidden = shown > 0;
		updateAll(p);
	}

	/** The rows that "Select all" is about */
	function selectable(p) {
		return p.rows.filter(function (row) { return !row.item.hidden && !row.table.taken; });
	}

	function updateAll(p) {
		var rows = selectable(p);
		var ticked = rows.filter(function (row) { return row.box.checked; }).length;
		var all = byId('fi-all');
		all.disabled = rows.length === 0;
		all.checked = ticked > 0 && ticked === rows.length;
		all.indeterminate = ticked > 0 && ticked < rows.length;
	}

	/** The ticked tables, those the filter hides too */
	function chosen(p) {
		return p.rows.filter(function (row) { return row.box.checked; }).map(function (row) {
			return { name: row.table.name, kind: row.table.kind };
		});
	}

	/* ---- Requests ---- */

	function setBusy(p, busy) {
		p.form.setAttribute('aria-busy', busy ? 'true' : 'false');
		p.form.querySelectorAll('input[type="submit"], input[type="button"]').forEach(function (b) { b.disabled = busy; });
	}

	/** Forgets a request for a step whose input has changed. Not a create: that one happens. */
	function cancel(p, action) {
		if (!p.request || p.action !== action) return;
		p.request.abort();
		p.request = null;
		setBusy(p, false);
	}

	/** The SQL on the page no longer is what Create would run */
	function hideReview(p) {
		cancel(p, 'review');
		byId('fi-review').hidden = true;
	}

	/** Tables and SQL belong to another connection now */
	function hideTables(p) {
		cancel(p, 'tables');
		hideReview(p);
		byId('fi-tables').hidden = true;
	}

	function goTo(step) {
		step.querySelector('h3').focus({ preventScroll: true });
		step.scrollIntoView({ block: 'nearest' });
	}

	/** @param step 'connection' or 'tables': where the user has to change something */
	function showError(text, step) {
		var error = byId('fi-error');
		error.textContent = text;
		error.hidden = false;
		var target = step === 'tables' && !byId('fi-tables').hidden ? byId('fi-tables').querySelector('h3') : null;
		if (!target) {
			// The first one left empty, else the last one
			var fields = ['fi-server', 'fi-host', 'fi-dbname', 'fi-new-name', 'fi-user', 'fi-password'].map(byId)
				.filter(function (f) { return f && !f.closest('[hidden]'); });
			target = fields.filter(function (f) { return f.id !== 'fi-password' && f.value === ''; })[0] || fields[fields.length - 1];
		}
		target.focus({ preventScroll: true });
		error.scrollIntoView({ block: 'nearest' });
	}

	/**
	 * Posts the form for one step
	 * @param action 'tables', 'review' or 'create'
	 * @param done Gets the answer; false when that isn't what it should be
	 */
	function send(p, action, done) {
		if (p.request) return;

		var data = new FormData(p.form);
		data.set('action', action);
		if (action !== 'tables') {
			data.set('remote_schema', byId('fi-schema').value);
			data.set('tables', JSON.stringify(chosen(p)));
		}

		var request = p.request = new AbortController();
		var signin = null;
		p.action = action;
		byId('fi-error').hidden = true;
		setBusy(p, true);

		fetch(p.form.getAttribute('action'), {
			method: 'POST',
			body: data,
			credentials: 'same-origin',
			// Only a request of the app shell gets told where to sign in
			headers: { 'X-PPA-Partial': '1', 'X-PPA-CSRF': window.ppa.csrfToken() },
			signal: request.signal
		}).then(function (res) {
			signin = res.headers.get('X-PPA-Signin');
			return res.text();
		}).then(JSON.parse).catch(function () {
			return null;   // an HTML page (a login, an error), or no answer at all
		}).then(function (answer) {
			answer = answer || {};
			// It's done, also when the user went elsewhere meanwhile: then
			// only the tree changes. The buttons stay off until the next page
			// is there.
			if (action === 'create' && typeof answer.url === 'string') {
				if (page === p) window.ppa.visit(answer.url);
				else window.ppa.reloadTree();
				return;
			}
			if (page !== p || p.request !== request) return;   // no longer wanted
			p.request = null;
			setBusy(p, false);
			if (signin) location.href = signin;
			else if (typeof answer.error === 'string') showError(answer.error, answer.step);
			else if (!done || !done(answer)) {
				// A create may have been done, only its answer got lost
				showError(p.form.getAttribute(action === 'create' ? 'data-lost-create' : 'data-bad-response'),
					action === 'tables' ? 'connection' : 'tables');
			}
		});
	}

	function loadTables(p) {
		send(p, 'tables', function (answer) {
			if (!Array.isArray(answer.schemas)) return false;
			p.schemas = answer.schemas;
			hideReview(p);
			showTables(p);
			goTo(byId('fi-tables'));
			return true;
		});
	}

	function review(p) {
		send(p, 'review', function (answer) {
			if (typeof answer.sql !== 'string') return false;
			byId('fi-sql').textContent = answer.sql;
			byId('fi-review').hidden = false;
			goTo(byId('fi-review'));
			return true;
		});
	}

	/* ---- Events ---- */

	// On document, so before js/app.js, which listens on window and leaves
	// a cancelled submit alone
	document.addEventListener('submit', function (e) {
		if (e.target.id !== 'foreign-import') return;
		e.preventDefault();
		if (pageOf(e.target)) loadTables(page);
	});

	document.addEventListener('click', function (e) {
		var p = pageOf(e.target);
		if (!p) return;
		if (e.target.id === 'fi-to-review') review(p);
		else if (e.target.id === 'fi-create') send(p, 'create');
	});

	// Enter would press "Show tables", which starts step 2 over
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && pageOf(e.target) && e.target.closest('#fi-tables') && e.target.type !== 'button') e.preventDefault();
	});

	document.addEventListener('input', function (e) {
		var p = pageOf(e.target);
		if (!p) return;
		if (e.target.closest('#fi-tables')) {
			if (e.target.id === 'fi-filter') filterTables(p);
			return;
		}
		if (e.target.id === 'app_server') fillAddress();
		if (e.target.id === 'fi-new-name') p.named = true;
		if (e.target.id === 'app_server' || e.target.id === 'fi-dbname') suggestName(p);
		showGroups(p);
		hideTables(p);
	});

	document.addEventListener('change', function (e) {
		var p = pageOf(e.target);
		if (!p || !e.target.closest('#fi-tables') || e.target.id === 'fi-filter') return;
		if (e.target.id === 'fi-schema') {
			listTables(p);
		} else {
			if (e.target.id === 'fi-all') selectable(p).forEach(function (row) { row.box.checked = e.target.checked; });
			updateAll(p);
		}
		hideReview(p);
	});

	document.addEventListener('ppa:unload', function () {
		// Aborting wouldn't stop a create, only hide how it ended
		if (page && page.request && page.action !== 'create') page.request.abort();
		page = null;
	});

	document.addEventListener('ppa:load', function () {
		var form = byId('foreign-import');
		// Also fires for a dialog over the page
		if (!form || (page && page.form === form)) return;
		page = { form: form, schemas: [], rows: [], named: false, request: null, action: '' };
		showGroups(page);
		setBusy(page, false);
	});
})();
