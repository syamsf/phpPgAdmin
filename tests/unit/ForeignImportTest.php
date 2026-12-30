<?php

// The engine of the "Import foreign tables" page, with a runner that only
// records what it is given.

require_once './lang/english.php';
require_once './classes/ForeignImport.php';

/** A valid new connection, as ForeignImport::connection() returns it. */
function foreign_c(array $over = []): array {
	return array_merge(['mode' => 'new', 'server' => 'crm', 'host' => '10.0.0.5', 'port' => '5432',
		'dbname' => 'crm_db', 'sslmode' => 'require', 'user' => 'reader', 'password' => "s3cret'\\x",
		'add_mapping' => true, 'add_extension' => false], $over);
}

/** What the page posts for foreign_c(). */
function foreign_post(array $over = []): array {
	return array_merge(['mode' => 'new', 'new_name' => 'crm', 'host' => '10.0.0.5', 'port' => '5432',
		'dbname' => 'crm_db', 'sslmode' => 'require', 'user' => 'reader', 'password' => "s3cret'\\x"], $over);
}

/** What check() returns for a role that may do everything. */
function foreign_check(array $over = []): array {
	return array_merge(['schema_ok' => true, 'new_ok' => true, 'reason' => '', 'detail' => '', 'extension_installed' => true,
		'servers' => [['name' => 'mine', 'location' => '', 'mapped' => true],
			['name' => 'theirs', 'location' => '', 'mapped' => false]]], $over);
}

/**
 * A runner that adds each statement to $log. $answers is a list of
 * [pattern, rows or an exception or a function returning rows]; the first
 * match counts and everything else has no rows.
 */
function foreign_runner(array &$log, array $answers = []): callable {
	return function (string $sql) use (&$log, $answers): array {
		$log[] = $sql;
		foreach ($answers as $a) {
			if (!preg_match($a[0], $sql)) continue;
			if ($a[1] instanceof Throwable) throw $a[1];
			return $a[1] instanceof Closure ? $a[1]() : $a[1];
		}
		return [];
	};
}

/** The ForeignImportError that $fn throws. */
function foreign_error(callable $fn): ForeignImportError {
	try {
		$fn();
	} catch (ForeignImportError $e) {
		return $e;
	}
	throw new UnitFailure('expected ForeignImportError, nothing thrown');
}

/** Foreign tables of the target schema: none before the import, $names after it. */
function foreign_created(array &$log, array $names): array {
	return ["/relkind = 'f'/", function () use (&$log, $names) {
		if (!preg_grep('/^IMPORT/', $log)) return [];
		return array_map(function ($n) { return ['relname' => $n]; }, $names);
	}];
}

function test_literal_escapes_backslash() {
	assert_same("'it''s'", ForeignImport::literal("it's"));
	assert_same(" E'a\\\\b''c'", ForeignImport::literal("a\\b'c"));
	assert_same('"Order ""x"""', ForeignImport::ident('Order "x"'));
}

function test_quoting_rejects_nul() {
	foreach (['ident', 'literal'] as $fn) {
		$e = foreign_error(function () use ($fn) { ForeignImport::$fn("abc\0def"); });
		assert_same(false, strpos($e->getMessage(), 'abc'), $fn);
	}
}

function test_import_sql_quotes_names() {
	$i = new ForeignImport(function ($sql) { return []; }, 'My "s"');
	assert_same('IMPORT FOREIGN SCHEMA "Odd ""S""" LIMIT TO ("Order ""x""", "b") FROM SERVER "crm" INTO "My ""s"""',
		$i->importSql(foreign_c(), 'Odd "S"', ['Order "x"', 'b']));
}

function test_setup_sql() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log), 's');
	$mapping = "CREATE USER MAPPING FOR CURRENT_USER SERVER \"crm\" OPTIONS (user 'reader', password  E's3cret''\\\\x')";
	assert_same([
		"CREATE SERVER \"crm\" FOREIGN DATA WRAPPER postgres_fdw OPTIONS (host '10.0.0.5', port '5432', dbname 'crm_db', sslmode 'require', connect_timeout '10')",
		$mapping,
	], $i->setupSql(foreign_c(), false));

	assert_same([$mapping], $i->setupSql(foreign_c(['mode' => 'existing']), false));
	assert_same([], $i->setupSql(foreign_c(['mode' => 'existing', 'add_mapping' => false]), false));

	foreach (['', 'unspecified'] as $none) {
		assert_same([
			"CREATE SERVER \"crm\" FOREIGN DATA WRAPPER postgres_fdw OPTIONS (host '10.0.0.5', dbname 'crm_db', connect_timeout '10')",
			"CREATE USER MAPPING FOR CURRENT_USER SERVER \"crm\" OPTIONS (user 'reader')",
		], $i->setupSql(foreign_c(['port' => '', 'sslmode' => $none, 'password' => '']), false));
	}
	assert_same([], $log, 'nothing is run for these');
}

