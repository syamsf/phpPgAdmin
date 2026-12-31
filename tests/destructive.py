#!/usr/bin/env python3
"""
What the confirmations of destructive actions say, checked against what then
happens; and that opening a link never destroys anything.

    python3 tests/destructive.py http://127.0.0.1:8080 db:5432:allow ppa ppa [test ...]
"""

import html
import re
import sys
import traceback

from security import Client, Failure, check

DB = "ppa_test"
NS = "ppa_danger"
TESTS = []

SETUP = """
DROP SCHEMA IF EXISTS {ns} CASCADE; DROP SCHEMA IF EXISTS {ns}_other CASCADE;
CREATE SCHEMA {ns}; CREATE SCHEMA {ns}_other; SET search_path = {ns};
CREATE TABLE customer (id serial PRIMARY KEY, name text, parent int REFERENCES customer ON DELETE SET NULL);
CREATE TABLE orders (id serial PRIMARY KEY, customer_id int REFERENCES customer ON DELETE CASCADE);
CREATE TABLE {ns}_other."Items <b>" (id int, order_id int REFERENCES orders ON DELETE CASCADE);
CREATE TABLE notes (id int, customer_id int REFERENCES customer ON DELETE SET NULL);
INSERT INTO customer (name) SELECT 'c' || g FROM generate_series(1, 5) g;
INSERT INTO orders (customer_id) SELECT 1 + g % 5 FROM generate_series(1, 50) g;
INSERT INTO {ns}_other."Items <b>" SELECT g, g FROM generate_series(1, 50) g;
INSERT INTO notes SELECT g, 1 + g % 5 FROM generate_series(1, 10) g;
CREATE TABLE lone (id int);
CREATE TABLE a (id int); CREATE TABLE b (id int); CREATE VIEW vb AS SELECT * FROM b; CREATE VIEW vvb AS SELECT * FROM vb;
CREATE TABLE base (id int); CREATE TABLE child () INHERITS (base);
CREATE TYPE mood AS ENUM ('x'); CREATE TABLE uses_mood (id int, m mood);
CREATE FUNCTION f(int) RETURNS int LANGUAGE sql IMMUTABLE AS 'SELECT $1'; CREATE VIEW vf AS SELECT f(1) AS n;
CREATE DOMAIN dom AS int; CREATE TABLE uses_dom (d dom);
ANALYZE orders;
"""


def test(fn):
    TESTS.append(fn)
    return fn


def text(page):
    page = re.sub(r"<script.*?</script>", "", page, flags=re.S)
    return re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", page))).strip()


def lists(page):
    """{title: [lines]} of what goes along"""
    found = {}
    for title, items in re.findall(r'<div class="ppa-effects"><p>(.*?)</p>\s*<ul>(.*?)</ul>', page, re.S):
        found[html.unescape(title)] = [html.unescape(i) for i in re.findall(r"<li>(.*?)</li>", items, re.S)]
    return found


def starting(found, start):
    return next((v for k, v in found.items() if k.startswith(start)), [])


def params(c, **extra):
    return dict(server=c.server, database=DB, schema=NS, **extra)


def get(c, path, **extra):
    status, page = c.get(path, **params(c, **extra))
    check(status == 200, "%s: HTTP %s" % (path, status))
    check("SQL error" not in page, "%s: SQL error: %s" % (path, text(page)[-400:]))
    return page


def post(c, path, data):
    return c.post(path, dict(params(c), **data))[1]


def n(c, sql):
    return int(c.scalar(sql))


def exists(c, name):
    return n(c, "SELECT count(*) FROM pg_class WHERE relname = '%s' AND relnamespace = '%s'::regnamespace" % (name, NS)) == 1


def anyway(page):
    return starting(lists(page), "This also drops")


def cascade(page):
    return starting(lists(page), "Other objects depend")


