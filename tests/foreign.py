#!/usr/bin/env python3
"""
Foreign tables against a running phpPgAdmin (databases ppa_fdw, ppa_fdwnew and
ppa_remote of fixtures.sql).

    python3 tests/foreign.py http://127.0.0.1:8080 http://127.0.0.1:8083 db:5432:allow [name-filter]

The second URL runs with PPA_PG_DUMP=schema.  The name filter runs only the
tests whose name contains it.  Some tests use the app container through
tests/compose.yaml (for a stack under another name, set COMPOSE_PROJECT_NAME).
"""

import html
import json
import os
import re
import subprocess
import sys
import traceback
import uuid
import xml.etree.ElementTree as ElementTree

import vault
from security import Client, Failure, check

DB = "ppa_fdw"
FROM_CRM = "From: crm_server → ppa_remote @ db:5432, table public.customers"
SCHEMA_BASE = ""
TESTS = []


def test(fn):
    TESTS.append(fn)
    return fn


def page_of(c, path, **params):
    """A page of a table (or schema) of ppa_fdw.public."""
    status, page = c.get(path, server=c.server, database=DB, schema="public", **params)
    check(status == 200, "%s answered HTTP %s" % (path, status))
    return page


def from_line(page):
    """The text of the "From" line under the tabs, or None."""
    m = re.search(r'<p class="foreign-source">(.*?)</p>', page, re.S)
    return html.unescape(m.group(1)) if m else None


TABLE_PAGES = ("tblproperties.php", "display.php", "info.php", "privileges.php")


@test
def test_from_line_on_table_pages(c):
    for path in TABLE_PAGES:
        got = from_line(page_of(c, path, subject="table", table="remote_customers"))
        check(got == FROM_CRM, "%s: From line is %r" % (path, got))
        page = page_of(c, path, subject="table", table="local_plain")
        check('class="foreign-source"' not in page, "%s: a plain table has a From line" % path)


@test
def test_from_line_other_wrapper(c):
    got = from_line(page_of(c, "tblproperties.php", subject="table", table="host_file"))
    check(got == "From: files (file_fdw), filename=/etc/hostname", "From line is %r" % got)


@test
def test_tables_list_names_server(c):
    page = page_of(c, "tables.php", subject="schema")
    for text in ("Foreign table (crm_server)", "Foreign table (files)"):
        check(text in page, "tables list lacks %r" % text)


@test
def test_tree_icon(c):
    page = page_of(c, "tables.php", action="tree")
    icons = {n.get("text"): n.get("icon") for n in ElementTree.fromstring(page.encode()).iter("tree")}
    foreign, plain = icons.get("remote_customers"), icons.get("local_plain")
    check(foreign and foreign.endswith("ForeignTable.png"), "foreign table icon: %r" % foreign)
    check(plain and plain.endswith("Table.png") and not plain.endswith("ForeignTable.png"),
          "plain table icon: %r" % plain)


def make_foreign(c, *names):
    """Foreign tables on crm_server for one test to drop."""
    for name in names:
        c.sql("CREATE FOREIGN TABLE public.%s (id int) SERVER crm_server" % name, database=DB)
        check(exists(c, name), "setup: %s was not created" % name)


def exists(c, name):
    return c.scalar("SELECT count(*) FROM pg_catalog.pg_class WHERE relname = '%s'" % name,
                    database=DB) == "1"


def tables_post(c, **data):
    """Posts a form to tables.php for ppa_fdw.public."""
    if c.token is None:
        page_of(c, "tables.php", subject="schema")
    data.update(server=c.server, database=DB, schema="public")
    status, page = c.post("tables.php", data)
    check(status == 200, "tables.php answered HTTP %s" % status)
    return page


@test
def test_drop_foreign_table(c):
    make_foreign(c, "ft_drop")
    try:
        page = tables_post(c, action="drop", drop="Drop", table="ft_drop")
        check("Table dropped." in page, "no success message: %s" % re.sub(r"\s+", " ", page)[-600:])
        check(not exists(c, "ft_drop"), "the foreign table is still there")
    finally:
        c.sql("DROP FOREIGN TABLE IF EXISTS public.ft_drop", database=DB)


@test
def test_drop_mixed_tables(c):
    make_foreign(c, "ft_mixed")
    c.sql("CREATE TABLE public.plain_mixed (id int)", database=DB)
    try:
        page = tables_post(c, action="drop", drop="Drop", **{"table[]": ["ft_mixed", "plain_mixed"]})
        check(page.count("Table dropped.") == 2, "messages: %s" % re.sub(r"\s+", " ", page)[-600:])
        check(not exists(c, "ft_mixed"), "the foreign table is still there")
        check(not exists(c, "plain_mixed"), "the plain table is still there")
    finally:
        c.sql("DROP FOREIGN TABLE IF EXISTS public.ft_mixed", database=DB)
        c.sql("DROP TABLE IF EXISTS public.plain_mixed", database=DB)


DROP_NOTE = "The remote table public.customers and its data stay."
EMPTY_NOTE = "deletes the rows of public.customers on the remote server crm_server"


def marked(name):
    """A row's checkbox value in the tables list: PHP's serialize(['table' => name])."""
    return 'a:1:{s:5:"table";s:%d:"%s";}' % (len(name), name)


@test
def test_drop_confirmation_note(c):
    page = page_of(c, "tables.php", action="confirm_drop", table="remote_customers")
    check(DROP_NOTE in page, "no note about the remote table")
    page = page_of(c, "tables.php", action="confirm_drop", table="local_plain")
    check("drop the table" in page and "foreign table" not in page, "a plain table has the note")
    page = tables_post(c, action="confirm_drop",
                       **{"ma[]": [marked("local_plain"), marked("remote_customers")]})
    check(page.count(DROP_NOTE) == 1, "multi drop: %d notes" % page.count(DROP_NOTE))


