<?php

require_once('./classes/vault/VaultStore.php');

function test_open_creates_private_file() {
	$path = unit_tmp() . '/sub/v.sqlite';
	VaultStore::open($path);
	assert_same(0600, fileperms($path) & 0777, 'file mode');
	assert_same(0700, fileperms(dirname($path)) & 0777, 'dir mode');
}

function test_pragmas_set() {
	$pdo = VaultStore::open(unit_tmp() . '/v.sqlite');
	assert_same('wal', $pdo->query('PRAGMA journal_mode')->fetchColumn());
	assert_same(1, (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn());
	assert_same(5000, (int)$pdo->query('PRAGMA busy_timeout')->fetchColumn());
}

function test_schema_applied_once() {
	$path = unit_tmp() . '/v.sqlite';
	VaultStore::open($path);
	$pdo = VaultStore::open($path);
	assert_same(VaultStore::SCHEMA_VERSION, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
	$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
		->fetchAll(PDO::FETCH_COLUMN);
	assert_same(['audit_log', 'credential_shares', 'credentials', 'server_folders', 'servers', 'user_groups', 'users'], $tables);
}

function test_v1_file_is_migrated_and_keeps_its_rows() {
	// A file made before the pgbouncer column: the v1 servers table.
	$path = unit_tmp() . '/v.sqlite';
	$v1 = new PDO('sqlite:' . $path);
	$v1->exec('CREATE TABLE servers ("key" TEXT PRIMARY KEY, name TEXT NOT NULL, source TEXT NOT NULL, host TEXT NOT NULL,
		port INTEGER NOT NULL DEFAULT 5432, sslmode TEXT NOT NULL DEFAULT \'\', default_db TEXT NOT NULL,
		status TEXT NOT NULL DEFAULT \'active\', created_by TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
	$v1->exec("INSERT INTO servers (\"key\", name, source, host, default_db, created_at, updated_at)
		VALUES ('obs', 'OBS', 'ui', 'pgb.internal', 'postgres', 't', 't')");
	// Every real file has the users table (later migrations change it).
	$v1->exec('CREATE TABLE users (username TEXT PRIMARY KEY, display_name TEXT NOT NULL DEFAULT \'\', password_hash TEXT,
		disabled INTEGER NOT NULL DEFAULT 0, failed_attempts INTEGER NOT NULL DEFAULT 0, locked_until TEXT, last_seen_at TEXT,
		created_at TEXT NOT NULL)');
	$v1->exec('PRAGMA user_version = 1');
	$v1 = null;

	$pdo = VaultStore::open($path);
	assert_same(VaultStore::SCHEMA_VERSION, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
	assert_same(array('obs', 0), array_map(function ($v) { return is_numeric($v) ? (int)$v : $v; },
		$pdo->query('SELECT "key", pgbouncer FROM servers')->fetch(PDO::FETCH_NUM)));
	assert_throws('PDOException', function () use ($pdo) {
		$pdo->exec("UPDATE servers SET pgbouncer = 2");
	});
	// Opening again changes nothing.
	VaultStore::open($path);
}

function test_v2_file_is_migrated() {
	// A file made before folders: the v2 servers table (with pgbouncer).
	$path = unit_tmp() . '/v.sqlite';
	$v2 = new PDO('sqlite:' . $path);
	$v2->exec('CREATE TABLE servers ("key" TEXT PRIMARY KEY, name TEXT NOT NULL, source TEXT NOT NULL, host TEXT NOT NULL,
		port INTEGER NOT NULL DEFAULT 5432, sslmode TEXT NOT NULL DEFAULT \'\', default_db TEXT NOT NULL,
		status TEXT NOT NULL DEFAULT \'active\', created_by TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
		pgbouncer INTEGER NOT NULL DEFAULT 0 CHECK (pgbouncer IN (0, 1)))');
	$v2->exec("INSERT INTO servers (\"key\", name, source, host, default_db, created_at, updated_at)
		VALUES ('obs', 'OBS', 'ui', 'pgb.internal', 'postgres', 't', 't')");
	// Every real file has the users table (later migrations change it).
	$v2->exec('CREATE TABLE users (username TEXT PRIMARY KEY, display_name TEXT NOT NULL DEFAULT \'\', password_hash TEXT,
		disabled INTEGER NOT NULL DEFAULT 0, failed_attempts INTEGER NOT NULL DEFAULT 0, locked_until TEXT, last_seen_at TEXT,
		created_at TEXT NOT NULL)');
	$v2->exec('PRAGMA user_version = 2');
	$v2 = null;

	$pdo = VaultStore::open($path);
	assert_same(VaultStore::SCHEMA_VERSION, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
	assert_same(array('obs', null), $pdo->query('SELECT "key", folder_id FROM servers')->fetch(PDO::FETCH_NUM));
	assert_same('0', (string)$pdo->query('SELECT COUNT(*) FROM server_folders')->fetchColumn());
	$pdo->exec("INSERT INTO server_folders (name, created_at, updated_at) VALUES ('Live', 't', 't')");
	$pdo->exec("UPDATE servers SET folder_id = 1");
	$pdo->exec("DELETE FROM server_folders");
	assert_same(array(null), $pdo->query('SELECT folder_id FROM servers')->fetch(PDO::FETCH_NUM));
	VaultStore::open($path);
}

function test_v3_file_gets_user_emails() {
	$path = unit_tmp() . '/v.sqlite';
	$pdo = VaultStore::open($path);
	$pdo->exec("INSERT INTO users (username, created_at) VALUES ('old', 't')");
	// Back to a v3 file: without what later versions added.
	$pdo->exec('ALTER TABLE users DROP COLUMN email');
	$pdo->exec('ALTER TABLE servers DROP COLUMN limit_db');
	$pdo->exec('PRAGMA user_version = 3');
	$pdo = null;
	$pdo = VaultStore::open($path);
	assert_same(VaultStore::SCHEMA_VERSION, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
	assert_same(array('old', ''), $pdo->query("SELECT username, email FROM users")->fetch(PDO::FETCH_NUM));
}

function test_v4_file_keeps_its_servers_unlimited() {
	$path = unit_tmp() . '/v.sqlite';
	$pdo = VaultStore::open($path);
	$pdo->exec('ALTER TABLE servers DROP COLUMN limit_db');
	$pdo->exec("INSERT INTO servers (\"key\", name, source, host, default_db, created_at, updated_at)
		VALUES ('live', 'Live', 'ui', 'h', 'app', 't', 't')");
	$pdo->exec('PRAGMA user_version = 4');
	$pdo = null;
	$pdo = VaultStore::open($path);
	assert_same(VaultStore::SCHEMA_VERSION, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
	assert_same(0, (int)$pdo->query("SELECT limit_db FROM servers WHERE \"key\" = 'live'")->fetchColumn());
}

function test_delete_server_cascades() {
	$pdo = VaultStore::open(unit_tmp() . '/v.sqlite');
	$now = VaultStore::now();
	$pdo->prepare('INSERT INTO servers ("key", name, source, host, default_db, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
		->execute(['reporting-replica', 'Reporting', 'ui', 'db.example.internal', 'postgres', $now, $now]);
	$pdo->prepare('INSERT INTO credentials (id, kind, owner, label, server_id, "database", pg_username, password_enc, nonce, key_version, access_label, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
		->execute([VaultStore::uuid(), 'shared', 'admin', 'Reports', 'reporting-replica', 'postgres', 'report', 'x', 'y', 1, 'read-only', $now, $now]);
	assert_same(1, (int)$pdo->query('SELECT COUNT(*) FROM credentials')->fetchColumn());
	$pdo->exec('DELETE FROM servers');
	assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM credentials')->fetchColumn());
}

function test_now_format() {
	assert_same(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', VaultStore::now()));
}

function test_uuid_v4() {
	$a = VaultStore::uuid();
	assert_same(1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a));
	assert_true($a !== VaultStore::uuid(), 'two uuids differ');
}

function test_transaction_rolls_back_and_frees_the_connection() {
	$pdo = VaultStore::open(unit_tmp() . '/v.sqlite');
	$insert = function (string $name) use ($pdo) {
		$pdo->prepare('INSERT INTO users (username, created_at) VALUES (?, ?)')->execute(array($name, VaultStore::now()));
	};
	assert_throws('VaultError', function () use ($pdo, $insert) {
		VaultStore::transaction($pdo, function () use ($insert) {
			$insert('alice');
			throw new VaultError('strvaultuserexists');
		});
	}, 'strvaultuserexists');
	assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'rolled back');
	// The next write on the same connection works and commits.
	assert_same('done', VaultStore::transaction($pdo, function () use ($insert) {
		$insert('bob');
		return 'done';
	}));
	assert_same(array('bob'), $pdo->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN));
	// A plain write after it is outside any transaction (autocommit).
	$insert('carol');
	$other = new PDO('sqlite:' . $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
	assert_same(2, (int)$other->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'committed for other connections');
}
