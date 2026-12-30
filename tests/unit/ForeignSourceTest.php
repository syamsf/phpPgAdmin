<?php
require_once './classes/ForeignSource.php';

function test_foreign_source_postgres_fdw() {
	$s = ['server' => 'crm_server', 'wrapper' => 'postgres_fdw',
		'server_options' => ['host' => '10.0.0.5', 'port' => '5432', 'dbname' => 'crm_db'],
		'table_options' => ['schema_name' => 'public', 'table_name' => 'customers']];
	assert_same('crm_server → crm_db @ 10.0.0.5:5432, table public.customers', ForeignSource::text($s, 'shop', 'c'));
	$s['table_options'] = [];
	$s['server_options'] = ['dbname' => 'crm_db'];
	assert_same('crm_server → crm_db, table shop.c', ForeignSource::text($s, 'shop', 'c'));
	$s['server_options'] = [];
	assert_same('crm_server, table shop.c', ForeignSource::text($s, 'shop', 'c'));
}
function test_foreign_source_location() {
	assert_same('d @ 10.0.0.9:6000', ForeignSource::location(['dbname' => 'd', 'hostaddr' => '10.0.0.9', 'port' => '6000']));
	assert_same('h', ForeignSource::location(['host' => 'h', 'hostaddr' => '10.0.0.9']));
	assert_same('d', ForeignSource::location(['dbname' => 'd', 'port' => '5432']));
	assert_same('', ForeignSource::location(['port' => '5432']));
}
function test_foreign_source_other_wrapper_masks_secrets() {
	$s = ['server' => 'files', 'wrapper' => 'file_fdw', 'server_options' => [],
		'table_options' => ['filename' => '/data/x.csv', 'api_key' => 'abc', 'PassWord' => 'p']];
	assert_same('files (file_fdw), filename=/data/x.csv, api_key=***, PassWord=***', ForeignSource::text($s, 'a', 'b'));
}
function test_foreign_secret_option_names() {
	foreach (['password', 'client_secret', 'sslkey', 'auth_token'] as $n) assert_true(ForeignSource::isSecretOption($n), $n);
	foreach (['filename', 'password_required', 'host'] as $n) assert_true(!ForeignSource::isSecretOption($n), $n);
}
