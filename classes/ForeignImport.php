<?php

include_once('./classes/ForeignSource.php');
include_once('./classes/database/Connection.php');

/**
 * Something the user has to know about. The message is plain text, not
 * escaped for HTML.
 */
class ForeignImportError extends Exception {

	/** Which step of the page it belongs to: 'connection' or 'tables' */
	public $step;

	function __construct(string $message, string $step) {
		parent::__construct($message);
		$this->step = $step;
	}
}

/**
 * Imports tables of a remote PostgreSQL database as foreign tables, over
 * postgres_fdw: sets up the connection, lists what is there and creates the
 * chosen tables, all or nothing.
 *
 * It handles the remote password. Whatever a statement with the password in
 * it makes the server say goes through redact() before it leaves this class,
 * and the original exception is not passed along as the previous one.
 */
class ForeignImport {

	private const MASK = '********';

	private $run;
	private $schema;

	/**
	 * @param $run Runs one statement: takes the SQL, returns the rows as
	 *        associative arrays and throws ForeignImportError
	 * @param $schema The local schema that gets the tables
	 */
	function __construct(callable $run, string $schema) {
		$this->run = $run;
		$this->schema = $schema;
	}

	/**
	 * The $run for a raw pgsql connection. Nothing it does reaches the
	 * application's error handler or the PHP log.
	 */
	static function pgRunner($conn): callable {
		return function (
			#[\SensitiveParameter]
			string $sql
		) use ($conn): array {
			global $lang;

			$rows = array();
			$failed = null;
			$answered = false;
			if (@pg_send_query($conn, $sql)) {
				// Up to the last result, or the next statement couldn't be sent
				while ($result = @pg_get_result($conn)) {
					$answered = true;
					if (in_array(pg_result_status($result), array(PGSQL_COMMAND_OK, PGSQL_TUPLES_OK), true)) {
						while ($row = pg_fetch_assoc($result)) $rows[] = $row;
					} elseif ($failed === null) {
						$failed = $result;
					}
				}
			}
			if ($answered && $failed === null) return $rows;

			// Only single fields: the complete message (pg_last_error(),
			// pg_result_error()) can quote the statement.
			$lines = array();
			$sqlstate = '';
			if ($failed !== null) {
				$sqlstate = (string) pg_result_error_field($failed, PGSQL_DIAG_SQLSTATE);
				// The context names the table being imported
				foreach (array(PGSQL_DIAG_MESSAGE_PRIMARY, PGSQL_DIAG_MESSAGE_DETAIL,
						PGSQL_DIAG_MESSAGE_HINT, PGSQL_DIAG_CONTEXT) as $field)
					$lines[] = (string) pg_result_error_field($failed, $field);
			}
			$message = implode("\n", array_filter($lines, 'strlen'));
			// No SQLSTATE: libpq noticed that the connection to the server is gone
			throw new ForeignImportError($message !== '' ? $message : $lang['strforeignnoreply'],
				$sqlstate === '' || strncmp($sqlstate, '08', 2) === 0 ? 'connection' : 'tables');
		};
	}

	/**
	 * Quotes a name. Without the pgsql extension, for the unit tests.
	 */
	static function ident(string $s): string {
		self::rejectNul($s);
		return '"' . str_replace('"', '""', $s) . '"';
	}

	/**
	 * Quotes a value so that standard_conforming_strings doesn't matter
	 */
	static function literal(
		#[\SensitiveParameter]
		string $s
	): string {
		self::rejectNul($s);
		$quoted = "'" . str_replace("'", "''", $s) . "'";
		// The space keeps the E apart from a word before it
		return strpos($s, '\\') === false ? $quoted : ' E' . str_replace('\\', '\\\\', $quoted);
	}

	/**
	 * The server would see the statement end at a NUL byte
	 */
	private static function rejectNul(
		#[\SensitiveParameter]
		string $s
	): void {
		global $lang;
		if (strpos($s, "\0") !== false) throw new ForeignImportError($lang['strforeignbadtext'], 'tables');
	}