@test
def test_empty_names_linked_tables(c):
    page = get(c, "tables.php", action="confirm_empty", table="customer")
    found = lists(page)
    check(starting(found, "Rows linked to it are deleted") == [NS + ".orders (about 50 rows in all)", NS + "_other.Items <b>"],
          "deleted: %s" % found)
    check(starting(found, "Rows linked to it stay but lose") == [NS + ".notes"], "set null: %s" % found)
    check("Items <b>" not in page, "names are escaped")
    post(c, "tables.php", dict(action="empty", table="customer", empty="Empty"))
    check(n(c, "SELECT count(*) FROM %s.orders" % NS) == 0, "orders are really gone")
    check(n(c, 'SELECT count(*) FROM %s_other."Items <b>"' % NS) == 0, "their items too")
    check(n(c, "SELECT count(*) FROM %s.notes WHERE customer_id IS NULL" % NS) == 10, "notes lost their link")


@test
def test_empty_names_children(c):
    check(starting(lists(get(c, "tables.php", action="confirm_empty", table="base")), "This includes") == [NS + ".child"], "child table")
    check(not lists(get(c, "tables.php", action="confirm_empty", table="lone")), "nothing to say about a table on its own")


@test
def test_empty_with_a_key_circle(c):
    c.sql("ALTER TABLE {0}.customer ADD best int REFERENCES {0}.orders ON DELETE CASCADE".format(NS))
    found = lists(get(c, "tables.php", action="confirm_empty", table="customer"))
    check(len(starting(found, "Rows linked to it are deleted")) == 2, "each table once: %s" % found)


