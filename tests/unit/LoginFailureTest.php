<?php

if (!function_exists('loginErrorReasonKey')) {
	require_once('./libraries/errorhandler.inc.php');
}

function login_failure_lang() {
	global $lang;
	$lang['strloginbadpassword'] = 'The password was wrong.';
	$lang['strloginhba'] = 'The server does not accept this login from here (see pg_hba.conf).';
	$lang['strloginnodb'] = 'That database does not exist.';
	$lang['strloginunreachable'] = 'The server could not be reached.';
}

// Cloud SQL refuses everyone on its own cloudsqladmin database. A login made
// for db_bms that the tree points at cloudsqladmin is still a good login.
function test_hba_reject_on_another_database_keeps_the_login() {
	login_failure_lang();
	$detail = 'connection to server at "10.0.0.5", port 5432 failed: FATAL:  pg_hba.conf rejects connection'
		. ' for host "10.0.0.9", user "jane", database "cloudsqladmin", SSL encryption';
	assert_same(true, loginFailureIsDatabaseOnly($detail, 'cloudsqladmin', 'db_bms'));
}

function test_hba_reject_on_the_logins_own_database_ends_the_login() {
	login_failure_lang();
	$detail = 'FATAL:  pg_hba.conf rejects connection for host "10.0.0.9", user "jane", database "db_bms", SSL encryption';
	assert_same(false, loginFailureIsDatabaseOnly($detail, 'db_bms', 'db_bms'));
}

function test_no_hba_entry_on_another_database_keeps_the_login() {
	login_failure_lang();
	$detail = 'FATAL:  no pg_hba.conf entry for host "10.0.0.9", user "jane", database "other", no encryption';
	assert_same(true, loginFailureIsDatabaseOnly($detail, 'other', 'postgres'));
}

function test_missing_connect_privilege_keeps_the_login() {
	login_failure_lang();
	$detail = "FATAL:  permission denied for database \"ppa_test\"\nDETAIL:  User does not have CONNECT privilege.";
	assert_same(true, loginFailureIsDatabaseOnly($detail, 'ppa_test', 'postgres'));
}

function test_dropped_database_keeps_the_login() {
	login_failure_lang();
	assert_same(true, loginFailureIsDatabaseOnly('FATAL:  database "gone" does not exist', 'gone', 'postgres'));
}

function test_wrong_password_ends_the_login_on_any_database() {
	login_failure_lang();
	$detail = 'FATAL:  password authentication failed for user "jane"';
	assert_same(false, loginFailureIsDatabaseOnly($detail, 'other', 'postgres'));
}

function test_unreachable_server_ends_the_login() {
	login_failure_lang();
	$detail = 'connection to server at "10.0.0.5", port 5432 failed: Connection refused';
	assert_same(false, loginFailureIsDatabaseOnly($detail, 'other', 'postgres'));
}

function test_unknown_database_or_empty_detail_ends_the_login() {
	login_failure_lang();
	$detail = 'FATAL:  pg_hba.conf rejects connection for host "h", user "u", database "x", no encryption';
	assert_same(false, loginFailureIsDatabaseOnly($detail, '', 'postgres'), 'no database known');
	assert_same(false, loginFailureIsDatabaseOnly('', 'other', 'postgres'), 'no detail');
}

function test_missing_connect_privilege_has_its_own_reason() {
	login_failure_lang();
	global $lang;
	$lang['strloginnoconnect'] = 'No CONNECT privilege.';
	$detail = "FATAL:  permission denied for database \"ppa_test\"\nDETAIL:  User does not have CONNECT privilege.";
	assert_same('strloginnoconnect', loginErrorReasonKey($detail));
}
