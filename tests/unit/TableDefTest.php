<?php

// getTableDefPrefix(): the CREATE TABLE part of a table's structure export
// (dataexport.php, when pg_dump isn't set up). The catalog lookups are
// stubbed; the ACL parsing and the SQL it writes are the real ones.

require_once('./classes/database/Postgres.php');

class TableDefRows {
	public $fields;
	public $EOF;
	private $rows;
	private $i = 0;

	function __construct(array $rows) {
		$this->rows = $rows;
		$this->moveFirst();
	}

	function recordCount() { return count($this->rows); }

	function moveFirst() {
		$this->i = 0;
		$this->sync();
	}

	function moveNext() {
		$this->i++;
		$this->sync();
	}

	private function sync() {
		$this->EOF = $this->i >= count($this->rows);
		$this->fields = $this->EOF ? false : $this->rows[$this->i];
	}
}

class TableDefDriver extends Postgres {
	public $acl;
	public $stattarget;
	public $atts;
	public $rolledBack = false;

	function __construct($acl, $stattarget = null) {
		$conn = null;
		parent::__construct($conn);
		$this->_schema = 'member';
		$this->acl = $acl;
		$this->stattarget = $stattarget;
	}

	function clean(&$str) {
		if ($str === null) return null;
		$str = str_replace("'", "''", $str);
		return $str;
	}

	function getTable($table) {
		return new TableDefRows([[
			'relname' => 'users', 'nspname' => 'member', 'relowner' => 'owner_r', 'relcomment' => null,
		]]);
	}

	function getTableAttributes($table, $field = '') {
		if (isset($this->atts)) return new TableDefRows($this->atts);
		return new TableDefRows([[
			'attname' => 'id', 'type' => 'bigint', 'atttypmod' => -1, 'attidentity' => 'd', 'attgenerated' => '',
			'attnotnull' => 't', 'attisserial' => 'f', 'adsrc' => null, 'comment' => null,
			'attstattarget' => $this->stattarget, 'attstorage' => 'p', 'typstorage' => 'p',
		]]);
	}

	function getConstraints($table) {
		return new TableDefRows([[
			'conname' => 'users_pkey', 'consrc' => 'PRIMARY KEY (id)', 'contype' => 'p',
		]]);
	}

	// getPrivileges() reads the ACL with this.
	function selectField($sql, $field) {
		return $this->acl;
	}

	function rollbackTransaction() {
		$this->rolledBack = true;
		return 0;
	}
}

function test_table_def_without_grants() {
	$sql = (new TableDefDriver(null))->getTableDefPrefix('users');
	assert_true(is_string($sql), 'got ' . var_export($sql, true));
	assert_true(strpos($sql, 'CREATE TABLE "member"."users" (') !== false, $sql);
}

function test_table_def_with_grants_to_roles() {
	// What PostgreSQL 17+ stores after GRANT SELECT, INSERT, UPDATE, DELETE
	// ... TO rw: the owner's own entry, then the grant.
	$d = new TableDefDriver('{owner_r=arwdDxtm/owner_r,rw=arwd/owner_r}');
	$sql = $d->getTableDefPrefix('users');
	assert_true(is_string($sql), 'got ' . var_export($sql, true));
	assert_true(!$d->rolledBack, 'rolled back');
	assert_true(strpos($sql, 'CREATE TABLE "member"."users" (') !== false, $sql);
	assert_true(strpos($sql, "REVOKE ALL ON TABLE \"member\".\"users\" FROM PUBLIC;\n") !== false, $sql);
	assert_true(strpos($sql, "GRANT INSERT, SELECT, UPDATE, DELETE ON TABLE \"users\" TO \"rw\";\n") !== false, $sql);
	// The owner's privileges come with owning the table.
	assert_true(strpos($sql, 'TO "owner_r"') === false, $sql);
}

function test_table_def_with_public_and_grant_option() {
	$d = new TableDefDriver('{owner_r=arwdDxtm/owner_r,=r/owner_r,app=r*w/owner_r}');
	$sql = $d->getTableDefPrefix('users');
	assert_true(is_string($sql), 'got ' . var_export($sql, true));
	assert_true(strpos($sql, "GRANT SELECT ON TABLE \"users\" TO PUBLIC;\n") !== false, $sql);
	assert_true(strpos($sql, "GRANT UPDATE ON TABLE \"users\" TO \"app\";\n") !== false, $sql);
	assert_true(strpos($sql, "GRANT SELECT ON \"users\" TO \"app\" WITH GRANT OPTION;\n") !== false, $sql);
}

function test_table_def_default_statistics_target() {
	// PostgreSQL 17+ keeps the default as NULL, older ones as -1: neither
	// gets a SET STATISTICS (an empty one doesn't even parse).
	foreach (array(null, -1, '-1') as $default) {
		$sql = (new TableDefDriver(null, $default))->getTableDefPrefix('users');
		assert_true(strpos($sql, 'SET STATISTICS') === false, var_export($default, true) . ': ' . $sql);
	}
	$sql = (new TableDefDriver(null, '500'))->getTableDefPrefix('users');
	assert_true(strpos($sql, 'ALTER COLUMN "id" SET STATISTICS 500;') !== false, $sql);
}

class TableDefSuffixDriver extends TableDefDriver {
	function __construct() {
		parent::__construct(null);
	}

	function getIndexes($table = '', $unique = false) {
		return new TableDefRows(array(
			array('indname' => 'users_code_idx', 'indisconstraint' => 'f',
				'inddef' => 'CREATE UNIQUE INDEX users_code_idx ON users USING btree (code) WHERE code IS NOT NULL'),
			array('indname' => 'users_email_key', 'indisconstraint' => 't',
				'inddef' => 'CREATE UNIQUE INDEX users_email_key ON users USING btree (email)'),
			array('indname' => 'users_pkey', 'indisconstraint' => 't',
				'inddef' => 'CREATE UNIQUE INDEX users_pkey ON users USING btree (id)'),
		));
	}