@test
def test_empty_confirmation_warns(c):
    page = page_of(c, "tables.php", action="confirm_empty", table="remote_customers")
    check(EMPTY_NOTE in page, "no warning about the remote rows")
    page = page_of(c, "tables.php", action="confirm_empty", table="local_plain")
    check("empty the table" in page and "foreign table" not in page, "a plain table has the warning")


@test
def test_empty_confirmation_warns_multi(c):
    page = tables_post(c, action="confirm_empty",
                       **{"ma[]": [marked("local_plain"), marked("remote_customers")]})
    check(page.count("empty the table") == 2, "both tables are not asked about")
    check(page.count("This is a foreign table") == 1 and page.count(EMPTY_NOTE) == 1,
          "the warning is not there exactly once")


def empty_notes(page):
    """The warnings on a confirmation of Empty, as text."""
    return [html.unescape(n) for n in re.findall(r"<p>(This (?:is a foreign table: |also deletes ).*?)</p>", page, re.S)]


def empty_note(remote, server="crm_server"):
    return "This is a foreign table: emptying it deletes the rows of %s on the remote server %s." % (remote, server)


def below_note(remote, table, server="crm_server"):
    """For a foreign table below the one to be emptied."""
    return 'This also deletes the rows of %s on the remote server %s, through the foreign table "%s".' % (
        remote, server, table)


@test
def test_empty_confirmation_warns_about_foreign_children(c):
    # Nothing here is emptied: the confirmation is only looked at
    try:
        for sql in ("CREATE SCHEMA ft_far",
                    "CREATE TABLE public.ft_parent (id int)",
                    "CREATE TABLE ft_far.ft_middle () INHERITS (public.ft_parent)",
                    'CREATE SERVER "ft<srv" FOREIGN DATA WRAPPER file_fdw',
                    'CREATE FOREIGN TABLE ft_far."ft_d<p" () INHERITS (ft_far.ft_middle) SERVER crm_server'
                    " OPTIONS (schema_name 'a<b', table_name 'orders')",
                    "CREATE FOREIGN TABLE public.ft_child () INHERITS (public.ft_parent) SERVER \"ft<srv\""
                    " OPTIONS (filename '/etc/hostname')",
                    "CREATE FOREIGN TABLE public.ft_leaf () INHERITS (public.ft_child) SERVER crm_server",
                    "CREATE TABLE public.ft_plain_parent (id int)",
                    "CREATE TABLE public.ft_plain_child () INHERITS (public.ft_plain_parent)"):
            c.sql(sql, database=DB)
        check(exists(c, "ft_d<p") and exists(c, "ft_leaf") and exists(c, "ft_plain_child"), "setup failed")
        leaf = below_note("public.ft_leaf", "public.ft_leaf")
        expected = [below_note("a<b.orders", "ft_far.ft_d<p"),
                    below_note("public.ft_child", "public.ft_child", "ft<srv"), leaf]

        page = page_of(c, "tables.php", action="confirm_empty", table="ft_parent")
        check(empty_notes(page) == expected, "warnings: %r" % empty_notes(page))
        for escaped in ("a&lt;b.orders", "ft_far.ft_d&lt;p", "ft&lt;srv"):
            check(escaped in page, "%s is not in the page" % escaped)
        # A foreign table that has one below it
        page = page_of(c, "tables.php", action="confirm_empty", table="ft_child")
        check(empty_notes(page) == [empty_note("public.ft_child", "ft<srv"), leaf],
              "foreign parent: %r" % empty_notes(page))
        page = page_of(c, "tables.php", action="confirm_empty", table="ft_plain_parent")
        check("empty the table" in page and empty_notes(page) == [], "plain tables: %r" % empty_notes(page))
        page = tables_post(c, action="confirm_empty",
                           **{"ma[]": [marked("local_plain"), marked("ft_parent"), marked("remote_customers")]})
        check(empty_notes(page) == expected + [empty_note("public.customers")], "multi: %r" % empty_notes(page))
        # Dropping the parent leaves the remote tables alone
        page = page_of(c, "tables.php", action="confirm_drop", table="ft_parent")
        check("drop the table" in page and "This removes only the foreign table" not in page, "Drop has a note")
    finally:
        c.sql("DROP TABLE IF EXISTS public.ft_parent CASCADE", database=DB)
        c.sql("DROP TABLE IF EXISTS public.ft_plain_parent CASCADE", database=DB)
        c.sql("DROP SCHEMA IF EXISTS ft_far CASCADE", database=DB)
        c.sql('DROP SERVER IF EXISTS "ft<srv" CASCADE', database=DB)


@test
def test_empty_confirmation_warns_about_foreign_partitions(c):
    if int(c.scalar("SELECT current_setting('server_version_num')", database=DB)) < 100000:
        return
    try:
        c.sql("CREATE TABLE public.ft_parts (id int) PARTITION BY RANGE (id)", database=DB)
        c.sql("CREATE TABLE public.ft_parts_0 PARTITION OF public.ft_parts FOR VALUES FROM (0) TO (100)", database=DB)
        page = page_of(c, "tables.php", action="confirm_empty", table="ft_parts")
        check("empty the table" in page and empty_notes(page) == [], "local partitions: %r" % empty_notes(page))

        def add(first, last):
            c.sql("""DO $$ BEGIN FOR i IN %d..%d LOOP
                EXECUTE format('CREATE FOREIGN TABLE public.ft_parts_%%s PARTITION OF public.ft_parts
                    FOR VALUES FROM (%%s) TO (%%s) SERVER crm_server', i, i * 100, i * 100 + 100);
            END LOOP; END $$""" % (first, last), database=DB)
            check(exists(c, "ft_parts_%d" % last), "setup: no partition %d" % last)

        add(10, 19)
        first_ten = [below_note(*["public.ft_parts_%d" % i] * 2) for i in range(10, 20)]
        page = page_of(c, "tables.php", action="confirm_empty", table="ft_parts")
        check(empty_notes(page) == first_ten and "more</p>" not in page, "10 partitions: %r" % empty_notes(page))
        add(20, 21)
        page = page_of(c, "tables.php", action="confirm_empty", table="ft_parts")
        check(empty_notes(page) == first_ten and "<p>and 2 more</p>" in page, "12 partitions: %r" % empty_notes(page))
    finally:
        c.sql("DROP TABLE IF EXISTS public.ft_parts CASCADE", database=DB)