	/**
	 * Removes the password from a text: as it is, as literal() writes it and
	 * in the other forms that PostgreSQL and libpq write a value in.
	 */
	static function redact(string $text,
		#[\SensitiveParameter]
		string $password
	): string {
		if ($password === '') return $text;

		// Quotes may be doubled or have backslashes before them, and
		// backslashes be repeated (in a literal, an array, a connection
		// string, or one of these inside another). A run of the same
		// character is one element of the pattern: this keeps it fast.
		$pattern = '';
		foreach (preg_split('/(\\\\+|\'+|"+)/', $password, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
			$n = strlen($part);
			if ($part[0] === '\\') $pattern .= '\\\\{' . $n . ',}';
			elseif ($part[0] === "'" || $part[0] === '"') $pattern .= '(?:\\\\*' . $part[0] . '){' . $n . ',}';
			else $pattern .= preg_quote($part, '/');
		}

		// A character that the database's encoding doesn't have is reported
		// as "byte sequence 0xe2 0x82 0xac"
		preg_match_all('/[\xc2-\xf4][\x80-\xbf]+/', $password, $characters);
		foreach (array_unique($characters[0]) as $character)
			$pattern .= '|0x' . implode(' 0x', str_split(bin2hex($character), 2));

		// Null when PCRE gives up, with a warning for some patterns: then
		// nothing of the text is safe to show
		return @preg_replace("/{$pattern}/", self::MASK, $text) ?? self::MASK;
	}

	/**
	 * Checks what the page posted for the connection step. The messages
	 * repeat nothing of it, so they need no redact().
	 * @param $post mode ('new' or 'existing'); for a new connection new_name,
	 *        host, port, dbname and sslmode, for an existing one server_name;
	 *        user and password
	 * @param $check What check() returned: it decides what has to be set up
	 * @return The connection for setupSql(), listTables() and create()
	 */
	static function connection(
		#[\SensitiveParameter]
		array $post,
		array $check
	): array {
		global $lang;

		$text = array();
		foreach (array('new_name', 'server_name', 'host', 'port', 'dbname', 'sslmode', 'user', 'password') as $name) {
			$text[$name] = isset($post[$name]) && is_string($post[$name]) ? $post[$name] : '';
			// Invalid UTF-8 would come back in an error message, byte by byte
			if (strpos($text[$name], "\0") !== false || !preg_match('//u', $text[$name]))
				throw new ForeignImportError($lang['strforeignbadtext'], 'connection');
		}
		// As in the vault's forms; redact() can't search for one of any length
		if (mb_strlen($text['password'], 'UTF-8') > 1000)
			throw new ForeignImportError($lang['strforeignlongpassword'], 'connection');

		if (($post['mode'] ?? '') === 'existing') {
			foreach ($check['servers'] as $server) {
				if ($server['name'] !== $text['server_name']) continue;
				$c = array('mode' => 'existing', 'server' => $server['name'], 'host' => '', 'port' => '',
					'dbname' => '', 'sslmode' => '', 'user' => '', 'password' => '',
					'add_mapping' => !$server['mapped'], 'add_extension' => false);
				if ($c['add_mapping']) {
					// Without a user, Postgres would log in as the account it runs under
					if ($text['user'] === '') throw new ForeignImportError($lang['strforeignneedsuser'], 'connection');
					$c['user'] = $text['user'];
					$c['password'] = $text['password'];
				}
				return $c;
			}
			throw new ForeignImportError($lang['strforeignunknownserver'], 'connection');
		}

		$error = '';
		if ($text['host'] === '') $error = 'strforeignneedshost';
		elseif ($text['port'] !== '' && (!preg_match('/^[0-9]{1,5}$/D', $text['port'])
				|| (int) $text['port'] < 1 || (int) $text['port'] > 65535)) $error = 'strforeignbadport';
		elseif (!Connection::validSslmode($text['sslmode'])) $error = 'strforeignbadsslmode';
		elseif ($text['dbname'] === '') $error = 'strforeignneedsdatabase';
		elseif ($text['user'] === '') $error = 'strforeignneedsuser';
		elseif ($text['new_name'] === '') $error = 'strforeignneedsname';
		// Postgres would cut it off
		elseif (strlen($text['new_name']) > 63) $error = 'strforeignlongname';
		if ($error !== '') throw new ForeignImportError($lang[$error], 'connection');

		return array('mode' => 'new', 'server' => $text['new_name'], 'host' => $text['host'], 'port' => $text['port'],
			'dbname' => $text['dbname'], 'sslmode' => $text['sslmode'],
			'user' => $text['user'], 'password' => $text['password'],
			'add_mapping' => true, 'add_extension' => !$check['extension_installed']);
	}

	/**
	 * What this role can do here, and the connections it could use. All
	 * errors belong to the connection step: nothing else has been chosen yet.
	 * @return An array of
	 *         'schema_exists'
	 *         'schema_ok': whether it may create tables in the schema
	 *         'new_ok': whether it may set up a new connection, and if not
	 *         'reason': 'unavailable' (no postgres_fdw on this server),
	 *             'extension' (it can't add the extension) or 'wrapper' (it
	 *             may not create foreign servers); otherwise ''
	 *         'detail': for 'extension', what PostgreSQL said about it
	 *         'extension_installed'
	 *         'servers': a list of 'name', 'location' and 'mapped' (whether
	 *             there is a login for this role)
	 */
	function check(): array {
		return self::connectionStep(function () {
			$detail = '';
			$installed = $this->has("SELECT 1 AS found FROM pg_catalog.pg_extension WHERE extname = 'postgres_fdw'");
			if ($installed)
				$reason = $this->mayUseWrapper() ? '' : 'wrapper';
			elseif (!$this->has("SELECT 1 AS found FROM pg_catalog.pg_available_extensions WHERE name = 'postgres_fdw'"))
				$reason = 'unavailable';
			else
				$reason = $this->tryExtension($detail);
			$schema = ($this->run)("SELECT pg_catalog.has_schema_privilege(oid, 'CREATE') AS ok
				FROM pg_catalog.pg_namespace WHERE nspname = " . self::literal($this->schema));

			return array(
				'schema_exists' => (bool) $schema,
				'schema_ok' => $schema && $schema[0]['ok'] === 't',
				'new_ok' => $reason === '',
				'reason' => $reason,
				'detail' => $detail,
				'extension_installed' => $installed,
				'servers' => $this->servers(),
			);
		});
	}

	/**
	 * Whether a new connection would work once the extension is added. Tried
	 * out, since on managed servers more roles than superusers can add it.
	 * @param $detail Gets the server's message when it can't be added. That
	 *        has more reasons than the role: a standby is read-only, say.
	 * @return A 'reason' as in check()
	 */
	private function tryExtension(string &$detail): string {
		($this->run)('BEGIN');
		try {
			($this->run)($this->extensionSql());
			return $this->mayUseWrapper() ? '' : 'wrapper';
		} catch (ForeignImportError $e) {
			$detail = $e->getMessage();
			return 'extension';
		} finally {
			($this->run)('ROLLBACK');
		}
	}

	/**
	 * What to tell a user when the extension could not be added
	 * @param $detail As from check(): the reason follows the text, which only
	 *        says so when there is one
	 */
	static function noExtension(string $detail): string {
		global $lang;

		$detail = trim($detail);
		return $detail === '' ? $lang['strforeignnoextensionplain'] : $lang['strforeignnoextension'] . "\n" . $detail;
	}

	private function mayUseWrapper(): bool {
		return $this->isTrue("SELECT pg_catalog.has_foreign_data_wrapper_privilege(oid, 'USAGE') AS ok
			FROM pg_catalog.pg_foreign_data_wrapper WHERE fdwname = 'postgres_fdw'");
	}

	/**
	 * The postgres_fdw servers this role may use, as in check()
	 */
	private function servers(): array {
		$rows = ($this->run)("SELECT s.srvname, o.option_name, o.option_value,
				EXISTS (SELECT 1 FROM pg_catalog.pg_user_mappings m WHERE m.srvid = s.oid
					AND (m.umuser = 0 OR m.usename = current_user)) AS mapped
			FROM pg_catalog.pg_foreign_server s
			JOIN pg_catalog.pg_foreign_data_wrapper w ON w.oid = s.srvfdw
			LEFT JOIN LATERAL pg_catalog.pg_options_to_table(s.srvoptions) o ON true
			WHERE w.fdwname = 'postgres_fdw' AND pg_catalog.has_server_privilege(s.oid, 'USAGE')
			ORDER BY s.srvname");
		$options = array();
		$mapped = array();
		foreach ($rows as $row) {
			$name = $row['srvname'];
			$mapped[$name] = $row['mapped'] === 't';
			if ($row['option_name'] !== null) $options[$name][$row['option_name']] = $row['option_value'];
		}
		$servers = array();
		foreach ($mapped as $name => $is_mapped) {
			$servers[] = array(
				'name' => (string) $name,	// PHP makes the key "7" a number
				'location' => ForeignSource::location($options[$name] ?? array()),
				'mapped' => $is_mapped,
			);
		}
		return $servers;
	}

	/**
	 * The statements that set up a connection, none if it is ready to use
	 * @param $c What connection() returned
	 * @param $mask Whether to write ******** for the password, to show them
	 */
	function setupSql(
		#[\SensitiveParameter]
		array $c,
		bool $mask
	): array {
		$sql = array();
		if ($c['add_extension']) $sql[] = $this->extensionSql();

		if ($c['mode'] === 'new') {
			$options = 'host ' . self::literal($c['host']);
			if ($c['port'] !== '') $options .= ', port ' . self::literal($c['port']);
			$options .= ', dbname ' . self::literal($c['dbname']);
			if (Connection::sslmodeForLibpq($c['sslmode']) !== null)
				$options .= ', sslmode ' . self::literal($c['sslmode']);
			$sql[] = 'CREATE SERVER ' . self::ident($c['server'])
				. " FOREIGN DATA WRAPPER postgres_fdw OPTIONS ({$options}, connect_timeout '10')";
		}

		if ($c['add_mapping']) {
			$options = 'user ' . self::literal($c['user']);
			if ($c['password'] !== '')
				$options .= ', password ' . self::literal($mask ? self::MASK : $c['password']);
			$sql[] = 'CREATE USER MAPPING FOR CURRENT_USER SERVER ' . self::ident($c['server']) . " OPTIONS ({$options})";
		}
		return $sql;
	}

	/**
	 * Without a schema, the extension would land in the one being browsed
	 */
	private function extensionSql(): string {
		return 'CREATE EXTENSION postgres_fdw'
			. ($this->has("SELECT 1 AS found FROM pg_catalog.pg_namespace WHERE nspname = 'public'") ? ' SCHEMA public' : '');
	}

	/**
	 * The statement that creates the foreign tables
	 * @param $names The remote tables, at least one
	 */
	function importSql(
		#[\SensitiveParameter]
		array $c,
		string $remoteSchema, array $names
	): string {
		return 'IMPORT FOREIGN SCHEMA ' . self::ident($remoteSchema)
			. ' LIMIT TO (' . implode(', ', array_map(array(self::class, 'ident'), $names)) . ')'
			. ' FROM SERVER ' . self::ident($c['server']) . ' INTO ' . self::ident($this->schema);
	}

	/**
	 * What there is to import, read over the connection itself. Leaves
	 * nothing behind. All errors belong to the connection step: there are no
	 * tables to choose from yet.
	 * @return An array of remote schema => list of 'name', 'kind' ('table',
	 *         'view' or 'matview') and 'taken' (whether the local schema has
	 *         something of that name)
	 */
	function listTables(
		#[\SensitiveParameter]
		array $c
	): array {
		return self::connectionStep(function () use ($c) {
			return $this->transaction($c, 'ROLLBACK', function () use ($c) {
				foreach ($this->setupSql($c, false) as $sql) ($this->run)($sql);

				$taken = array();
				foreach (($this->run)('SELECT c.relname FROM pg_catalog.pg_class c WHERE ' . $this->inSchema()) as $row)
					$taken[$row['relname']] = true;

				$list = array();
				$add = function (string $schema, string $name, string $kind) use (&$list, $taken) {
					if ($schema === 'information_schema' || strncmp($schema, 'pg_', 3) === 0) return;
					$list[$schema][] = array('name' => $name, 'kind' => $kind, 'taken' => isset($taken[$name]));
				};
				$rows = $this->readRemote($c, 'information_schema', 'tables', array('table_schema', 'table_name', 'table_type'));
				foreach ($rows as $row)
					$add($row['table_schema'], $row['table_name'], $row['table_type'] === 'VIEW' ? 'view' : 'table');
				// Not in the information schema. The role may not be allowed
				// to read them; create() finds out.
				foreach ($this->readRemote($c, 'pg_catalog', 'pg_matviews', array('schemaname', 'matviewname')) as $row)
					$add($row['schemaname'], $row['matviewname'], 'matview');
				return $list;
			});
		});
	}

	/**
	 * Reads columns of a remote catalog view through a foreign table, which
	 * the caller's transaction has to undo
	 */
	private function readRemote(
		#[\SensitiveParameter]
		array $c,
		string $schema, string $view, array $columns
	): array {
		$table = self::ident($this->schema) . '.' . self::ident('ppa_import_' . bin2hex(random_bytes(6)));
		($this->run)("CREATE FOREIGN TABLE {$table} (" . implode(' text, ', $columns) . ' text) SERVER '
			. self::ident($c['server']) . ' OPTIONS (schema_name ' . self::literal($schema)
			. ', table_name ' . self::literal($view) . ')');
		return ($this->run)('SELECT ' . implode(', ', $columns) . " FROM {$table}");
	}

	/**
	 * The names in a list of tables to import, each once. The list comes
	 * from the browser, so anything else than that list is refused.
	 * @param $tables As for create()
	 */
	static function tableNames(array $tables): array {
		global $lang;

		if (!$tables) throw new ForeignImportError($lang['strforeignnotables'], 'tables');
		foreach ($tables as $table) {
			if (!is_array($table) || !is_string($table['name'] ?? null) || $table['name'] === ''
				|| !in_array($table['kind'] ?? null, array('table', 'view', 'matview'), true))
				throw new ForeignImportError($lang['strforeignbadtables'], 'tables');
		}
		return array_values(array_unique(array_column($tables, 'name'), SORT_STRING));
	}

	/**
	 * Sets up the connection if necessary and creates the foreign tables:
	 * all of it or, with an error, nothing
	 * @param $tables A list of 'name' and 'kind', as listTables() has them
	 * @return How many were created
	 */
	function create(
		#[\SensitiveParameter]
		array $c,
		string $remoteSchema, array $tables
	): int {
		$names = self::tableNames($tables);
		return $this->transaction($c, 'COMMIT', function () use ($c, $remoteSchema, $tables, $names) {
			global $lang;

			self::connectionStep(function () use ($c) {
				foreach ($this->setupSql($c, false) as $sql) ($this->run)($sql);
			});

			$before = $this->foreignTables();
			($this->run)($this->importSql($c, $remoteSchema, $names));

			// The import says nothing about a table it left out. One that was
			// there before it isn't the one asked for.
			$missing = array_diff($names, array_diff($this->foreignTables(), $before));
			if ($missing)
				throw new ForeignImportError(sprintf($lang['strforeignnotimported'], '"' . implode('", "', $missing) . '"'), 'tables');

			// Every materialized view gets listed, readable or not
			foreach ($tables as $table) {
				if ($table['kind'] !== 'matview') continue;
				try {
					($this->run)('SELECT 1 FROM ' . self::ident($this->schema) . '.' . self::ident($table['name']) . ' LIMIT 1');
				} catch (ForeignImportError $e) {
					throw new ForeignImportError(sprintf($lang['strforeignunreadable'], $table['name'], $e->getMessage()), $e->step);
				}
			}
			return count($names);
		});
	}

	/**
	 * Names of the foreign tables in the local schema
	 */
	private function foreignTables(): array {
		return array_column(($this->run)("SELECT c.relname FROM pg_catalog.pg_class c
			WHERE c.relkind = 'f' AND " . $this->inSchema()), 'relname');
	}

	private function inSchema(): string {
		return 'c.relnamespace = (SELECT oid FROM pg_catalog.pg_namespace WHERE nspname = ' . self::literal($this->schema) . ')';
	}

	/**
	 * Runs $work in a transaction that ends with $end, or with ROLLBACK when
	 * anything is thrown. Every error leaves here as a new
	 * ForeignImportError without the password.
	 */
	private function transaction(
		#[\SensitiveParameter]
		array $c,
		string $end, callable $work
	) {
		try {
			($this->run)('BEGIN');
			$result = $work();
			($this->run)($end);
			return $result;
		} catch (Throwable $e) {
			try {
				($this->run)('ROLLBACK');
			} catch (Throwable $ignored) {
				// The connection is gone, and the server rolls back by itself
			}
			$e = self::known($e, 'tables');
			throw new ForeignImportError(self::redact($e->getMessage(), $c['password']), $e->step);
		}
	}

	/**
	 * Runs $work; its errors belong to the connection step
	 */
	private static function connectionStep(callable $work) {
		try {
			return $work();
		} catch (Throwable $e) {
			$e = self::known($e, 'connection');
			$e->step = 'connection';
			throw $e;
		}
	}

	/**
	 * An error to show to the user: a ForeignImportError as it is. The
	 * message of any other can hold internal text and even a statement, so it
	 * is replaced, and only the place goes to the log.
	 * @param $step The step to give such an error
	 */
	static function known(Throwable $e, string $step): ForeignImportError {
		global $lang;

		if ($e instanceof ForeignImportError) return $e;
		error_log('phpPgAdmin: foreign table import failed: ' . get_class($e) . ' in ' . $e->getFile() . ':' . $e->getLine());
		return new ForeignImportError($lang['strforeignfailed'], $step);
	}

	private function has(string $sql): bool {
		return count(($this->run)($sql)) > 0;
	}

	/** Whether the "ok" of the only row is true */
	private function isTrue(string $sql): bool {
		$rows = ($this->run)($sql);
		return $rows && $rows[0]['ok'] === 't';
	}
}