function test_setup_sql_extension() {
	$log = [];
	$c = foreign_c(['add_extension' => true]);
	$i = new ForeignImport(foreign_runner($log, [["/nspname = 'public'/", [['found' => '1']]]]), 's');
	$sql = $i->setupSql($c, false);
	assert_same('CREATE EXTENSION postgres_fdw SCHEMA public', $sql[0]);
	assert_same(3, count($sql));

	$i = new ForeignImport(foreign_runner($log), 's');
	assert_same('CREATE EXTENSION postgres_fdw', $i->setupSql($c, false)[0], 'no schema public');
}

function test_setup_sql_masked() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log), 's');
	$sql = implode("\n", $i->setupSql(foreign_c(), true));
	assert_true(strpos($sql, "password '********'") !== false, $sql);
	assert_same(false, strpos($sql, 's3cret'));
	$sql = implode("\n", $i->setupSql(foreign_c(['password' => '']), true));
	assert_same(false, strpos($sql, 'password'), 'none is sent, so none is shown');
}

function test_redact() {
	$pw = "s3cret'\\x";
	assert_same('raw ******** end', ForeignImport::redact("raw $pw end", $pw));
	assert_same("sql  E'********' end", ForeignImport::redact('sql ' . ForeignImport::literal($pw) . ' end', $pw));
	assert_same("sql '********' end", ForeignImport::redact("sql 'it''s me' end", "it's me"));
	assert_same('text', ForeignImport::redact('text', ''));
	assert_same('a.c and ********', ForeignImport::redact('a.c and a+c', 'a+c'), 'not a pattern');
}

// The other forms PostgreSQL and libpq write a value in
function test_redact_postgres_forms() {
	$pw = 'x\\y"z\'w';
	$forms = [
		'an array' => ['{"password=x\\\\y\\"z\'w"}', '{"password=********"}'],
		'an array in a literal' => [' E\'{"password=x\\\\\\\\y\\\\"z\'\'w"}\'', ' E\'{"password=********"}\''],
		'a connection string' => ["password='x\\\\y\"z\\'w'", "password='********'"],
		'a plain literal' => ["'x\\y\"z''w'", "'********'"],
		'a quoted name' => ['"x\\y""z\'w"', '"********"'],
	];
	foreach ($forms as $name => $form)
		assert_same($form[1], ForeignImport::redact($form[0], $pw), $name);
}

// A character that the database's encoding lacks is reported as its bytes
function test_redact_bytes() {
	assert_same('character with byte sequence ******** in encoding "UTF8"',
		ForeignImport::redact('character with byte sequence 0xe2 0x82 0xac in encoding "UTF8"', "a\u{20ac}b"));
}

// Long runs must neither get through nor take forever
function test_redact_long_runs() {
	foreach (["'", '\\', '"', "\\'"] as $run) {
		$pw = str_repeat($run, 200) . 'k';
		assert_same(false, strpos(ForeignImport::redact('p ' . ForeignImport::literal($pw), $pw), 'k'));
		ForeignImport::redact(str_repeat($run, 5000), $pw);
	}
}

function test_connection() {
	assert_same(foreign_c(), ForeignImport::connection(foreign_post(), foreign_check()));
	$c = ForeignImport::connection(foreign_post(['port' => '', 'sslmode' => '', 'password' => '']), foreign_check());
	assert_same('', $c['port'] . $c['sslmode'] . $c['password']);
	assert_same(63, strlen(ForeignImport::connection(foreign_post(['new_name' => str_repeat('a', 63)]), foreign_check())['server']));
}

function test_connection_existing() {
	$c = ForeignImport::connection(foreign_post(['mode' => 'existing', 'server_name' => 'mine']), foreign_check());
	assert_same(['existing', 'mine', false, false], [$c['mode'], $c['server'], $c['add_mapping'], $c['add_extension']]);

	$c = ForeignImport::connection(['mode' => 'existing', 'server_name' => 'theirs', 'user' => 'u', 'password' => 'p'], foreign_check());
	assert_same(['theirs', true, 'u', 'p'], [$c['server'], $c['add_mapping'], $c['user'], $c['password']]);
}