@test
def test_drop_foreign_table_with_quote_in_name(c):
    # The kind has to be asked for before fieldClean() doubles the quote
    name = 'ft_"q'
    c.sql('CREATE FOREIGN TABLE public."ft_""q" (id int) SERVER crm_server', database=DB)
    check(exists(c, name), "setup: %s was not created" % name)
    try:
        page = tables_post(c, action="drop", drop="Drop", table=name)
        check("Table dropped." in page, "no success message: %s" % re.sub(r"\s+", " ", page)[-600:])
        check(not exists(c, name), "the foreign table is still there")
    finally:
        c.sql('DROP FOREIGN TABLE IF EXISTS public."ft_""q"', database=DB)


DATA_NOTE = ("-- Rows of a foreign table are not exported with its structure: "
             "loading them would insert into the remote table.")


def schema_client(c):
    """The same login on the app with PPA_PG_DUMP=schema (built-in export code)."""
    other = Client(SCHEMA_BASE, c.server)
    status, page = other.login("ppa", "ppa")
    check(status == 200 and "loginUsername" not in page, "login failed (HTTP %s)" % status)
    return other


def export_table(c, table, what, **extra):
    """What a table's Export tab sends."""
    if c.token is None:
        page_of(c, "tables.php", subject="schema")
    data = dict(server=c.server, database=DB, schema="public", subject="table", table=table,
                what=what, output="show", action="export")
    data.update(extra)
    status, page = c.post("dataexport.php", data)
    check(status == 200, "dataexport.php answered HTTP %s" % status)
    return page


@test
def test_export_foreign_builtin_loads_again(c):
    builtin = schema_client(c)
    c.sql("CREATE FOREIGN TABLE public.ft_export (id int, full_name text OPTIONS (column_name 'name'))"
          " SERVER crm_server OPTIONS (schema_name 'public', table_name 'customers')", database=DB)
    try:
        dump = export_table(builtin, "ft_export", "structureanddata", sd_format="sql")
        c.sql("DROP FOREIGN TABLE public.ft_export", database=DB)
        check(not exists(c, "ft_export"), "setup: ft_export was not dropped")
        page = c.sql(dump, database=DB)
        check(exists(c, "ft_export"), "the export did not load: %s\n%s"
              % (re.sub(r"\s+", " ", page)[-600:], dump))
        kind = c.scalar("SELECT relkind FROM pg_catalog.pg_class WHERE relname = 'ft_export'", database=DB)
        check(kind == "f", "the export loaded a table of kind %r" % kind)
        got = c.scalar("SELECT full_name FROM public.ft_export ORDER BY id LIMIT 1", database=DB)
        check(got == "Remote Ana", "the loaded table reads %r" % got)
    finally:
        # A broken export could load it as a plain table
        c.sql("DROP FOREIGN TABLE IF EXISTS public.ft_export", database=DB)
        if exists(c, "ft_export"):
            c.sql("DROP TABLE public.ft_export", database=DB)


@test
def test_export_foreign_structure_and_data_has_no_rows(c):
    builtin = schema_client(c)
    for fmt in ("sql", "copy"):
        dump = export_table(builtin, "remote_customers", "structureanddata", sd_format=fmt)
        check("Remote Ana" not in dump, "%s: the remote rows are in the export" % fmt)
        check(DATA_NOTE in dump and 'CREATE FOREIGN TABLE "public"."remote_customers"' in dump,
              "%s: %s" % (fmt, dump))
        # With the rows left out the file still downloads
        dump = export_table(builtin, "remote_customers", "structureanddata", sd_format=fmt,
                            output="download")
        disposition = builtin.headers.get("Content-Disposition")
        check(disposition == "attachment; filename=dump.sql", "%s: download is %r" % (fmt, disposition))
        check(DATA_NOTE in dump, "%s: download: %s" % (fmt, dump))


@test
def test_export_foreign_data_only(c):
    for app, client in (("pg_dump", c), ("built-in", schema_client(c))):
        for fmt in ("sql", "copy", "csv"):
            dump = export_table(client, "remote_customers", "dataonly", d_format=fmt)
            check("Remote Ana" in dump, "%s %s: no remote rows: %s" % (app, fmt, dump[:600]))


@test
def test_export_plain_table_unchanged(c):
    dump = export_table(c, "local_plain", "dataonly", d_format="copy")
    check("PostgreSQL database dump" in dump, "not a pg_dump export: %s" % dump[:600])


def export_warning(c, path, **params):
    """The warning above an Export tab's form, or None."""
    status, page = c.get(path, server=c.server, action="export", **params)
    check(status == 200 and 'action="dbexport.php"' in page, "%s: no export form (HTTP %s)" % (path, status))
    m = re.search(r'<p class="message error" role="note">(.*?)</p>(?=.*?<form action="dbexport.php")',
                  page, re.S)
    return html.unescape(m.group(1)) if m else None


DB_WARNING = ("This database stores remote logins for: crm_server. The export will contain their "
              'passwords in plain text, with "Structure only" too.')
SERVER_WARNING = ("If a database stores logins for foreign servers, the export will contain their "
                  'passwords in plain text, with "Structure only" too.')


