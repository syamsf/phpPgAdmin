#!/usr/bin/env python3
"""
PPA_PG_DUMP=schema against a running phpPgAdmin: pg_dump and pg_dumpall only
ever export structure, and table data still exports with the built-in code.

    python3 tests/pgdumpschema.py http://127.0.0.1:8083 http://127.0.0.1:8080 db:5432:allow ppa ppa

The first URL runs with PPA_PG_DUMP=schema, the second with pg_dump fully on.
"""

import re
import sys

from security import Client

DB = "ppa_test"
# A value only the rows of shop.orders hold (fixtures.sql).
ROW = "gift"
WHATS = ("dataonly", "structureonly", "structureanddata")


def radios(page):
    return set(re.findall(r'name="what" value="([a-z]+)"', page))


def main(schema_base, full_base, server, user, password):
    failures = []

    def check(ok, what):
        print(("ok    " if ok else "FAIL  ") + what)
        if not ok:
            failures.append(what)

    c = Client(schema_base, server)
    _, page = c.login(user, password)
    check("loginUsername" not in page, "login works")

    forms = (
        ("all_db.php", dict(subject="server", action="export")),
        ("database.php", dict(database=DB, subject="database", action="export")),
        ("schemas.php", dict(database=DB, subject="schema", schema="shop", action="export")),
    )

    # The Export tabs of servers, databases and schemas offer structure only.
    for path, params in forms:
        _, page = c.get(path, server=server, **params)
        check(radios(page) == {"structureonly"}, "%s export form offers structure only, got %s"
              % (path, sorted(radios(page))))
        check('value="structureonly" checked="checked"' in page, "%s: structure only is checked" % path)

    def dump(subject, what, **extra):
        data = dict(server=server, database=DB, subject=subject, what=what, output="show", action="export",
                    d_format="copy", sd_format="copy")
        data.update(extra)
        return c.post("dbexport.php", data)

    # Asking pg_dump for rows anyway is refused.
    for subject, extra in (("server", {}), ("database", {}), ("schema", dict(schema="shop")),
                           ("table", dict(schema="shop", table="orders"))):
        for what in ("dataonly", "structureanddata", "bogus"):
            status, page = dump(subject, what, **extra)
            check(status == 403 and "structure only" in page and ROW not in page,
                  "dbexport %s %s is refused, got HTTP %s: %s" % (subject, what, status, page[:120]))

    # Structure only still goes through pg_dump / pg_dumpall.
    for subject, extra in (("server", {}), ("database", {}), ("schema", dict(schema="shop"))):
        status, page = dump(subject, "structureonly", **extra)
        check(status == 200 and "CREATE TABLE shop.orders (" in page and ROW not in page,
              "dbexport %s structureonly is a pg_dump schema dump, got HTTP %s: %s" % (subject, status, page[:200]))

    def table_export(what, **extra):
        data = dict(server=server, database=DB, subject="table", schema="shop", table="orders", what=what,
                    output="show", action="export")
        data.update(extra)
        return c.post("dataexport.php", data)

    # A table's Export tab: structure from pg_dump, data from the built-in code.
    status, page = table_export("structureonly", s_format="sql")
    check(status == 200 and "CREATE TABLE shop.orders (" in page and ROW not in page,
          "table structureonly comes from pg_dump, got HTTP %s: %s" % (status, page[:200]))
    copy_rows = 'COPY "orders" FROM stdin;\n1\t1\tnew\t10.50\t\\N\t{"items": 1}\n2\t1\tpaid\t99.00\tgift\t'
    for fmt, expect in (("sql", 'INSERT INTO "orders"'), ("copy", copy_rows), ("csv", '"note"')):
        status, page = table_export("dataonly", d_format=fmt)
        check(status == 200 and expect in page and ROW in page,
              "table dataonly %s comes from the built-in code, got HTTP %s: %s" % (fmt, status, page[:200]))
    status, page = table_export("structureanddata", sd_format="sql")
    check(status == 200 and 'CREATE TABLE "shop"."orders"' in page and ROW in page,
          "table structureanddata comes from the built-in code, got HTTP %s: %s" % (status, page[:200]))
    # It has to load: the bigserial makes its own sequence, the primary key its own index.
    check('"id" BIGSERIAL,' in page, "built-in dump keeps the bigserial: %s" % page[:600])
    check("INDEX orders_pkey" not in page, "built-in dump doesn't create the primary key's index twice")
    # ... and the next insert after loading must not reuse an id the dump brought.
    setval = ("SELECT pg_catalog.setval(pg_catalog.pg_get_serial_sequence('\"orders\"', 'id'), max(\"id\")) "
              "FROM \"orders\" HAVING max(\"id\") IS NOT NULL;")
    for what, fmt in (("structureanddata", "sd_format"), ("dataonly", "d_format")):
        for value in ("sql", "copy"):
            status, page = table_export(what, **{fmt: value})
            check(setval in page and page.index(setval) > page.index(ROW),
                  "built-in %s %s moves the id sequence after the rows" % (what, value))
    status, page = table_export("dataonly", d_format="csv")
    check("setval" not in page, "a CSV export has no setval")

    # With pg_dump fully on nothing changes.
    full = Client(full_base, server)
    full.login(user, password)
    for path, params in forms:
        _, page = full.get(path, server=server, **params)
        check(radios(page) == set(WHATS), "PPA_PG_DUMP on: %s offers every kind, got %s"
              % (path, sorted(radios(page))))
    status, page = full.post("dbexport.php", dict(server=server, database=DB, subject="schema", schema="shop",
                                                  what="dataonly", d_format="copy", output="show", action="export"))
    check(status == 200 and ROW in page, "PPA_PG_DUMP on: dbexport dataonly dumps rows, got HTTP %s" % status)

    if failures:
        print("%d failure(s)" % len(failures))
        return 1
    print("pgdumpschema: all ok")
    return 0


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:6]))