function test_connection_validation() {
	$bad = [
		['host' => ''], ['dbname' => ''], ['user' => ''], ['new_name' => ''], ['host' => ['x']],
		['port' => '0'], ['port' => '70000'], ['port' => 'x'], ['port' => "5432\n"],
		['sslmode' => 'bogus'], ['new_name' => str_repeat('a', 64)],
		['mode' => 'existing', 'server_name' => 'nope'], ['mode' => 'existing'],
		['mode' => 'existing', 'server_name' => 'theirs', 'user' => ''],
		['password' => "s3cret\0"], ['password' => "s3cret\xff"], ['host' => "a\0b"],
	];
	foreach ($bad as $n => $over) {
		$e = foreign_error(function () use ($over) {
			ForeignImport::connection(foreign_post($over), foreign_check());
		});
		assert_same('connection', $e->step, "case $n");
		assert_true($e->getMessage() !== '', "case $n has no message");
		assert_same(false, strpos($e->getMessage(), 's3cret'), "case $n: the password is in the message");
	}
}

function test_connection_ignores_posted_flags() {
	$post = foreign_post(['add_mapping' => '0', 'add_extension' => '1']);
	$c = ForeignImport::connection($post, foreign_check());
	assert_same([true, false], [$c['add_mapping'], $c['add_extension']]);
	$c = ForeignImport::connection($post, foreign_check(['extension_installed' => false]));
	assert_same([true, true], [$c['add_mapping'], $c['add_extension']]);
	$c = ForeignImport::connection(['mode' => 'existing', 'server_name' => 'mine', 'add_mapping' => '1'], foreign_check());
	assert_same(false, $c['add_mapping']);
}

function test_check() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [
		['/has_schema_privilege/', [['ok' => 't']]],
		['/pg_extension/', [['found' => '1']]],
		['/has_foreign_data_wrapper_privilege/', [['ok' => 't']]],
		['/pg_foreign_server/', [
			['srvname' => '7', 'mapped' => 'f', 'option_name' => null, 'option_value' => null],
			['srvname' => 'crm', 'mapped' => 't', 'option_name' => 'host', 'option_value' => 'db'],
			['srvname' => 'crm', 'mapped' => 't', 'option_name' => 'dbname', 'option_value' => 'd'],
		]],
	]), 's');
	assert_same(['schema_exists' => true, 'schema_ok' => true, 'new_ok' => true, 'reason' => '', 'detail' => '', 'extension_installed' => true, 'servers' => [
		['name' => '7', 'location' => '', 'mapped' => false],
		['name' => 'crm', 'location' => 'd @ db', 'mapped' => true],
	]], $i->check());
	assert_same([], preg_grep('/^(BEGIN|CREATE)/', $log), 'nothing to try out');
}

function test_check_reasons() {
	$available = ['/pg_available_extensions/', [['found' => '1']]];
	$installed = ['/pg_extension/', [['found' => '1']]];
	$denied = ['/^CREATE EXTENSION/', new ForeignImportError('cannot execute it on a standby', 'tables')];
	$usage = function (string $ok) { return ['/has_foreign_data_wrapper_privilege/', [['ok' => $ok]]]; };
	$cases = [
		// reason, new_ok, whether it was tried out, what the server says
		['unavailable', false, false, []],
		['extension', false, true, [$available, $denied]],
		['wrapper', false, true, [$available, $usage('f')]],
		['', true, true, [$available, $usage('t')]],
		['wrapper', false, false, [$installed, $usage('f')]],
	];
	foreach ($cases as $n => $case) {
		$log = [];
		$i = new ForeignImport(foreign_runner($log, $case[3]), 's');
		$got = $i->check();
		assert_same([$case[0], $case[1]], [$got['reason'], $got['new_ok']], "case $n");
		// Being refused has more reasons than the role
		assert_same($case[0] === 'extension' ? 'cannot execute it on a standby' : '', $got['detail'], "case $n");
		assert_same($case[2] ? ['BEGIN', 'CREATE EXTENSION postgres_fdw', 'ROLLBACK'] : [],
			array_values(preg_grep('/^(BEGIN|COMMIT|ROLLBACK|CREATE)/', $log)), "case $n");
	}
}

