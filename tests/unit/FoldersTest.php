<?php

require_once('./classes/vault/VaultStore.php');
require_once('./classes/vault/VaultAudit.php');
require_once('./classes/vault/VaultServers.php');
require_once('./classes/vault/VaultFolders.php');

/** A vault with env servers "main" and "other", and its folders. */
function folders_setup() {
	$db = VaultStore::open(unit_tmp() . '/v.sqlite');
	(new VaultServers($db, new VaultAudit($db)))->syncEnv(array(
		array('desc' => 'Main', 'host' => 'db', 'port' => 5432),
		array('desc' => 'Other', 'host' => 'db2', 'port' => 5432),
	), '2026-01-01T00:00:00Z');
	return array($db, new VaultFolders($db, new VaultAudit($db)));
}

function folders_of($db, string $key) {
	$stmt = $db->prepare('SELECT folder_id FROM servers WHERE "key" = :k');
	$stmt->execute(array(':k' => $key));
	$v = $stmt->fetchColumn();
	return $v === null ? null : (int)$v;
}

function folders_audit($db, string $action) {
	$stmt = $db->prepare('SELECT server_id, detail FROM audit_log WHERE action = :a ORDER BY id');
	$stmt->execute(array(':a' => $action));
	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function test_folder_add_list_and_count() {
	list($db, $f) = folders_setup();
	$live = $f->add('Live', 'admin');
	$dev = $f->add('dev', 'admin');
	assert_same(array($dev => 'dev', $live => 'Live'), $f->names());
	$f->assign('main', $live, 'admin');
	$all = $f->all();
	assert_same(array(
		array('id' => $dev, 'name' => 'dev', 'server_count' => 0),
		array('id' => $live, 'name' => 'Live', 'server_count' => 1),
	), $all);
	assert_same($live, folders_of($db, 'main'));
}

function test_folder_names_unique_case_insensitive() {
	list($db, $f) = folders_setup();
	$id = $f->add('Live', 'admin');
	assert_throws('VaultError', function () use ($f) { $f->add('live', 'admin'); }, 'strvaultfoldertaken');
	$f->rename($id, 'LIVE', 'admin');
	assert_same('LIVE', $f->names()[$id]);
	$other = $f->add('Dev', 'admin');
	assert_throws('VaultError', function () use ($f, $other) { $f->rename($other, 'live', 'admin'); }, 'strvaultfoldertaken');
	assert_throws('VaultError', function () use ($f) { $f->add('  ', 'admin'); }, 'strvaultfolderbadname');
	assert_throws('VaultError', function () use ($f) { $f->add(str_repeat('x', 101), 'admin'); }, 'strvaultfolderbadname');
	$ops = $f->add('  Ops  ', 'admin');
	assert_same('Ops', $f->names()[$ops]);
	// 100 multibyte characters are fine.
	$f->add(str_repeat('é', 100), 'admin');
	assert_throws('VaultError', function () use ($f) { $f->rename(999, 'x', 'admin'); }, 'strvaultfoldernotfound');
}

function test_folder_delete_moves_servers_out() {
	list($db, $f) = folders_setup();
	$id = $f->add('Live', 'admin');
	$f->assign('main', $id, 'admin');
	assert_same('Live', $f->delete($id, 'admin'));
	assert_same(null, folders_of($db, 'main'));
	assert_same('1', (string)$db->query('SELECT COUNT(*) FROM servers WHERE "key" = \'main\'')->fetchColumn());
	assert_same(array(), $f->names());
	assert_throws('VaultError', function () use ($f, $id) { $f->delete($id, 'admin'); }, 'strvaultfoldernotfound');
}

function test_folder_assign_errors_and_noop() {
	list($db, $f) = folders_setup();
	$id = $f->add('Live', 'admin');
	assert_throws('VaultError', function () use ($f, $id) { $f->assign('nope', $id, 'admin'); }, 'strvaultservernotfound');
	assert_throws('VaultError', function () use ($f) { $f->assign('main', 999, 'admin'); }, 'strvaultfoldernotfound');
	$f->assign('main', null, 'admin');
	assert_same(array(), folders_audit($db, VaultAudit::SERVER_CHANGED));
	$f->assign('main', $id, 'admin');
	$f->assign('main', $id, 'admin');
	assert_same(1, count(folders_audit($db, VaultAudit::SERVER_CHANGED)));
}

function test_folder_audit_rows() {
	list($db, $f) = folders_setup();
	$id = $f->add('Live', 'admin');
	$f->rename($id, 'Prod', 'admin');
	$f->assign('main', $id, 'admin');
	$f->delete($id, 'admin');
	assert_same(array(array('server_id' => null, 'detail' => '{"name":"Live"}')), folders_audit($db, VaultAudit::FOLDER_ADDED));
	assert_same(array(array('server_id' => null, 'detail' => '{"from":"Live","to":"Prod"}')), folders_audit($db, VaultAudit::FOLDER_CHANGED));
	assert_same(array(array('server_id' => null, 'detail' => '{"name":"Prod"}')), folders_audit($db, VaultAudit::FOLDER_DELETED));
	assert_same(array(array('server_id' => 'main', 'detail' => '{"changed":{"folder":{"from":null,"to":"Prod"}}}')),
		folders_audit($db, VaultAudit::SERVER_CHANGED));
}

function test_sync_env_keeps_folder() {
	list($db, $f) = folders_setup();
	$s = new VaultServers($db, new VaultAudit($db));
	$id = $f->add('Live', 'admin');
	$f->assign('main', $id, 'admin');
	$main = array('desc' => 'Main', 'host' => 'moved', 'port' => 5432);
	$other = array('desc' => 'Other', 'host' => 'db2', 'port' => 5432);
	$s->syncEnv(array($main, $other), '2026-01-02T00:00:00Z');
	assert_same($id, folders_of($db, 'main'));
	$s->syncEnv(array($other), '2026-01-03T00:00:00Z');
	$s->syncEnv(array($main, $other), '2026-01-04T00:00:00Z');
	assert_same($id, folders_of($db, 'main'));
}