@test
def test_export_database_warns(c):
    got = export_warning(c, "database.php", database=DB, subject="database")
    check(got == DB_WARNING, "warning is %r" % got)
    got = export_warning(c, "database.php", database="ppa_test", subject="database")
    check(got is None, "ppa_test warns: %r" % got)
    # A role that may not read the mapping's password gets none in its export
    dev = Client(c.base, c.server)
    dev.login("fdw_dev", "fdw-dev")
    got = export_warning(dev, "database.php", database=DB, subject="database")
    check(got is None, "fdw_dev is warned: %r" % got)


@test
def test_export_server_warns(c):
    got = export_warning(c, "all_db.php", subject="server")
    check(got == SERVER_WARNING, "warning is %r" % got)


# --- The import page: foreign_import.php

NEW_DB = "ppa_fdwnew"
REMOTE_DB = "ppa_remote"
COMPOSE_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "compose.yaml")
READER, READER_PASSWORD = "fdw_reader", "Fdw-reader-1"
LEFTOVERS = """SELECT 'servers ' || (SELECT count(*) FROM pg_catalog.pg_foreign_server)
    || ', mappings ' || (SELECT count(*) FROM pg_catalog.pg_user_mappings)
    || ', foreign tables ' || (SELECT count(*) FROM pg_catalog.pg_class WHERE relkind = 'f')
    || ', extension ' || (SELECT count(*) FROM pg_catalog.pg_extension WHERE extname = 'postgres_fdw')"""


def leftovers(c, db):
    """What a failed import could leave behind in db, as text."""
    return c.scalar(LEFTOVERS, database=db)


def new_connection(name, **over):
    """The fields of a new connection to ppa_remote."""
    fields = {"mode": "new", "new_name": name, "host": "db", "port": "5432", "sslmode": "prefer",
              "dbname": REMOTE_DB, "user": READER, "password": READER_PASSWORD}
    fields.update(over)
    return fields


def step(c, action, fields, tables=None, db=NEW_DB, schema="public", remote_schema="public"):
    """Posts one step as the page does and returns its answer."""
    if c.token is None:
        c.get("foreign_import.php", server=c.server, database=db, schema=schema)
    data = dict(fields, action=action, server=c.server, database=db, schema=schema)
    if tables is not None:
        data["remote_schema"] = remote_schema
        data["tables"] = json.dumps([{"name": n, "kind": k} for n, k in tables])
    status, body = c.post("foreign_import.php", data)
    check(status == 200, "%s answered HTTP %s" % (action, status))
    check(c.headers.get("Content-Type") == "application/json" and c.headers.get("Cache-Control") == "no-store",
          "%s: headers %r" % (action, c.headers))
    try:
        return json.loads(body)
    except ValueError:
        raise Failure("%s: not JSON: %s" % (action, body[:600]))


def ok(answer):
    check("error" not in answer, "error: %r" % answer)
    return answer


def refused(answer, at, *texts):
    """The answer is an error of that step whose message has all the texts."""
    check(set(answer) == {"error", "step"} and answer["step"] == at, "expected an error at %r: %r" % (at, answer))
    for text in texts:
        check(text in answer["error"], "%r is not in the error %r" % (text, answer["error"]))
    return answer["error"]


def listed(answer, schema="public"):
    """The tables of one schema in an answer to "tables": name => row."""
    for s in ok(answer)["schemas"]:
        if s["name"] == schema:
            return {t["name"]: t for t in s["tables"]}
    raise Failure("schema %r is not listed: %r" % (schema, answer))


def login_as(c, user, password):
    other = Client(c.base, c.server)
    status, page = other.login(user, password)
    check(status == 200 and "loginUsername" not in page, "login as %s failed (HTTP %s)" % (user, status))
    return other


def import_page(c, db, schema="public"):
    status, page = c.get("foreign_import.php", server=c.server, database=db, schema=schema)
    check(status == 200, "foreign_import.php answered HTTP %s" % status)
    return page


def cleaned(c):
    """ppa_fdwnew with nothing set up, as the fixtures leave it."""
    c.sql("DROP EXTENSION IF EXISTS postgres_fdw CASCADE", database=NEW_DB)


EMPTY = "servers 0, mappings 0, foreign tables 0, extension 0"
FORM = '<form id="foreign-import"'


def nothing_left(c):
    """For a failing case in ppa_fdwnew."""
    got = leftovers(c, NEW_DB)
    check(got == EMPTY, "left behind: " + got)


@test
def test_import_from_nothing(c):
    try:
        nothing_left(c)
        page = import_page(c, NEW_DB)
        check(FORM in page and 'value="new"' in page and "<noscript>" in page, "no form for a new connection")
        # Until the script turns it on: it is what keeps the form from being
        # submitted as a page, with the password, when there is no script
        submit = re.findall(r'<input type="submit"[^>]*>', page[page.index(FORM):])
        check(len(submit) == 1 and 'disabled="disabled"' in submit[0], "the submit button is on: %r" % submit)
        check('name="server_name"' not in page, "offers existing connections, but there are none")
        check('Only &quot;ppa&quot; can read these tables.' in page, "no hint about the role")
        fields = new_connection("t_nothing")
        answer = step(c, "tables", fields)
        check(ok(answer)["schemas"][0]["name"] == "public", "public is not first: %r" % answer)
        names = [t["name"] for t in answer["schemas"][0]["tables"]]
        check(names == sorted(names), "not sorted: %r" % names)
        kinds = {n: t["kind"] for n, t in listed(answer).items()}
        check(kinds.get("customers") == "table" and kinds.get("customer_names") == "view", "listed: %r" % kinds)

        chosen = [("customers", "table"), ("customer_names", "view")]
        sql = ok(step(c, "review", fields, chosen))["sql"]
        check(sql.startswith("BEGIN;\n") and sql.endswith("\nCOMMIT;"), "not one transaction: %s" % sql)
        for part in ("CREATE EXTENSION postgres_fdw", 'CREATE SERVER "t_nothing"', "password '********'",
                     'LIMIT TO ("customers", "customer_names")'):
            check(part in sql, "%r is not in the review: %s" % (part, sql))
        nothing_left(c)

        url = ok(step(c, "create", fields, chosen))["url"]
        check(url.startswith("tables.php?") and "imported=2" in url, "url is %r" % url)
        got = leftovers(c, NEW_DB)
        check(got == "servers 1, mappings 1, foreign tables 2, extension 1", "created: " + got)
        got = c.scalar("SELECT name FROM customers ORDER BY id", database=NEW_DB)
        check(got == "Remote Ana", "customers reads %r" % got)

        # As js/app.js loads it, the page asks for a new tree
        status, page = c._open(c.base + url, headers={"X-PPA-Partial": "1"})
        check('<p class="message" role="status">Imported 2 foreign tables.</p>' in page, "no message")
        check("ppa.reloadTree(" in page, "the tree is not reloaded")
        check("Foreign table (t_nothing)" in page, "the new tables are not in the list")
    finally:
        cleaned(c)