function test_no_extension_promises_a_reason_only_if_there_is_one() {
	$text = ForeignImport::noExtension('cannot execute it on a standby');
	assert_true(strpos($text, 'the reason is below') !== false, $text);
	assert_same("\ncannot execute it on a standby", substr($text, -31), $text);
	foreach (['', " \n"] as $none) {
		$text = ForeignImport::noExtension($none);
		assert_same(false, strpos($text, 'reason'), $text);
		assert_same($text, trim($text));
		assert_true(strpos($text, 'CREATE EXTENSION postgres_fdw; GRANT USAGE') !== false, $text);
	}
}

function test_check_schema() {
	foreach ([[[], false, false], [[['ok' => 'f']], true, false], [[['ok' => 't']], true, true]] as $n => $case) {
		$log = [];
		$got = (new ForeignImport(foreign_runner($log, [['/has_schema_privilege/', $case[0]]]), 's'))->check();
		assert_same([$case[1], $case[2]], [$got['schema_exists'], $got['schema_ok']], "case $n");
	}
}

function test_check_errors_belong_to_the_connection() {
	// There is no list of tables yet that they could be about
	foreach (['/pg_extension/', '/has_schema_privilege/', '/pg_foreign_server/'] as $at) {
		$log = [];
		$i = new ForeignImport(foreign_runner($log, [[$at, new ForeignImportError('no', 'tables')]]), 's');
		$e = foreign_error(function () use ($i) { $i->check(); });
		assert_same(['connection', 'no'], [$e->step, $e->getMessage()], $at);
	}
}

function test_list_tables() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [
		['/pg_class/', [['relname' => 'b'], ['relname' => '12']]],
		['/^SELECT table_schema/', [
			['table_schema' => 'public', 'table_name' => 'a', 'table_type' => 'BASE TABLE'],
			['table_schema' => 'public', 'table_name' => 'b', 'table_type' => 'VIEW'],
			['table_schema' => 'pg_catalog', 'table_name' => 'pg_class', 'table_type' => 'BASE TABLE'],
			['table_schema' => 'information_schema', 'table_name' => 'tables', 'table_type' => 'VIEW'],
			['table_schema' => 'pgx', 'table_name' => 'f', 'table_type' => 'FOREIGN'],
		]],
		['/^SELECT schemaname/', [
			['schemaname' => 'public', 'matviewname' => '12'],
			['schemaname' => 'pg_toast', 'matviewname' => 'x'],
		]],
	]), 'My "s"');
	assert_same([
		'public' => [
			['name' => 'a', 'kind' => 'table', 'taken' => false],
			['name' => 'b', 'kind' => 'view', 'taken' => true],
			['name' => '12', 'kind' => 'matview', 'taken' => true],
		],
		'pgx' => [['name' => 'f', 'kind' => 'table', 'taken' => false]],
	], $i->listTables(foreign_c()));
	assert_same('BEGIN', $log[0]);
	assert_same('ROLLBACK', end($log));
	assert_same([], preg_grep('/^COMMIT/', $log));
	assert_same(2, count(preg_grep('/^CREATE FOREIGN TABLE "My ""s"""\."ppa_import_[0-9a-f]{12}" /', $log)));
}

function test_list_always_rolls_back() {
	$pw = foreign_c()['password'];
	foreach (['/^SELECT/', '/^SELECT table_schema/', '/^SELECT schemaname/', '/^CREATE SERVER/', '/^CREATE FOREIGN/'] as $at) {
		$log = [];
		$i = new ForeignImport(foreign_runner($log, [[$at, new ForeignImportError("bad $pw", 'tables')]]), 's');
		$e = foreign_error(function () use ($i) { $i->listTables(foreign_c()); });
		assert_same('connection', $e->step, $at);
		assert_same('bad ********', $e->getMessage(), $at);
		assert_same(null, $e->getPrevious(), 'the unmasked error is kept');
		assert_same('ROLLBACK', end($log), $at);
		assert_same([], preg_grep('/^COMMIT/', $log), $at);
	}
}

function test_create() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [foreign_created($log, ['a', 'm', '12'])]), 's');
	assert_same(3, $i->create(foreign_c(), 'public', [['name' => 'a', 'kind' => 'table'],
		['name' => 'm', 'kind' => 'matview'], ['name' => '12', 'kind' => 'view'], ['name' => 'a', 'kind' => 'table']]));
	assert_same('BEGIN', $log[0]);
	assert_same('COMMIT', end($log));
	assert_same(['IMPORT FOREIGN SCHEMA "public" LIMIT TO ("a", "m", "12") FROM SERVER "crm" INTO "s"'],
		array_values(preg_grep('/^IMPORT/', $log)));
	assert_same(['SELECT 1 FROM "s"."m" LIMIT 1'], array_values(preg_grep('/LIMIT 1$/', $log)), 'only matviews are read');
}