	function getTriggers($table = '') { return new TableDefRows(array()); }

	function getRules($table) { return new TableDefRows(array()); }
}

function test_table_def_suffix_leaves_out_constraint_indexes() {
	// The PRIMARY KEY and UNIQUE constraints in CREATE TABLE make their own
	// indexes: creating them again stops the script with "already exists".
	$sql = (new TableDefSuffixDriver())->getTableDefSuffix('users');
	assert_true(strpos($sql, 'CREATE UNIQUE INDEX users_code_idx ON users') !== false, $sql);
	assert_true(strpos($sql, 'users_email_key') === false, $sql);
	assert_true(strpos($sql, 'users_pkey') === false, $sql);
}

function test_sequence_reset_for_serial_and_identity_columns() {
	$d = new TableDefDriver(null);
	$d->atts = array(
		array('attname' => 'id', 'attisserial' => 't'),
		array('attname' => 'name', 'attisserial' => 'f'),
		array('attname' => 'Odd "col\'s', 'attisserial' => 't'),
	);
	$sql = $d->getSequenceResetSQL('users');
	// Worked out when the dump is loaded, from the rows it has then; an
	// empty table keeps its sequence as it is.
	assert_same("\n-- Sequences\n\n"
		. "SELECT pg_catalog.setval(pg_catalog.pg_get_serial_sequence('\"users\"', 'id'), max(\"id\")) FROM \"users\" HAVING max(\"id\") IS NOT NULL;\n"
		. "SELECT pg_catalog.setval(pg_catalog.pg_get_serial_sequence('\"users\"', 'Odd \"col''s'), max(\"Odd \"\"col's\")) FROM \"users\" HAVING max(\"Odd \"\"col's\") IS NOT NULL;\n",
		$sql);
}

function test_sequence_reset_without_sequences() {
	$d = new TableDefDriver(null);
	$d->atts = array(array('attname' => 'name', 'attisserial' => 'f'));
	assert_same('', $d->getSequenceResetSQL('users'));
}

class TableDefForeignDriver extends TableDefDriver {
	function __construct() {
		parent::__construct(null);
		$this->atts = array(array(
			'attname' => 'id', 'type' => 'bigint', 'atttypmod' => -1, 'attnotnull' => 't', 'attisserial' => 'f',
			'adsrc' => '1', 'comment' => null, 'attstattarget' => null, 'attstorage' => 'p', 'typstorage' => 'p',
		), array(
			'attname' => 'no', 'type' => 'integer', 'atttypmod' => -1, 'attnotnull' => 't', 'attisserial' => 't',
			'adsrc' => "nextval('users_no_seq'::regclass)", 'comment' => null, 'attstattarget' => '500',
			'attstorage' => 'p', 'typstorage' => 'p',
		), array(
			'attname' => 'bio', 'type' => 'text', 'atttypmod' => -1, 'attnotnull' => 'f', 'attisserial' => 'f',
			'adsrc' => null, 'comment' => null, 'attstattarget' => -1, 'attstorage' => 'e', 'typstorage' => 'x',
		));
	}

	function getTable($table) {
		return new TableDefRows([[
			'relname' => 'users', 'nspname' => 'member', 'relowner' => 'owner_r', 'relcomment' => 'From the CRM',
			'relkind' => 'f',
		]]);
	}

	function getForeignTableSource($table): ?array {
		return array(
			'server' => 'crm', 'wrapper' => 'postgres_fdw', 'server_options' => array(),
			'table_options' => array('schema_name' => 'public', 'password' => 'p'),
		);
	}

	function getForeignColumnOptions($table): array {
		return array('id' => array('column_name' => "it's"), 'no' => array('column_name' => 'nr'));
	}

	function getConstraints($table) {
		return new TableDefRows(array());
	}
}

function test_table_def_foreign() {
	$sql = (new TableDefForeignDriver())->getTableDefPrefix('users');
	assert_true(is_string($sql), 'got ' . var_export($sql, true));
	$at = 0;
	foreach (array(
		'-- The foreign server "crm" must exist before this is loaded.',
		'DROP FOREIGN TABLE "member"."users";',
		'CREATE FOREIGN TABLE "member"."users" (',
		// Column options go right after the type, before NOT NULL and DEFAULT
		'bigint OPTIONS ("column_name" \'it\'\'s\') NOT NULL DEFAULT 1',
		"\"no\" SERIAL OPTIONS (\"column_name\" 'nr'),\n",
		// The export is what loads the table again: nothing is masked
		') SERVER "crm" OPTIONS ("schema_name" \'public\', "password" \'p\');',
		'ALTER FOREIGN TABLE ONLY "member"."users" ALTER COLUMN "no" SET STATISTICS 500;',
		'ALTER FOREIGN TABLE ONLY "member"."users" ALTER COLUMN "bio" SET STORAGE EXTERNAL;',
		'COMMENT ON FOREIGN TABLE',
	) as $part) {
		$found = strpos($sql, $part, $at);
		assert_true($found !== false, "missing or out of order: {$part}\n{$sql}");
		$at = $found + strlen($part);
	}
	assert_true(strpos($sql, 'WITHOUT OIDS') === false, $sql);
	assert_true(strpos($sql, 'CREATE TABLE') === false, $sql);
	assert_same(0, substr_count($sql, 'ALTER TABLE'), $sql);
}