@test
def test_list_leaves_nothing(c):
    try:
        ok(step(c, "tables", new_connection("t_list")))
        nothing_left(c)
        before = leftovers(c, DB)
        ok(step(c, "tables", new_connection("t_list"), db=DB))
        check(leftovers(c, DB) == before, "left behind: %s, before %s" % (leftovers(c, DB), before))
    finally:
        cleaned(c)
        c.sql("DROP SERVER IF EXISTS t_list CASCADE", database=DB)


@test
def test_list_hides_unreadable(c):
    tables = listed(step(c, "tables", new_connection("t_hidden")))
    check("secret" not in tables, "a table the login can't read is listed")
    check(tables.get("mv_secret", {}).get("kind") == "matview", "mv_secret: %r" % tables.get("mv_secret"))
    check(tables.get("mv_open", {}).get("kind") == "matview", "mv_open: %r" % tables.get("mv_open"))


@test
def test_list_marks_taken_names(c):
    try:
        for sql in ("CREATE VIEW public.customers AS SELECT 1 AS x", "CREATE SEQUENCE public.customer_names",
                    "CREATE TABLE public.t_taken (id int)", "CREATE INDEX moods ON public.t_taken (id)"):
            c.sql(sql, database=NEW_DB)
        tables = listed(step(c, "tables", new_connection("t_taken")))
        for name, taken in (("customers", True), ("customer_names", True), ("moods", True), ("mv_open", False)):
            check(tables[name]["taken"] is taken, "%s: %r" % (name, tables[name]))
        nothing_left(c)
    finally:
        for sql in ("DROP VIEW IF EXISTS public.customers", "DROP SEQUENCE IF EXISTS public.customer_names",
                    "DROP TABLE IF EXISTS public.t_taken"):
            c.sql(sql, database=NEW_DB)


@test
def test_import_existing_connection(c):
    fields = {"mode": "existing", "server_name": "crm_server"}
    before = leftovers(c, DB)
    try:
        page = import_page(c, DB)
        check('<option value="crm_server" data-mapped="1">crm_server (ppa_remote @ db:5432)</option>' in page,
              "crm_server is not offered")
        check('value="new"' in page, "a new connection is not offered")
        check("customers" in listed(step(c, "tables", fields, db=DB)), "customers is not listed")
        sql = ok(step(c, "review", fields, [("customers", "table")], db=DB))["sql"]
        check("CREATE" not in sql and "password" not in sql, "sets up what is there: %s" % sql)
        url = ok(step(c, "create", fields, [("customers", "table")], db=DB))["url"]
        check("imported=1" in url, "url is %r" % url)
        status, page = c._open(c.base + url)
        check('role="status">Imported 1 foreign table.</p>' in page, "no message about one table")
        got = c.scalar("SELECT name FROM public.customers ORDER BY id", database=DB)
        check(got == "Remote Ana", "customers reads %r" % got)
    finally:
        c.sql("DROP FOREIGN TABLE IF EXISTS public.customers", database=DB)
    check(leftovers(c, DB) == before, "now %s, before %s" % (leftovers(c, DB), before))


MAPPINGS = """SELECT string_agg(usename, ',' ORDER BY usename) FROM pg_catalog.pg_user_mappings
    WHERE srvname = 'crm_server'"""


@test
def test_import_existing_without_mapping(c):
    dev = login_as(c, "fdw_dev", "fdw-dev")
    fields = {"mode": "existing", "server_name": "crm_server"}
    before = leftovers(c, DB)
    try:
        page = import_page(dev, DB)
        check(FORM in page and '<option value="crm_server" data-mapped="0">' in page, "crm_server is not offered")
        check('value="new"' not in page and 'name="host"' not in page, "a new connection is offered")
        check("GRANT USAGE ON FOREIGN DATA WRAPPER postgres_fdw" in page, "no hint about the wrapper")
        refused(step(dev, "tables", new_connection("t_dev"), db=DB), "connection",
                "GRANT USAGE ON FOREIGN DATA WRAPPER postgres_fdw")
        refused(step(dev, "tables", fields, db=DB), "connection", "Enter the user.")
        check(leftovers(c, DB) == before, "left behind: " + leftovers(c, DB))

        fields.update(user=READER, password=READER_PASSWORD)
        check("customers" in listed(step(dev, "tables", fields, db=DB)), "customers is not listed")
        check(c.scalar(MAPPINGS, database=DB) == "ppa", "listing the tables left a mapping")
        ok(step(dev, "create", fields, [("customers", "table")], db=DB))
        got = c.scalar(MAPPINGS, database=DB)
        check(got == "fdw_dev,ppa", "mappings of crm_server: %r" % got)
        got = dev.scalar("SELECT name FROM public.customers ORDER BY id", database=DB)
        check(got == "Remote Ana", "customers reads %r" % got)
    finally:
        c.sql("DROP FOREIGN TABLE IF EXISTS public.customers", database=DB)
        c.sql("DROP USER MAPPING IF EXISTS FOR fdw_dev SERVER crm_server", database=DB)
    check(leftovers(c, DB) == before, "now %s, before %s" % (leftovers(c, DB), before))


