<?php

// The built-in COPY export (dataexport.php): values in COPY's text format.

require_once('./classes/database/Postgres.php');

function test_copy_text_plain_values_unchanged() {
	assert_same('1', Postgres::copyText('1'));
	assert_same('99.00', Postgres::copyText('99.00'));
	assert_same("it's quoted", Postgres::copyText("it's quoted"));
	assert_same('{"items": 3}', Postgres::copyText('{"items": 3}'));
	assert_same('Chen <script> & co', Postgres::copyText('Chen <script> & co'));
	assert_same('Bandung — 日本', Postgres::copyText('Bandung — 日本'));
	assert_same('', Postgres::copyText(''));
}

function test_copy_text_null() {
	assert_same('\N', Postgres::copyText(null));
}

function test_copy_text_escapes() {
	assert_same('a\\\\b', Postgres::copyText('a\\b'));
	assert_same('a\tb', Postgres::copyText("a\tb"));
	assert_same('a\nb\rc', Postgres::copyText("a\nb\rc"));
	// A bytea value as the server sends it, and the text "\N" (not a NULL).
	assert_same('\\\\x00ff', Postgres::copyText('\x00ff'));
	assert_same('\\\\N', Postgres::copyText('\N'));
}