function test_create_rolls_back_when_a_table_is_missing() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [foreign_created($log, ['one'])]), 's');
	$e = foreign_error(function () use ($i) {
		$i->create(foreign_c(), 'public', [['name' => 'one', 'kind' => 'table'], ['name' => 'other', 'kind' => 'table']]);
	});
	assert_same('tables', $e->step);
	assert_true(strpos($e->getMessage(), '"other"') !== false, $e->getMessage());
	assert_same(false, strpos($e->getMessage(), '"one"'));
	assert_same('ROLLBACK', end($log));
	assert_same([], preg_grep('/^COMMIT/', $log));
}

// Skipped by the import, while a foreign table of that name was there before
function test_create_does_not_count_older_foreign_tables() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [["/relkind = 'f'/", [['relname' => 'parts_1']]]]), 's');
	$e = foreign_error(function () use ($i) {
		$i->create(foreign_c(), 'public', [['name' => 'parts_1', 'kind' => 'table']]);
	});
	assert_true(strpos($e->getMessage(), 'parts_1') !== false, $e->getMessage());
	assert_same('ROLLBACK', end($log));
}

function test_create_unreadable_matview() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [foreign_created($log, ['m']),
		['/LIMIT 1$/', new ForeignImportError('denied', 'tables')]]), 's');
	$e = foreign_error(function () use ($i) {
		$i->create(foreign_c(), 'public', [['name' => 'm', 'kind' => 'matview']]);
	});
	assert_same('tables', $e->step);
	assert_true(strpos($e->getMessage(), '"m"') !== false, $e->getMessage());
	assert_true(strpos($e->getMessage(), 'denied') !== false, $e->getMessage());
	assert_same('ROLLBACK', end($log));
}

function test_create_error_steps() {
	$pw = foreign_c()['password'];
	$text = 'failed: ' . ForeignImport::literal($pw) . " or $pw";
	$cases = [
		// where it fails, the runner's step, the step reported
		['/^CREATE USER MAPPING/', 'tables', 'connection'],
		['/^IMPORT/', 'tables', 'tables'],
		['/^IMPORT/', 'connection', 'connection'],
		['/^COMMIT/', 'tables', 'tables'],
	];
	foreach ($cases as $case) {
		$log = [];
		$i = new ForeignImport(foreign_runner($log, [[$case[0], new ForeignImportError($text, $case[1])],
			foreign_created($log, ['a'])]), 's');
		$e = foreign_error(function () use ($i) {
			$i->create(foreign_c(), 'public', [['name' => 'a', 'kind' => 'table']]);
		});
		assert_same($case[2], $e->step, $case[0]);
		assert_same("failed:  E'********' or ********", $e->getMessage(), $case[0]);
		assert_same(null, $e->getPrevious(), 'the unmasked error is kept');
		assert_same('ROLLBACK', end($log), $case[0]);
	}
}

function test_create_keeps_the_error_when_rollback_fails() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log, [['/^IMPORT/', new ForeignImportError('first', 'connection')],
		['/^ROLLBACK/', new ForeignImportError('second', 'connection')]]), 's');
	$e = foreign_error(function () use ($i) {
		$i->create(foreign_c(), 'public', [['name' => 'a', 'kind' => 'table']]);
	});
	assert_same('first', $e->getMessage());
}

function test_create_needs_tables() {
	$log = [];
	$i = new ForeignImport(foreign_runner($log), 's');
	$e = foreign_error(function () use ($i) { $i->create(foreign_c(), 'public', []); });
	assert_same('tables', $e->step);
	assert_same([], $log);
}

/** What $fn writes to the PHP log. */
function foreign_log(callable $fn): string {
	$file = unit_tmp() . '/log';
	$old = [];
	foreach (['error_log' => $file, 'log_errors' => '1', 'display_errors' => '0'] as $name => $value)
		$old[$name] = (string) ini_set($name, $value);
	try {
		$fn();
	} finally {
		foreach ($old as $name => $value) ini_set($name, $value);
	}
	return is_file($file) ? (string) file_get_contents($file) : '';
}

