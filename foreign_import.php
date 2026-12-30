<?php

	/**
	 * Import foreign tables: connects to another PostgreSQL database over
	 * postgres_fdw and creates foreign tables for the tables chosen there,
	 * in the current schema.
	 *
	 * One page with three steps. The connection form is shown once; each
	 * step posts it again to an action here that answers with JSON (see
	 * js/foreign_import.js). So the typed password stays in the browser's
	 * form: it is never written into the page, the session or an answer.
	 */

	// Whatever gets printed before an answer (a PHP warning, say) must not
	// end up in it, see answer().
	ob_start();

	include_once('./libraries/lib.inc.php');
	include_once('./classes/ForeignImport.php');

	$action = (isset($_REQUEST['action']) && is_scalar($_REQUEST['action'])) ? (string) $_REQUEST['action'] : '';

	/**
	 * Sends the answer to one of the actions, and nothing else
	 */
	function answer(array $answer) {
		ob_clean();
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		echo json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE);
		exit;
	}

	/** The current schema, '' when the request doesn't have one */
	function importSchema(): string {
		global $data;
		return (string) $data->_schema;
	}

	/** The import into the current schema, over the current connection */
	function foreignImport(): ForeignImport {
		global $data;
		return new ForeignImport(ForeignImport::pgRunner($data->conn->_connectionID), importSchema());
	}

	/**
	 * What keeps this role from importing anything, or from adding a new
	 * connection. Plain text, '' for nothing.
	 * @param $check What ForeignImport::check() returned
	 * @param $new Whether it is about a new connection
	 */
	function importObstacle(array $check, bool $new): string {
		global $lang;

		if (!$check['schema_exists']) return sprintf($lang['strforeignnoschema'], importSchema());
		if (!$check['schema_ok']) return sprintf($lang['strforeignnocreate'], importSchema());
		if (!$new || $check['new_ok']) return '';
		if ($check['reason'] === 'extension') return ForeignImport::noExtension($check['detail']);
		return $lang[$check['reason'] === 'wrapper' ? 'strforeignnowrapper' : 'strforeignunavailable'];
	}

	/**
	 * What listTables() found, in the order to show it: public first, then
	 * by name
	 */
	function sortedSchemas(array $list): array {
		$schemas = array();
		foreach ($list as $name => $tables) {
			usort($tables, function ($a, $b) { return strcmp($a['name'], $b['name']); });
			// PHP makes the key "123" a number
			$schemas[] = array('name' => (string) $name, 'tables' => $tables);
		}
		usort($schemas, function ($a, $b) {
			return ($b['name'] === 'public') <=> ($a['name'] === 'public') ?: strcmp($a['name'], $b['name']);
		});
		return $schemas;
	}

	/**
	 * The steps: 'tables' lists what can be imported, 'review' shows the SQL
	 * and 'create' runs it.
	 * @return The answer; an error is thrown
	 */
	function runStep(string $action): array {
		global $data, $misc, $lang;

		// The password must not be in a URL
		if (!Misc::isPost()) throw new ForeignImportError($lang['strforeignneedspost'], 'connection');
		if (!$data->hasImportForeignSchema()) throw new ForeignImportError($lang['strforeignversion'], 'connection');

		$import = foreignImport();
		$check = $import->check();
		$obstacle = importObstacle($check, ($_POST['mode'] ?? '') !== 'existing');
		if ($obstacle !== '') throw new ForeignImportError($obstacle, 'connection');
		$c = ForeignImport::connection($_POST, $check);

		if ($action === 'tables') return array('schemas' => sortedSchemas($import->listTables($c)));

		$schema = isset($_POST['remote_schema']) && is_string($_POST['remote_schema']) ? $_POST['remote_schema'] : '';
		$tables = isset($_POST['tables']) && is_string($_POST['tables']) ? json_decode($_POST['tables'], true) : null;
		if (!is_array($tables)) throw new ForeignImportError($lang['strforeignbadtables'], 'tables');

		if ($action === 'review') {
			$sql = $import->setupSql($c, true);
			$sql[] = $import->importSql($c, $schema, ForeignImport::tableNames($tables));
			return array('sql' => "BEGIN;\n" . implode(";\n", $sql) . ";\nCOMMIT;");
		}

		$count = $import->create($c, $schema, $tables);
		return array('url' => "tables.php?{$misc->hrefRaw}&subject=schema&imported={$count}");
	}

	/**
	 * <option>s that fill in the address of a server the user has in
	 * phpPgAdmin. Only the address may be taken from it. Not from
	 * getServers(): that mixes in the session's logins, with the settings
	 * the servers had when the user logged in. Sorted as it does.
	 * @param $pooled Set to whether servers behind PgBouncer were left out.
	 *        postgres_fdw sets search_path when it connects; with transaction
	 *        pooling that would stay for the next client of the pooler.
	 */
	function serverOptions(bool &$pooled): string {
		global $misc;

		$pooled = false;
		$options = '';
		$servers = $misc->getLoginTargets();
		usort($servers, function ($a, $b) { return strcmp($a['desc'], $b['desc']); });
		foreach ($servers as $server) {
			if (($server['host'] ?? '') === '') continue;
			if (!empty($server['pgbouncer'])) {
				$pooled = true;
				continue;
			}
			$options .= "<option"
				. " data-host=\"" . htmlspecialchars($server['host']) . "\""
				. " data-port=\"" . htmlspecialchars((string) ($server['port'] ?? '')) . "\""
				. " data-sslmode=\"" . htmlspecialchars((string) ($server['sslmode'] ?? '')) . "\""
				// Only a per-database server has one
				. " data-dbname=\"" . htmlspecialchars($server['database'] ?? '') . "\""
				. ">" . htmlspecialchars($server['desc']) . "</option>\n";
		}
		return $options;
	}

	/**
	 * The page: the connection form, and the containers of the other steps
	 */
	function doDefault() {
		global $data, $misc, $lang;

		$misc->printHeader($lang['strforeignimport'], '<script src="' . htmlspecialchars($misc->asset('js/foreign_import.js')) . '"></script>');
		$misc->printBody();
		$misc->printTrail('schema');
		$misc->printTitle($lang['strforeignimport']);

		$obstacle = '';
		$check = array('servers' => array(), 'new_ok' => false);
		$role = '';
		if (!$data->hasImportForeignSchema()) $obstacle = $lang['strforeignversion'];
		else {
			try {
				$check = foreignImport()->check();
				$obstacle = importObstacle($check, !$check['servers']);
				// The login may have been given another role to act as
				$role = (string) $data->selectField('SELECT current_user AS name', 'name');
			} catch (Throwable $e) {
				$obstacle = ForeignImport::known($e, 'connection')->getMessage();
			}
		}
		if ($obstacle !== '') {
			echo "<p class=\"message error\" role=\"alert\">", nl2br(htmlspecialchars($obstacle)), "</p>\n";
			$misc->printFooter();
			return;
		}

		$servers = $check['servers'];
		$existing = (bool) $servers;
		$hidden = " hidden=\"hidden\"";

		echo "<noscript><p class=\"message error\">", htmlspecialchars($lang['strforeignnojs']), "</p></noscript>\n";
		// Nothing typed is ever a value here. method="post", so that even
		// without the script the password can't get into a URL.
		echo "<form id=\"foreign-import\" class=\"vault-form\" autocomplete=\"off\" action=\"foreign_import.php\" method=\"post\"",
			" data-bad-response=\"", htmlspecialchars($lang['strforeignbadresponse']), "\"",
			" data-lost-create=\"", htmlspecialchars($lang['strforeignlostcreate']), "\">\n";
		echo $misc->form;

		if ($existing && $check['new_ok']) {
			echo "<fieldset class=\"vault-access\"><legend>", htmlspecialchars($lang['strforeignconnection']), "</legend>\n";
			echo "<label><input type=\"radio\" name=\"mode\" value=\"existing\" checked=\"checked\" /> ",
				htmlspecialchars($lang['strforeignexisting']), "</label>\n";
			echo "<label><input type=\"radio\" name=\"mode\" value=\"new\" /> ", htmlspecialchars($lang['strforeignnew']), "</label>\n";
			echo "</fieldset>\n";
		} else {
			echo "<input type=\"hidden\" name=\"mode\" value=\"", ($existing ? 'existing' : 'new'), "\" />\n";
		}

		if ($existing) {
			echo "<div id=\"fi-existing\">\n";
			echo "<div class=\"vault-field\"><label for=\"fi-server\">", htmlspecialchars($lang['strforeignconnection']), "</label>",
				"<select id=\"fi-server\" name=\"server_name\">\n";
			foreach ($servers as $server) {
				$text = $server['name'] . ($server['location'] !== '' ? " ({$server['location']})" : '');
				// data-mapped: 0 when it needs a user and a password
				echo "<option value=\"", htmlspecialchars($server['name']), "\" data-mapped=\"", ($server['mapped'] ? '1' : '0'), "\">",
					htmlspecialchars($text), "</option>\n";
			}
			echo "</select>";
			if (!$check['new_ok'])
				echo "<span class=\"vault-hint\">", nl2br(htmlspecialchars(importObstacle($check, true))), "</span>";
			echo "</div>\n</div>\n";
		}

		if ($check['new_ok']) {
			$pooled = false;
			$options = serverOptions($pooled);
			echo "<div id=\"fi-new\"", ($existing ? $hidden : ''), ">\n";
			// Without a name, so that the choice itself is never posted
			echo "<div class=\"vault-field\"><label for=\"app_server\">", htmlspecialchars($lang['strforeignpicker']), "</label>",
				"<select id=\"app_server\">\n<option value=\"\"></option>\n", $options, "</select>",
				"<span class=\"vault-hint\">", htmlspecialchars($lang['strforeignpickerhint']), "</span>";
			if ($pooled)
				echo "<span class=\"vault-hint\">", htmlspecialchars($lang['strforeignpickerpooled']), "</span>";
			echo "</div>\n";
			echo "<div class=\"vault-field\"><label for=\"fi-host\">", htmlspecialchars($lang['strhost']), "</label>",
				"<input type=\"text\" id=\"fi-host\" name=\"host\" maxlength=\"253\" />",
				"<span class=\"vault-hint\">", htmlspecialchars($lang['strforeignhosthint']), "</span></div>\n";
			echo "<div class=\"vault-field\"><label for=\"fi-port\">", htmlspecialchars($lang['strport']), "</label>",
				"<input type=\"number\" id=\"fi-port\" name=\"port\" min=\"1\" max=\"65535\" value=\"5432\" /></div>\n";
			echo "<div class=\"vault-field\"><label for=\"fi-sslmode\">", htmlspecialchars($lang['strvaultsslmode']), "</label>",
				"<select id=\"fi-sslmode\" name=\"sslmode\">\n";
			// All that a server in the picker can have
			foreach (Connection::SSLMODES as $mode)
				echo "<option value=\"{$mode}\"", ($mode === 'prefer' ? ' selected="selected"' : ''), ">{$mode}</option>\n";
			echo "</select></div>\n";
			echo "<div class=\"vault-field\"><label for=\"fi-dbname\">", htmlspecialchars($lang['strdatabase']), "</label>",
				"<input type=\"text\" id=\"fi-dbname\" name=\"dbname\" maxlength=\"63\" /></div>\n";
			echo "<div class=\"vault-field\"><label for=\"fi-new-name\">", htmlspecialchars($lang['strforeignname']), "</label>",
				"<input type=\"text\" id=\"fi-new-name\" name=\"new_name\" maxlength=\"63\" /></div>\n";
			echo "</div>\n";
		}

		// For a new connection, and for one that has no login for this role
		echo "<div id=\"fi-login\"", ($existing && $servers[0]['mapped'] ? $hidden : ''), ">\n";
		echo "<div class=\"vault-field\"><label for=\"fi-user\">", htmlspecialchars($lang['strvaultpgusername']), "</label>",
			"<input type=\"text\" id=\"fi-user\" name=\"user\" maxlength=\"63\" autocomplete=\"off\" class=\"vault-mono\" />",
			"<span class=\"vault-hint\">", htmlspecialchars(sprintf($lang['strforeignrolehint'], $role)), "</span></div>\n";
		// The mapping belongs to the database role, which a shared login gives
		// to everyone it is shared with
		if (($misc->getServerInfo()['vault_kind'] ?? null) === 'shared')
			echo "<p class=\"message error\" role=\"note\">", htmlspecialchars($lang['strforeignshared']), "</p>\n";
		echo "<div class=\"vault-field\"><label for=\"fi-password\">", htmlspecialchars($lang['strpassword']), "</label>",
			"<input type=\"password\" id=\"fi-password\" name=\"password\" maxlength=\"1000\" autocomplete=\"new-password\" />",
			"<span class=\"vault-hint\">", htmlspecialchars($lang['strforeignpwhint']), "</span></div>\n";
		echo "</div>\n";

		// The script turns the button on: until it can handle the form, a
		// submit would load a page with the password in the request
		echo "<p><input type=\"submit\" class=\"vault-primary\" disabled=\"disabled\" value=\"", htmlspecialchars($lang['strforeignshowtables']), "\" /></p>\n";
		echo "<p id=\"fi-error\" class=\"message error\" role=\"alert\"{$hidden}></p>\n";

		// The script fills these in. Their fields have no names: what is
		// chosen gets posted as remote_schema and tables.
		echo "<div id=\"fi-tables\"{$hidden} data-taken=\"", htmlspecialchars($lang['strforeigntaken']), "\"",
			" data-view=\"", htmlspecialchars($lang['strview']), "\" data-matview=\"", htmlspecialchars($lang['strmaterializedview']), "\">\n";
		echo "<h3 tabindex=\"-1\">", htmlspecialchars($lang['strtables']), "</h3>\n";
		echo "<div id=\"fi-choose\">\n";
		echo "<div class=\"vault-field\"><label for=\"fi-schema\">", htmlspecialchars($lang['strschema']), "</label>",
			"<select id=\"fi-schema\"></select></div>\n";
		echo "<div class=\"vault-field\"><label for=\"fi-filter\">", htmlspecialchars($lang['strfilter']), "</label>",
			"<input type=\"text\" id=\"fi-filter\" autocomplete=\"off\" /></div>\n";
		echo "<label class=\"foreign-row\"><input type=\"checkbox\" id=\"fi-all\" /> <span>", htmlspecialchars($lang['strselectall']), "</span></label>\n";
		echo "<ul id=\"fi-list\"></ul>\n";
		echo "</div>\n";
		echo "<p id=\"fi-none\"{$hidden}>", htmlspecialchars($lang['strnotables']), "</p>\n";
		echo "<p><input type=\"button\" id=\"fi-to-review\" class=\"vault-primary\" value=\"", htmlspecialchars($lang['strforeignreview']), "\" /></p>\n";
		echo "</div>\n";

		echo "<div id=\"fi-review\"{$hidden}>\n";
		echo "<h3 tabindex=\"-1\">", htmlspecialchars($lang['strforeignreview']), "</h3>\n";
		echo "<pre id=\"fi-sql\"></pre>\n";
		echo "<p><input type=\"button\" id=\"fi-create\" class=\"vault-primary\" value=\"", htmlspecialchars($lang['strcreate']), "\" /></p>\n";
		echo "</div>\n";
		echo "</form>\n";

		$misc->printFooter();
	}

	if (in_array($action, array('tables', 'review', 'create'), true)) {
		try {
			$answer = runStep($action);
		} catch (Throwable $e) {
			$e = ForeignImport::known($e, 'connection');
			$answer = array('error' => $e->getMessage(), 'step' => $e->step);
		}
		answer($answer);
	}
	doDefault();