def refused_everywhere(c, fields, tables, at_create, *texts):
    """Listing and creating both fail over this connection; nothing is left."""
    try:
        refused(step(c, "tables", fields), "connection", *texts)
        nothing_left(c)
        refused(step(c, "create", fields, tables), at_create, *texts)
        nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_wrong_password(c):
    refused_everywhere(c, new_connection("t_wrong", password="Wrong-pw-9471"), [("customers", "table")],
                       "connection", "password authentication failed")


@test
def test_import_unknown_host(c):
    refused_everywhere(c, new_connection("t_host", host="no-such-host.invalid"), [("customers", "table")],
                       "connection", "no-such-host.invalid")


@test
def test_import_missing_type(c):
    try:
        refused(step(c, "create", new_connection("t_type"), [("customers", "table"), ("moods", "table")]),
                "tables", "mood", "moods")
        nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_name_collision(c):
    try:
        ok(step(c, "create", new_connection("t_twice"), [("customers", "table")]))
        before = leftovers(c, NEW_DB)
        fields = {"mode": "existing", "server_name": "t_twice"}
        refused(step(c, "create", fields, [("customers", "table")]), "tables", "customers")
        # A connection name that is in use
        refused(step(c, "create", new_connection("t_twice"), [("mv_open", "matview")]), "connection", "t_twice")
        check(leftovers(c, NEW_DB) == before, "now %s, before %s" % (leftovers(c, NEW_DB), before))
        got = c.scalar("SELECT name FROM public.customers ORDER BY id", database=NEW_DB)
        check(got == "Remote Ana", "the first import reads %r" % got)
    finally:
        cleaned(c)


@test
def test_import_unreadable_matview(c):
    try:
        refused(step(c, "create", new_connection("t_mv"), [("customers", "table"), ("mv_secret", "matview")]),
                "tables", "mv_secret", "permission denied")
        nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_partition(c):
    version = int(c.scalar("SELECT current_setting('server_version_num')", database=NEW_DB))
    if version < 100000:
        return
    try:
        answer = step(c, "create", new_connection("t_parts"), [("customers", "table"), ("parts_1", "table")])
        if version >= 140000:
            check("imported=2" in ok(answer)["url"], "answer: %r" % answer)
        else:
            check("customers" not in refused(answer, "tables", '"parts_1"'), "names customers too: %r" % answer)
            nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_odd_names(c):
    schema, table = 'Odd "S"', 'Order "x"'
    try:
        fields = new_connection('t_odd "c"')
        check(table in listed(step(c, "tables", fields), schema), "%s is not listed" % table)
        ok(step(c, "create", fields, [(table, "table")], remote_schema=schema))
        got = c.scalar('SELECT "Full Name" FROM public."Order ""x"""', database=NEW_DB)
        check(got == "Odd One", "the table reads %r" % got)
    finally:
        cleaned(c)


@test
def test_import_password_with_quotes(c):
    password = "it's a \\ pass"
    fields = new_connection("t_quotes", user="fdw_odd", password=password)
    try:
        check("customers" in listed(step(c, "tables", fields)), "customers is not listed")
        sql = ok(step(c, "review", fields, [("customers", "table")]))["sql"]
        check("password '********'" in sql, "the password is not masked: %s" % sql)
        check("it's" not in sql and "it''s" not in sql, "the password is in the review: %s" % sql)
        ok(step(c, "create", fields, [("customers", "table")]))
        got = c.scalar("SELECT name FROM public.customers ORDER BY id", database=NEW_DB)
        check(got == "Remote Ana", "customers reads %r" % got)
    finally:
        cleaned(c)


@test
def test_import_many_tables(c):
    n = 1100
    try:
        c.sql("""DO $$ BEGIN
            CREATE SCHEMA many;
            FOR i IN 1..%d LOOP EXECUTE 'CREATE TABLE many.t' || i || ' (id int)'; END LOOP;
            GRANT USAGE ON SCHEMA many TO %s;
            GRANT SELECT ON ALL TABLES IN SCHEMA many TO %s;
        END $$""" % (n, READER, READER), database=REMOTE_DB)
        fields = new_connection("t_many")
        tables = listed(step(c, "tables", fields), "many")
        check(len(tables) == n, "%d tables are listed" % len(tables))
        url = ok(step(c, "create", fields, [(t, "table") for t in tables], remote_schema="many"))["url"]
        check("imported=%d" % n in url, "url is %r" % url)
    finally:
        # First, so that nothing that goes wrong in ppa_fdwnew leaves it behind
        c.sql("DROP SCHEMA IF EXISTS many CASCADE", database=REMOTE_DB)
        cleaned(c)
    got = c.scalar("SELECT count(*) FROM pg_catalog.pg_namespace WHERE nspname = 'many'", database=REMOTE_DB)
    check(got == "0", "cleanup: the schema is still there")


def app_log():
    r = subprocess.run(["docker", "compose", "-f", COMPOSE_FILE, "logs", "--no-log-prefix", "app"],
                       capture_output=True, timeout=120)
    check(r.returncode == 0, "docker compose logs failed: %s" % r.stderr.decode("utf-8", "replace")[-300:])
    out = (r.stdout + r.stderr).decode("utf-8", "replace")
    check("foreign_import.php" in out, "this is not the log of the tested app")
    return out


