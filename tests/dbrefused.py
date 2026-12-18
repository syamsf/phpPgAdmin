#!/usr/bin/env python3
"""
A database that refuses a working server-wide login must not end the login.

Cloud SQL turns everyone away from its own cloudsqladmin database. The tree
remembers open branches, so once cloudsqladmin was opened every page load
tried it again, and the failure threw away the login for the whole server:
the login form came back after every page.

Expects the fixtures.sql roles and databases: app can connect to postgres
(the default database) but not to ppa_test (CONNECT revoked from PUBLIC), and
a database named cloudsqladmin exists.

    python3 tests/dbrefused.py http://127.0.0.1:8080 db:5432:allow app app
"""

import hashlib
import html
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from http.cookiejar import CookieJar


def main(base, server, user, password):
    base = base.rstrip("/") + "/"
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(CookieJar()))
    # Its own person: the wrong password at the end must not count toward the
    # login lock (5 in 5 minutes) of the identity the other scripts use.
    opener.addheaders += [("Remote-User", "ppa-refused"), ("Remote-Groups", "role-admin")]
    failures = []
    token = {}
    q = urllib.parse.quote(server, safe="")

    status = {}

    def fetch(path, data=None):
        if data is not None and token.get("v") and "ppa_csrf" not in data:
            data = dict(data, ppa_csrf=token["v"])
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            with opener.open(base + path, body, timeout=60) as resp:
                status["v"], page = resp.status, resp.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            status["v"], page = e.code, e.read().decode("utf-8", "replace")
        m = re.search(r'<meta name="ppa-csrf" content="([^"]+)"', page)
        if m:
            token["v"] = html.unescape(m.group(1))
        return page

    def check(ok, what):
        print(("ok    " if ok else "FAIL  ") + what)
        if not ok:
            failures.append(what)

    def tree(path):
        body = fetch(path)
        try:
            return ET.fromstring(body.encode())
        except ET.ParseError:
            print(body[:1000])
            return None

    def is_login(body):
        return "loginUsername" in body

    def logged_in():
        return not is_login(fetch("redirect.php?subject=server&server=" + q))

    fetch("intro.php")
    body = fetch("redirect.php", {
        "subject": "server",
        "server": server,
        "loginServer": server,
        "loginUsername": user,
        "loginPassword_" + hashlib.md5(server.encode()).hexdigest(): password,
        "loginSubmit": "Login",
    })
    check(not is_login(body), "server-wide login as %s works" % user)

    # Cloud providers' own databases stay out of the list and the tree.
    dbs = tree("all_db.php?action=tree&subject=server&server=" + q)
    names = [n.get("text") for n in dbs] if dbs is not None else []
    check("postgres" in names and "ppa_test" in names, "tree lists postgres and ppa_test, got %s" % names)
    check("cloudsqladmin" not in names, "tree hides cloudsqladmin, got %s" % names)
    page = fetch("all_db.php?subject=server&server=" + q)
    check("ppa_test" in page and "cloudsqladmin" not in page, "Databases page hides cloudsqladmin")

    # A tree branch for a database the login may not connect to: a message in
    # the tree, and the login stays.
    branch = tree("database.php?action=tree&subject=database&server=%s&database=ppa_test" % q)
    check(branch is not None and branch.tag == "tree", "refused branch still answers with tree XML")
    texts = [n.get("text") or "" for n in branch] if branch is not None else []
    check(len(texts) == 1 and "ppa_test" in texts[0], "refused branch shows one message naming ppa_test, got %s" % texts)
    check(logged_in(), "login survives a refused tree branch")

    # Same for a branch of a database that does not exist (dropped since).
    branch = tree("database.php?action=tree&subject=database&server=%s&database=ppa_no_such_db" % q)
    check(branch is not None and branch.tag == "tree", "missing database branch answers with tree XML")
    check(logged_in(), "login survives a missing database branch")

    # Opening the refused database as a page: an error with the reason, not
    # the login form, and still logged in afterwards.
    page = fetch("redirect.php?subject=database&server=%s&database=ppa_test" % q)
    check(status["v"] == 200, "refused database page answers 200, got %s" % status["v"])
    check(not is_login(page), "refused database page is not the login form")
    check("ppa_test" in page and "CONNECT" in page, "refused database page names the database and the reason")
    check(logged_in(), "login survives opening a refused database")

    # The databases it may use still open.
    page = fetch("redirect.php?subject=database&server=%s&database=postgres" % q)
    check(not is_login(page) and "schemas.php" in page, "postgres still opens")

    # A wrong password still ends the login.
    fetch("servers.php?action=logout&logoutServer=" + q)
    body = fetch("redirect.php", {
        "subject": "server",
        "server": server,
        "loginServer": server,
        "loginUsername": user,
        "loginPassword_" + hashlib.md5(server.encode()).hexdigest(): password + "-wrong",
        "loginSubmit": "Login",
    })
    check(is_login(body), "a wrong password shows the login form")
    check(not logged_in(), "a wrong password leaves no login behind")

    print("%d failures" % len(failures))
    return 1 if failures else 0


if __name__ == "__main__":
    if len(sys.argv) != 5:
        sys.exit(__doc__)
    sys.exit(main(*sys.argv[1:]))