function test_connection_limits_the_password() {
	$post = foreign_post(['password' => str_repeat("\u{20ac}", 1000)]);
	assert_same($post['password'], ForeignImport::connection($post, foreign_check())['password']);
	foreach ([[], ['mode' => 'existing', 'server_name' => 'theirs']] as $over) {
		$e = foreign_error(function () use ($over) {
			ForeignImport::connection(foreign_post($over + ['password' => str_repeat('a', 1001)]), foreign_check());
		});
		assert_same('connection', $e->step);
		assert_true(strpos($e->getMessage(), '1000') !== false, $e->getMessage());
	}
}

// PCRE refuses these patterns with a PHP warning, which would be logged
function test_redact_is_quiet_when_pcre_fails() {
	foreach ([str_repeat('a', 100000), str_repeat("'", 70000)] as $n => $pw) {
		$log = foreign_log(function () use ($pw, $n) {
			assert_same('********', ForeignImport::redact('some text', $pw), "case $n");
		});
		assert_same('', $log, "case $n");
	}
}

function test_create_rejects_bad_tables() {
	$ok = ['name' => 'a', 'kind' => 'table'];
	$bad = [
		[], ['a'], [$ok, 'b'], [['kind' => 'table']], [['name' => '', 'kind' => 'table']],
		[['name' => ['x'], 'kind' => 'table']], [['name' => 1, 'kind' => 'table']],
		[['name' => 'a']], [['name' => 'a', 'kind' => 'index']], [['name' => 'a', 'kind' => ['table']]],
		[$ok, ['name' => 'b', 'kind' => true]],
	];
	foreach ($bad as $n => $tables) {
		$log = [];
		$i = new ForeignImport(foreign_runner($log), 's');
		$e = foreign_error(function () use ($i, $tables) { $i->create(foreign_c(), 'public', $tables); });
		assert_same('tables', $e->step, "case $n");
		assert_true($e->getMessage() !== '', "case $n has no message");
		assert_same([], $log, "case $n ran something");
	}
}

// Its own message can hold internal text, such as file paths
function test_other_errors_are_not_shown() {
	global $lang;
	$internal = new RuntimeException('internal /var/www ' . foreign_c()['password']);
	$cases = [
		// what is called, where it fails, the step reported
		['listTables', '/^BEGIN/', 'connection'],
		['listTables', '/^CREATE SERVER/', 'connection'],
		['listTables', '/^ROLLBACK/', 'connection'],
		['create', '/^CREATE SERVER/', 'connection'],
		['create', '/^IMPORT/', 'tables'],
	];
	foreach ($cases as $n => $case) {
		$error = null;
		$log = foreign_log(function () use ($case, $internal, &$error) {
			$ran = [];
			$i = new ForeignImport(foreign_runner($ran, [[$case[1], $internal]]), 's');
			$error = foreign_error(function () use ($i, $case) {
				if ($case[0] === 'create') $i->create(foreign_c(), 'public', [['name' => 'a', 'kind' => 'table']]);
				else $i->listTables(foreign_c());
			});
		});
		assert_same($case[2], $error->step, "case $n");
		assert_same($lang['strforeignfailed'], $error->getMessage(), "case $n");
		assert_same(null, $error->getPrevious(), "case $n");
		assert_true(strpos($log, 'RuntimeException') !== false && strpos($log, basename(__FILE__) . ':') !== false,
			"case $n is not logged: $log");
		assert_same(false, strpos($log, 'internal'), "case $n: its message is in the log");
	}
}

function test_password_parameters_are_sensitive() {
	if (PHP_VERSION_ID < 80200) return;	// has no such attribute
	$expected = ['literal' => ['s'], 'rejectNul' => ['s'], 'redact' => ['password'], 'connection' => ['post'],
		'setupSql' => ['c'], 'importSql' => ['c'], 'listTables' => ['c'], 'readRemote' => ['c'],
		'create' => ['c'], 'transaction' => ['c']];
	$got = [];
	foreach ((new ReflectionClass('ForeignImport'))->getMethods() as $method) {
		foreach ($method->getParameters() as $p)
			if ($p->getAttributes('SensitiveParameter')) $got[$method->getName()][] = $p->getName();
	}
	ksort($expected);
	ksort($got);
	assert_same($expected, $got);
	$run = new ReflectionFunction(ForeignImport::pgRunner(null));
	assert_same(1, count($run->getParameters()[0]->getAttributes('SensitiveParameter')), 'the statements hold it too');
}