@test
def test_delete_row_names_linked_tables(c):
    page = get(c, "display.php", action="confdelrow", subject="table", table="customer", page=1, strings="collapsed", **{"key[id]": 1})
    found = lists(page)
    check(starting(found, "Rows linked to this one are deleted") == [NS + ".orders", NS + "_other.Items <b>"], "deleted: %s" % found)
    check(starting(found, "Rows linked to this one stay but lose") == [NS + ".customer", NS + ".notes"], "set null: %s" % found)
    fields = {k: html.unescape(v) for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', page)}
    fields["yes"] = "Delete"
    check("Row deleted" in c.post("display.php", fields)[1], "the row is deleted")
    check(n(c, "SELECT count(*) FROM %s.orders" % NS) == 40, "and its orders")


@test
def test_drop_table_lists_what_depends(c):
    page = get(c, "tables.php", action="confirm_drop", table="b")
    check(anyway(page) == [], "nothing goes anyway: %s" % lists(page))
    check(cascade(page) == ["view vb", "view vvb"], "both views: %s" % lists(page))
    page = get(c, "tables.php", action="confirm_drop", table="customer")
    check(anyway(page) == [], "its own index, key and sequence are no news: %s" % lists(page))
    check(len(cascade(page)) == 2 and all("constraint" in x for x in cascade(page)), "the keys of other tables: %s" % lists(page))
    check("Nothing else depends on it." in get(c, "tables.php", action="confirm_drop", table="lone"), "says so when nothing does")


@test
def test_drop_partitioned_table_names_partitions(c):
    if n(c, "SELECT current_setting('server_version_num')::int") < 100000:
        return
    c.sql("CREATE TABLE {0}.par (id int) PARTITION BY RANGE (id); "
          "CREATE TABLE {0}.par_1 PARTITION OF {0}.par FOR VALUES FROM (0) TO (100)".format(NS))
    page = get(c, "tables.php", action="confirm_drop", table="par")
    check(anyway(page) == ["table par_1"], "the partition goes without CASCADE: %s" % lists(page))
    check(cascade(page) == [], "nothing for CASCADE: %s" % lists(page))
    check("Table dropped" in post(c, "tables.php", dict(action="drop", drop="Drop", table="par")), "dropped")
    check(not exists(c, "par_1"), "the partition is really gone")


@test
def test_drop_schema_lists_contents(c):
    page = get(c, "schemas.php", action="drop", nsp=NS)
    lines = starting(lists(page), "The schema is not empty")
    check(len(lines) == 11 and re.match(r"and \d+ more$", lines[-1]), "ten lines and the rest: %s" % lines)
    check(any("orders (about 50 rows)" in x for x in lines) and all(x.startswith("table") for x in lines[:-1]), "tables first: %s" % lines)
    m = re.search(r"In all: (\d+) tables, (\d+) views and (\d+) other objects", text(page))
    check(m and (int(m.group(1)), int(m.group(2))) == (10, 3), "totals: %s" % (m and m.group(0)))
    check("About 50 rows, not counting" in text(page), "estimated rows of the analyzed tables")
    c.sql("CREATE SCHEMA %s_empty" % NS)
    try:
        check("The schema is empty." in get(c, "schemas.php", action="drop", nsp=NS + "_empty"), "says when it is empty")
    finally:
        post(c, "schemas.php", dict(action="drop", drop="Drop", nsp=NS + "_empty"))


@test
def test_other_drops_list_what_depends(c):
    oid = c.scalar("SELECT '%s.f(int)'::regprocedure::oid" % NS)
    for path, args, expect in (
        ("types.php", dict(type="mood"), "column m of table uses_mood"),
        ("domains.php", dict(domain="dom"), "column d of table uses_dom"),
        ("functions.php", dict(function="f(int)", function_oid=oid), "view vf"),
        ("views.php", dict(view="vb"), "view vvb"),
        ("sequences.php", dict(sequence="customer_id_seq"), "default value for column id of table customer"),
        ("tblproperties.php", dict(table="b", column="id"), "view vb"),
        ("constraints.php", dict(table="customer", constraint="customer_pkey", type="p"), "constraint orders_customer_id_fkey on table orders"),
    ):
        page = get(c, path, action="confirm_drop", **args)
        # PostgreSQL 9.6 and 10 word a column and a default the other way round
        lines = [re.sub(r"^table (\S+) column (\S+)$", r"column \2 of table \1", x) for x in cascade(page)]
        lines = [re.sub(r"^default for table (\S+) column (\S+)$", r"default value for column \2 of table \1", x) for x in lines]
        check(expect in lines, "%s: %s" % (path, lists(page)))


@test
def test_all_drop_pages_open(c):
    """Every other confirmation with a CASCADE box: no SQL error."""
    shop = lambda path, **a: c.get(path, server=c.server, database=DB, schema="shop", **a)[1]
    for path, args in (
        ("indexes.php", dict(action="confirm_drop_index", table="orders", index="orders_customer_idx")),
        ("triggers.php", dict(action="confirm_drop", table="orders", trigger="orders_touch")),
        ("rules.php", dict(action="confirm_drop", subject="rule", table="orders", rule="orders_no_delete", reltype="table")),
        ("aggregates.php", dict(action="confirm_drop", aggrname="my_sum", aggrtype="integer")),
        ("operators.php", dict(action="confirm_drop", operator="===", operator_oid=c.scalar("SELECT oid FROM pg_operator WHERE oprname = '==='"))),
        ("fulltext.php", dict(action="dropconfig", ftscfg="simple_en")),
        ("domains.php", dict(action="confirm_drop_con", domain="email", constraint="email_check")),
    ):
        page = shop(path, **args)
        check("SQL error" not in page and ("Nothing else depends on it." in page or lists(page)), "%s: %s" % (path, text(page)[-300:]))


@test
def test_drop_database_says_everything(c):
    page = c.get("all_db.php", action="confirm_drop", subject="database", server=c.server, database="ppa_other", dropdatabase="ppa_other")[1]
    check(re.search(r"Everything in it is deleted: all schemas, tables and rows \(\d+ [kMG]?B\)", text(page)), text(page)[-300:])


@test
def test_sequence_changes_ask_first(c):
    value = lambda: n(c, "SELECT last_value FROM %s.customer_id_seq" % NS)
    for action, after in (("reset", 1), ("restart", 1), ("nextval", 6)):
        c.sql("SELECT setval('%s.customer_id_seq', 5)" % NS)
        page = get(c, "sequences.php", action=action, sequence="customer_id_seq")
        check(value() == 5, "%s: a link changes nothing" % action)
        check("It is at 5 now" in text(page), "%s: says where it is" % action)
        promised = re.search(r"the next value will be (\d+)", text(page))
        check(("duplicate IDs" in page) == (action != "nextval"), "%s: warns about duplicates" % action)
        post(c, "sequences.php", dict(action=action, sequence="customer_id_seq", cancel="Cancel"))
        check(value() == 5, "%s: Cancel changes nothing" % action)
        post(c, "sequences.php", dict(action=action, sequence="customer_id_seq", yes="Yes"))
        check(value() == after, "%s: the button does it, now %s" % (action, value()))
        if action != "nextval":
            check(n(c, "SELECT nextval('%s.customer_id_seq')" % NS) == int(promised.group(1)), "%s: the promised next value" % action)


@test
def test_reindex_asks_first(c):
    page = get(c, "indexes.php", action="reindex", table="customer", index="customer_pkey")
    check("Reindex complete" not in page and "have to wait" in page, "a link asks")
    page = post(c, "indexes.php", dict(action="reindex", table="customer", index="customer_pkey", yes="Reindex"))
    check("Reindex complete" in page, "the button does it")


@test
def test_links_never_drop(c):
    c.sql("DROP ROLE IF EXISTS ppa_danger_role; CREATE ROLE ppa_danger_role")
    role = lambda: n(c, "SELECT count(*) FROM pg_roles WHERE rolname = 'ppa_danger_role'")
    for path, args in (("users.php", dict(username="ppa_danger_role")), ("roles.php", dict(rolename="ppa_danger_role"))):
        c.get(path, server=c.server, action="drop", drop="Drop", **args)
        check(role() == 1, "%s dropped a role from a link" % path)
    c.get("tablespaces.php", server=c.server, action="drop", tablespace="pg_default", drop="Drop")
    check("SQL error" not in c.get("tablespaces.php", server=c.server, action="drop", tablespace="no_such")[1], "tablespaces.php tried to drop")
    get(c, "types.php", action="drop", type="mood", drop="Drop")
    get(c, "operators.php", action="drop", operator_oid="1", drop="Drop")
    check(n(c, "SELECT count(*) FROM pg_type WHERE typname = 'mood' AND typnamespace = '%s'::regnamespace" % NS) == 1, "type is still there")
    c.post("users.php", dict(server=c.server, action="drop", username="ppa_danger_role", drop="Drop"))
    check(role() == 0, "the form's button still drops")


@test
def test_failed_multiple_drop_says_so(c):
    page = post(c, "tables.php", {"action": "drop", "drop": "Drop", "table[]": ["a", "b"]})
    check("Nothing was dropped." in page and "Table dropped" not in page, "says that nothing was dropped")
    check('class="message error"' in page, "as an error")
    check(exists(c, "a") and exists(c, "b"), "both are still there")
    page = post(c, "tables.php", {"action": "drop", "drop": "Drop", "table[]": ["a", "lone"]})
    check(page.count("Table dropped") == 2 and not exists(c, "a") and not exists(c, "lone"), "a good one still works")


TRUTH = """
SET search_path = {ns};
CREATE FUNCTION can_drop(what text) RETURNS boolean LANGUAGE plpgsql AS $f$
BEGIN
    EXECUTE 'DROP ' || what;
    RAISE EXCEPTION 'undo it';
EXCEPTION WHEN OTHERS THEN
    RETURN SQLERRM = 'undo it';
END $f$;
CREATE TYPE lonely AS ENUM ('x');
CREATE TYPE inner_e AS ENUM ('x'); CREATE TYPE addr AS (m inner_e); CREATE TABLE person (x addr);
CREATE TYPE arr_e AS ENUM ('x'); CREATE DOMAIN arr_d AS arr_e[];
CREATE MATERIALIZED VIEW mv AS SELECT * FROM a; CREATE VIEW on_mv AS SELECT * FROM mv;
CREATE SEQUENCE shared; CREATE TABLE uses_shared (id int DEFAULT nextval('shared'));
CREATE FUNCTION g(int) RETURNS int LANGUAGE sql IMMUTABLE AS 'SELECT $1'; CREATE INDEX lone_g ON lone (g(id));
CREATE TABLE selfref (id int PRIMARY KEY, up int REFERENCES selfref);
"""


@test
def test_claims_match_what_drop_does(c):
    page = c.sql(TRUTH.replace("{ns}", NS))
    check("SQL error" not in page, text(page)[-300:])
    objects = [("tables.php", "table", "TABLE", t) for t in ("a", "b", "base", "child", "customer", "orders", "notes", "lone", "person", "selfref", "uses_shared")]
    objects += [("views.php", "view", "VIEW", v) for v in ("vb", "vvb", "vf", "on_mv")]
    objects += [("sequences.php", "sequence", "SEQUENCE", q) for q in ("customer_id_seq", "shared")]
    objects += [("types.php", "type", "TYPE", t) for t in ("lonely", "mood", "inner_e", "addr", "arr_e")]
    objects += [("domains.php", "domain", "DOMAIN", d) for d in ("dom", "arr_d")]
    for path, param, kind, name in objects:
        page = get(c, path, action="confirm_drop", **{param: name})
        can = c.scalar("SELECT %s.can_drop('%s %s.%s')" % (NS, kind, NS, name)) in ("t", "TRUE", "true")
        says = "Nothing else depends on it." in page
        check(says == can, "%s %s: the page says %s, DROP %s" % (kind, name, lists(page) or "nothing depends", "works" if can else "is refused"))
    for name in ("f", "g"):
        oid = c.scalar("SELECT '%s.%s(int)'::regprocedure::oid" % (NS, name))
        page = get(c, "functions.php", action="confirm_drop", function=name, function_oid=oid)
        check(cascade(page) and "Nothing else" not in page, "function %s: %s" % (name, lists(page)))


@test
def test_schema_with_only_an_array_domain_is_not_empty(c):
    c.sql("CREATE DOMAIN %s_other.tags AS text[]; DROP TABLE %s_other.\"Items <b>\"" % (NS, NS))
    page = get(c, "schemas.php", action="drop", nsp=NS + "_other")
    check(starting(lists(page), "The schema is not empty") == ["type %s_other.tags" % NS], "%s" % lists(page))


@test
def test_schema_drop_names_what_is_outside(c):
    c.sql("CREATE VIEW {0}_other.report AS SELECT * FROM {0}.a; CREATE TABLE {0}_other.pay (id int, o int REFERENCES {0}.orders)".format(NS))
    page = get(c, "schemas.php", action="drop", nsp=NS)
    out = starting(lists(page), "Outside the schema")
    check(any("report" in x for x in out) and any("on table %s_other.pay" % NS in x for x in out), "outside: %s" % lists(page))
    check(not any(NS + "_other" in x for x in starting(lists(page), "The schema is not empty")), "and only there")


@test
def test_unknown_is_not_nothing(c):
    page = get(c, "domains.php", action="confirm_drop", domain="no_such")
    check("Could not find out" in page and "Nothing else" not in page, text(page)[-200:])


@test
def test_drop_column_names_children(c):
    c.sql("ALTER TABLE {0}.base ADD extra int; CREATE VIEW {0}.on_child AS SELECT extra FROM {0}.child".format(NS))
    page = get(c, "tblproperties.php", action="confirm_drop", table="base", column="extra")
    check(starting(lists(page), "The column is also dropped") == ["child"], "child: %s" % lists(page))
    check(cascade(page) == ["view on_child"], "the view on the child: %s" % lists(page))
    page = get(c, "tblproperties.php", action="confirm_drop", table="child", column="extra")
    check("can only be dropped there" in page and not lists(page), "inherited: %s" % text(page)[-200:])


@test
def test_two_keys_with_different_effects(c):
    c.sql("CREATE TABLE {0}.two (owner int REFERENCES {0}.customer ON DELETE CASCADE, editor int REFERENCES {0}.customer ON DELETE SET NULL)".format(NS))
    found = lists(get(c, "tables.php", action="confirm_empty", table="customer"))
    for title in ("Rows linked to it are deleted", "Rows linked to it stay but lose"):
        check(NS + ".two" in starting(found, title), "%s: %s" % (title, found))


@test
def test_cascade_stops_at_child_tables(c):
    c.sql("CREATE TABLE {0}.orders_child () INHERITS ({0}.orders)".format(NS))
    found = starting(lists(get(c, "tables.php", action="confirm_empty", table="customer")), "Rows linked to it are deleted")
    check(not any("orders_child" in x for x in found), "a key doesn't reach child tables: %s" % found)


@test
def test_parts_of_something_else(c):
    if n(c, "SELECT current_setting('server_version_num')::int") < 100000:
        return
    c.sql("CREATE TABLE {0}.ident (id int GENERATED ALWAYS AS IDENTITY); CREATE TABLE {0}.byk (k int) PARTITION BY RANGE (k)".format(NS))
    page = get(c, "sequences.php", action="confirm_drop", sequence="ident_id_seq")
    check("It is part of this" in page and "Nothing else" not in page, "identity: %s" % text(page)[-250:])
    page = get(c, "tblproperties.php", action="confirm_drop", table="byk", column="k")
    check("partitioned by this column" in page, "partition key: %s" % text(page)[-250:])


@test
def test_aggregates(c):
    c.sql("CREATE AGGREGATE {0}.cnt(*) (SFUNC = int8inc, STYPE = int8, INITCOND = '0'); CREATE VIEW {0}.uses_cnt AS SELECT {0}.cnt(*) AS n; "
          "CREATE AGGREGATE {0}.tot(int) (SFUNC = int4pl, STYPE = int)".format(NS))
    page = get(c, "aggregates.php", action="confirm_drop", aggrname="cnt", aggrtype="")
    check(cascade(page) == ["view uses_cnt"], "no arguments: %s" % lists(page))
    page = post(c, "aggregates.php", dict(action="drop", drop="Drop", aggrname="tot", aggrtype="integer"))
    check("Aggregate dropped" in page, "an aggregate of integers can be dropped: %s" % text(page)[-250:])


@test
def test_links_never_run_a_query_or_change_anything(c):
    q = dict(server=c.server, database=DB, what="dataonly", d_format="csv", output="show")
    c.get("dataexport.php", query="DELETE FROM %s.lone" % NS, **q)
    c.sql("INSERT INTO %s.lone VALUES (1)" % NS)
    for sql in ("DELETE FROM %s.lone" % NS, "DROP TABLE %s.lone" % NS):
        page = c.get("dataexport.php", query=sql, **q)[1]
        check("<form" in page and n(c, "SELECT count(*) FROM %s.lone" % NS) == 1, "a link ran " + sql)
        page = c.post("dataexport.php", dict(q, query=sql))[1]
        check("read-only transaction" in html.unescape(page) and n(c, "SELECT count(*) FROM %s.lone" % NS) == 1, "an export ran " + sql)
    page = c.post("dataexport.php", dict(q, query="WITH d AS (DELETE FROM %s.lone RETURNING id) SELECT * FROM d" % NS))[1]
    check(n(c, "SELECT count(*) FROM %s.lone" % NS) == 1, "a data-changing WITH ran again for its download")
    check("Ana" in c.post("dataexport.php", dict(q, query="SELECT name FROM shop.customer"))[1], "a SELECT still exports")
    get(c, "colproperties.php", action="properties", stage=2, table="lone", column="id", field="renamed", type="text", length="",
        array="", oldtype="integer", default="", olddefault="", comment="")
    check(n(c, "SELECT count(*) FROM pg_attribute WHERE attrelid = '%s.lone'::regclass AND attname = 'id'" % NS) == 1, "a link altered a column")
    c.sql("DROP ROLE IF EXISTS ppa_danger_g; DROP ROLE IF EXISTS ppa_danger_u; CREATE ROLE ppa_danger_g; CREATE ROLE ppa_danger_u")
    c.get("groups.php", server=c.server, action="add_member", group="ppa_danger_g", user="ppa_danger_u")
    members = n(c, "SELECT count(*) FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.roleid WHERE r.rolname = 'ppa_danger_g'")
    c.sql("DROP ROLE ppa_danger_g; DROP ROLE ppa_danger_u")
    check(members == 0, "a link added a group member")


@test
def test_schema_drop_takes_an_extension_along(c):
    c.sql("CREATE EXTENSION hstore SCHEMA {0}_other; CREATE TABLE {0}_other.has_h (h {0}_other.hstore); "
          "CREATE FUNCTION {0}.member() RETURNS int LANGUAGE sql AS 'SELECT 1'; ALTER EXTENSION hstore ADD FUNCTION {0}.member()".format(NS))
    out = starting(lists(get(c, "schemas.php", action="drop", nsp=NS)), "Outside the schema")
    check("extension hstore" in out and any("has_h" in x for x in out), "the extension and what uses it: %s" % out)


@test
def test_drop_column_reaches_a_diamond(c):
    c.sql("CREATE TABLE {0}.top (id int, a int); CREATE TABLE {0}.m1 () INHERITS ({0}.top); CREATE TABLE {0}.m2 () INHERITS ({0}.top); "
          "CREATE TABLE {0}.low () INHERITS ({0}.m1, {0}.m2); CREATE TABLE {0}.keeps (a int) INHERITS ({0}.top)".format(NS))
    page = get(c, "tblproperties.php", action="confirm_drop", table="top", column="a")
    check(sorted(starting(lists(page), "The column is also dropped")) == ["low", "m1", "m2"], "%s" % lists(page))
    post(c, "tblproperties.php", dict(action="drop", drop="Drop", table="top", column="a"))
    left = c.scalar("SELECT string_agg(c.relname, ',') FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid "
                    "WHERE a.attname = 'a' AND NOT a.attisdropped AND c.relname IN ('top', 'm1', 'm2', 'low', 'keeps')")
    check(left == "keeps", "still there in: %s" % left)


@test
def test_downloads_fail_loudly_and_stay_read_only(c):
    q = dict(server=c.server, database=DB, what="dataonly", d_format="csv", output="download")
    c.sql("INSERT INTO %s.lone VALUES (1)" % NS)
    page = c.post("dataexport.php", dict(q, query="SELECT nextval('%s.customer_id_seq')" % NS))[1]
    check("Export failed." in page and "read-only transaction" in html.unescape(page), "no empty file: %s" % text(page)[-250:])
    for sql in ("COMMIT; DELETE FROM %s.lone", "BEGIN; SELECT 1; COMMIT; DELETE FROM %s.lone", "SET TRANSACTION READ WRITE; DELETE FROM %s.lone",
                "SET LOCAL transaction_read_only = off; DELETE FROM %s.lone"):
        page = c.post("dataexport.php", dict(q, query=sql % NS))[1]
        check("Export failed." in page and n(c, "SELECT count(*) FROM %s.lone" % NS) == 1, "left the read-only transaction: " + sql)
    page = c.post("dataexport.php", dict(q, query="SET search_path = shop; SELECT name FROM customer"))[1]
    check("Ana" in page, "a SET search_path still works")


def cleanup(c):
    for ns in (NS, NS + "_other"):
        post(c, "schemas.php", dict(action="drop", drop="Drop", nsp=ns, cascade="on"))


def main(base, server, user, password):
    only = set(sys.argv[5:])
    failures = 0
    for fn in TESTS:
        if only and fn.__name__ not in only:
            continue
        c = Client(base, server)
        try:
            status, page = c.login(user, password)
            check(status == 200 and "loginUsername" not in page, "login failed (HTTP %s)" % status)
            c.get("database.php", server=server, database=DB, subject="database", action="sql")
            page = c.post("sql.php", dict(server=server, database=DB, query=SETUP.replace("{ns}", NS), ppa_run_unsafe="1"))[1]
            check("SQL error" not in page, "setup failed: " + text(page)[-400:])
            fn(c)
            print("ok    " + fn.__name__)
        except Failure as e:
            failures += 1
            print("FAIL  %s: %s" % (fn.__name__, e))
        except Exception:
            failures += 1
            print("FAIL  %s: error\n%s" % (fn.__name__, traceback.format_exc()))
    try:
        c = Client(base, server)
        c.login(user, password)
        c.get("database.php", server=server, database=DB, subject="database", action="sql")
        cleanup(c)
    except Exception:
        pass
    print("%d failures" % failures)
    return 1 if failures else 0


if __name__ == "__main__":
    if len(sys.argv) < 5:
        sys.exit(__doc__)
    sys.exit(main(*sys.argv[1:5]))