@test
def test_import_password_never_shown(c):
    wrong = "Wrong-pw-9471"
    seen = []  # (what, headers and body) of every answer

    class Recorder(Client):
        def _open(self, url, body=None, headers=None):
            status, page = super()._open(url, body, headers)
            seen.append((url, "%s %r %s" % (self.final_url, self.headers, page)))
            return status, page

    r = Recorder(c.base, c.server)
    r.login("ppa", "ppa")
    chosen = [("customers", "table")]
    try:
        import_page(r, NEW_DB)
        for fields in (new_connection("t_never", host="no-such-host.invalid"),
                       new_connection("t_never", dbname="no_such_db"),
                       new_connection("t_never", password=wrong),
                       new_connection("t_never", port=READER_PASSWORD, sslmode=READER_PASSWORD),
                       new_connection("t_never", new_name="")):
            for action in ("tables", "create"):
                refused(step(r, action, fields, chosen), "connection")
        fields = new_connection("t_never")
        refused(step(r, "create", fields, [("moods", "table")]), "tables")
        refused(step(r, "create", fields, [("no_such_table", "table")]), "tables")
        ok(step(r, "tables", fields))
        ok(step(r, "review", fields, chosen))
        # Posted without an action (no script), the page comes back empty
        r.post("foreign_import.php", dict(fields, server=c.server, database=NEW_DB, schema="public"))
        check(FORM in seen[-1][1], "no form")
        check("t_never" not in seen[-1][1], "the form comes back filled in")
        # A session that isn't logged in to the server any more: the login page
        expired = Recorder(c.base, c.server)
        expired.get("intro.php")
        expired.post("foreign_import.php", dict(fields, action="create", server=c.server, database=NEW_DB, schema="public"))
        check("loginUsername" in seen[-1][1], "no login page")
        url = ok(step(r, "create", fields, chosen))["url"]
        r._open(r.base + url)
        import_page(r, NEW_DB)
        r.get("history.php", server=c.server, database=NEW_DB)
        status, page = r.get("vault_admin.php", action="audit")
        check(status == 200 and "vault-actor" in page, "no audit page (HTTP %s)" % status)
        seen.append(("the app's log", app_log()))
        for what, text in seen:
            for password in (READER_PASSWORD, wrong):
                check(password not in text, "%s contains the password %s" % (what, password))
    finally:
        cleaned(c)


NO_EXTENSION = ("This database does not have the postgres_fdw extension, and it could not be added; "
                "the reason is below. If your role lacks the rights, ask an administrator to run: CREATE EXTENSION postgres_fdw; "
                "GRANT USAGE ON FOREIGN DATA WRAPPER postgres_fdw TO your role")


@test
def test_import_says_why_there_is_no_extension(c):
    # As on a standby: it isn't the role that keeps the extension out
    c.sql("ALTER DATABASE %s SET default_transaction_read_only = on" % NEW_DB, database="postgres")
    try:
        text = "cannot execute CREATE EXTENSION in a read-only transaction"
        page = import_page(c, NEW_DB)
        check(NO_EXTENSION in html.unescape(page) and text in page, "the page does not say why")
        refused(step(c, "tables", new_connection("t_standby")), "connection", NO_EXTENSION, text)
    finally:
        c.sql("ALTER DATABASE %s RESET default_transaction_read_only" % NEW_DB, database="postgres")
    nothing_left(c)
    check(FORM in import_page(c, NEW_DB), "cleanup: the database is still read-only")


@test
def test_import_rights(c):
    dev = login_as(c, "fdw_dev", "fdw-dev")
    for db, schema, text in (
            (DB, "locked", 'You need the CREATE privilege on schema "locked" to import tables into it.'),
            (NEW_DB, "public", NO_EXTENSION)):
        page = import_page(dev, db, schema)
        check(text in html.unescape(page), "%s: no message" % db)
        check(("permission denied to create extension &quot;postgres_fdw&quot;" in page) == (db == NEW_DB), "%s: what PostgreSQL says" % db)
        check(FORM not in page, "%s: the form is there" % db)
        before = leftovers(c, db)
        refused(step(dev, "create", new_connection("t_rights"), [("customers", "table")], db=db, schema=schema),
                "connection", text)
        check(leftovers(c, db) == before, "%s: now %s, before %s" % (db, leftovers(c, db), before))
    # Rights on the schema are needed for an existing connection too
    refused(step(dev, "create", {"mode": "existing", "server_name": "crm_server", "user": READER,
                                 "password": READER_PASSWORD}, [("customers", "table")], db=DB, schema="locked"),
            "connection", "CREATE privilege")


@test
def test_import_picker_has_no_credentials(c):
    user, password, label = "vault_rot", "Rot-pass-1", "picker-" + uuid.uuid4().hex[:8]
    other = c.server + ":ppa_other"
    # The same person, logged in to a second server with a login they save
    saver = Client(c.base, other)
    saver.opener = c.opener
    status, page = saver.login(user, password, extra={"loginSave": "on", "loginSaveLabel": label})
    check(status == 200 and "loginUsername" not in page, "login as %s failed" % user)
    try:
        page = import_page(c, NEW_DB)
        check('data-host="db" data-port="5432" data-sslmode="allow" data-dbname=""' in page, "Test is not offered")
        check('data-host="db" data-port="5432" data-sslmode="allow" data-dbname="ppa_other"' in page,
              "the per-database server is not offered")
        for secret in (user, password, label):
            check(secret not in page, "the page has %r" % secret)
        options = re.search(r'<select id="app_server">(.*?)</select>', page, re.S)
        check(options, "no picker, or it has a name")
        names = [html.unescape(n) for n in re.findall(r">([^<]+)</option>", options.group(1))]
        check(len(names) >= 4 and names == sorted(names), "not sorted by name: %r" % names)
        for attributes in re.findall(r"<option ([^>]*data-[^>]*)>", options.group(1)):
            names = re.findall(r"([a-z-]+)=", attributes)
            check(names == ["data-host", "data-port", "data-sslmode", "data-dbname"], "an option has %r" % names)
    finally:
        page = html.unescape(saver.get("vault.php")[1])
        row = re.search(r'<td class="vault-label">%s</td>.*?vault\.php\?action=rename&id=([0-9a-f-]{36})' % label, page, re.S)
        if row:
            saver.post("vault.php", {"action": "dodelete", "id": row.group(1)})
    # Not in finally: that would hide what the test itself found
    check(row, "cleanup: the saved login is not listed")
    check(label not in saver.get("vault.php")[1], "cleanup: the saved login is still there")


POOLED_HINT = "Servers behind PgBouncer are not listed. Use the direct address of the PostgreSQL server."


@test
def test_import_picker_leaves_out_pgbouncer(c):
    key = "fdw-pooled"
    offered = 'data-host="db" data-port="5432" data-sslmode="disable" data-dbname=""'
    vault.drop_servers(key)
    try:
        vault.add_server(c, key)
        # The login keeps the server's settings of that moment in the session
        other = Client(c.base, "db:5432:disable")
        other.opener = c.opener
        status, page = other.login("ppa", "ppa")
        check(status == 200 and "loginUsername" not in page, "login on the added server failed")
        page = import_page(c, NEW_DB)
        check(offered in page and POOLED_HINT not in page, "without PgBouncer it is not offered, or there is a hint")

        vault.srv_post(c, "save", vault.server_fields(key, pgbouncer="1"), key=key)
        page = import_page(c, NEW_DB)
        check("Name of " + key not in re.search(r'<select id="app_server">.*?</select>', page, re.S).group(0)
              and offered not in page, "a server behind PgBouncer is offered")
        check(POOLED_HINT in page, "no hint about it")
        check('data-host="db" data-port="5432" data-sslmode="allow" data-dbname=""' in page, "Test is not offered")
    finally:
        vault.drop_servers(key)


SHARED_NOTE = ("You are using a shared login: everyone it is shared with can use this connection "
               "and read this password.")


@test
def test_import_shared_login_note(c):
    def login_part(page):
        m = re.search(r'<div id="fi-login"([^>]*)>(.*?)<input type="submit"', page, re.S)
        check(m, "no fields for the login")
        return m.group(1), html.unescape(m.group(2))

    # The page of someone with a login of their own
    check(SHARED_NOTE not in html.unescape(import_page(c, NEW_DB)), "the note is there without a shared login")
    # A new connection, and an existing one that this role has no login for
    for user, password, db in (("ppa", "ppa", NEW_DB), ("fdw_dev", "fdw-dev", DB)):
        name = vault.uniq("fdw-shared")
        cid = vault.make_shared(name, user, password, "test", "postgres", [("user", name, None)])
        try:
            s = Client(c.base, c.server, identity=(name, ""))
            status, page = vault.use_saved(s, cid, c.server, "postgres")
            check(status == 200 and "loginUsername" not in page, "%s: the shared login didn't log in" % user)
            attributes, fields = login_part(import_page(s, db))
            check("hidden" not in attributes and SHARED_NOTE in fields, "%s: no note at the password" % user)
        finally:
            vault.vault_php('$db->prepare("DELETE FROM credentials WHERE id = ?")->execute(array(%s));' % vault.php_str(cid))


@test
def test_import_actions_need_post(c):
    fields = dict(new_connection("t_get"), server=c.server, database=NEW_DB, schema="public",
                  remote_schema="public", tables='[{"name": "customers", "kind": "table"}]')
    # A password in a URL would be in the web server's log
    del fields["password"]
    try:
        for action in ("tables", "review", "create"):
            status, body = c.get("foreign_import.php", action=action, **fields)
            check(status == 200, "%s answered HTTP %s" % (action, status))
            refused(json.loads(body), "connection", "import page")
            nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_bad_tables(c):
    try:
        for tables in ("", "x", "null", '"customers"', "[]", '["customers"]', '[{"name": "customers"}]',
                       '[{"name": ["customers"], "kind": "table"}]'):
            for action in ("review", "create"):
                refused(step(c, action, dict(new_connection("t_bad"), tables=tables, remote_schema="public")), "tables")
        nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_unknown_schema(c):
    text = 'The schema "no_such_schema" does not exist.'
    page = import_page(c, NEW_DB, "no_such_schema")
    check(text in html.unescape(page) and "CREATE privilege" not in page, "no message about the schema")
    check(FORM not in page, "the form is there")
    try:
        for action in ("tables", "create"):
            answer = step(c, action, new_connection("t_schema"), [("customers", "table")], schema="no_such_schema")
            refused(answer, "connection", text)
        nothing_left(c)
    finally:
        cleaned(c)


@test
def test_import_link(c):
    page = page_of(c, "tables.php", subject="schema")
    m = re.search(r'<a href="(foreign_import\.php\?[^"]*)"\s*>Import foreign tables</a>', page)
    check(m, "no link")
    status, page = c._open(c.base + html.unescape(m.group(1)))
    check(status == 200 and FORM in page, "the link does not lead to the page (HTTP %s)" % status)


def main(base, schema_base, server, only=""):
    global SCHEMA_BASE
    SCHEMA_BASE = schema_base
    failures = 0
    for fn in TESTS:
        if only not in fn.__name__:
            continue
        c = Client(base, server)
        try:
            status, page = c.login("ppa", "ppa")
            check(status == 200 and "loginUsername" not in page, "login failed (HTTP %s)" % status)
            fn(c)
            print("ok    " + fn.__name__)
        except Failure as e:
            failures += 1
            print("FAIL  %s: %s" % (fn.__name__, e))
        except Exception:
            failures += 1
            print("FAIL  %s: error\n%s" % (fn.__name__, traceback.format_exc()))
    print("%d failures" % failures)
    return 1 if failures else 0


if __name__ == "__main__":
    if len(sys.argv) < 4:
        sys.exit(__doc__)
    sys.exit(main(*sys.argv[1:5]))
