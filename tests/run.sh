#!/usr/bin/env bash
# Start phpPgAdmin + PostgreSQL in Docker, crawl the UI, check the PHP log.
#
#   tests/run.sh                         # PHP 8.5, PostgreSQL 18
#   PG_VERSION=12 PHP_VERSION=8.1 tests/run.sh
#   KEEP=1 tests/run.sh                  # leave containers running afterwards
#   BROWSER=1 tests/run.sh               # also run the headless Chrome checks
#
# Set PPA_IMAGE to test an image you already built instead of building one.

set -euo pipefail

cd "$(dirname "$0")"

export PG_VERSION="${PG_VERSION:-18}"
export PHP_VERSION="${PHP_VERSION:-8.5}"
export PPA_PORT="${PPA_PORT:-8080}"               # app: sso mode
export PPA_LOCAL_PORT="${PPA_LOCAL_PORT:-8081}"   # app_local: local mode
export PPA_STRICT_PORT="${PPA_STRICT_PORT:-8082}" # app_strict: sso, trusts no test client
export PPA_SCHEMA_PORT="${PPA_SCHEMA_PORT:-8083}" # app_schema: PPA_PG_DUMP=schema

compose() { docker compose -f compose.yaml "$@"; }

cleanup() {
	if [ "${KEEP:-0}" != 1 ]; then
		compose down -v --remove-orphans >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

echo "== PHP $PHP_VERSION, PostgreSQL $PG_VERSION"

status=0

echo "== unit tests"
docker run --rm -v "$PWD/..:/app:ro" -w /app "php:${PHP_VERSION}-cli" php tests/unit/run.php || status=1

if [ -n "${PPA_IMAGE:-}" ]; then
	compose up -d --wait --no-build
else
	compose up -d --wait --build
fi

# The local-mode accounts tests/vault.py signs in with (on a kept stack they
# exist already, and these fail harmlessly). On a stack you started
# yourself, run these two once:
#   printf 'Admin-pass-123456\n' | docker compose -f tests/compose.yaml exec -T app_local php bin/vault user:add --admin admin
#   printf 'Lock-pass-123456\n' | docker compose -f tests/compose.yaml exec -T app_local php bin/vault user:add lock-me
printf 'Admin-pass-123456\n' | compose exec -T app_local php bin/vault user:add --admin admin || true
printf 'Lock-pass-123456\n' | compose exec -T app_local php bin/vault user:add lock-me || true

python3 crawl.py "http://127.0.0.1:$PPA_PORT" "db:5432:allow" ppa ppa || status=1
python3 dblogin.py "http://127.0.0.1:$PPA_PORT" scoped scoped || status=1
python3 dbrefused.py "http://127.0.0.1:$PPA_PORT" "db:5432:allow" app app || status=1
python3 security.py "http://127.0.0.1:$PPA_PORT" "db:5432:allow" ppa ppa || status=1
python3 schemaowner.py "http://127.0.0.1:$PPA_PORT" "db:5432:allow" ppa ppa || status=1
python3 destructive.py "http://127.0.0.1:$PPA_PORT" "db:5432:allow" ppa ppa || status=1
python3 sqlguard.py "http://127.0.0.1:$PPA_PORT" "db:5432:allow" ppa ppa || status=1
python3 pgdumpschema.py "http://127.0.0.1:$PPA_SCHEMA_PORT" "http://127.0.0.1:$PPA_PORT" "db:5432:allow" ppa ppa || status=1
python3 foreign.py "http://127.0.0.1:$PPA_PORT" "http://127.0.0.1:$PPA_SCHEMA_PORT" "db:5432:allow" || status=1
python3 vault.py "http://127.0.0.1:$PPA_PORT" "http://127.0.0.1:$PPA_LOCAL_PORT" "http://127.0.0.1:$PPA_STRICT_PORT" || status=1

# Headless Chrome checks of the JavaScript side (needs Node and Chrome; run
# "npm ci --prefix tests/browser" once). CHROME points at the browser binary.
if [ "${BROWSER:-0}" = 1 ]; then
	# shell.mjs checks the tree's server folders on this one: Tls in "Browser folder".
	compose exec -T app php -r 'chdir("/var/www/html"); $conf = array(); include "./conf/config.inc.php";
		require_once "./classes/vault/Vault.php"; $config = VaultConfig::fromConf($conf);
		$db = VaultStore::open($config["db_path"]); $f = new VaultFolders($db, new VaultAudit($db));
		$id = array_search("Browser folder", $f->names(), true); if ($id === false) $id = $f->add("Browser folder", "test");
		$f->assign("tls", $id, "test");' || status=1
	for t in shell.mjs editor.js grid.js dialog.mjs vault.mjs foreign.mjs; do
		echo "== browser/$t"
		node "browser/$t" "http://127.0.0.1:$PPA_PORT/" || status=1
	done
fi

# Anything PHP complained about ends up in the Apache error log (container stderr).
compose logs --no-log-prefix app app_local app_strict app_schema 2>&1 \
	| grep -E "PHP (Fatal error|Parse error|Warning|Notice|Deprecated)" \
	| sed -E 's/^.*\] (PHP )/\1/; s/\\nStack trace:.*//' \
	| sort | uniq -c | sort -rn > php-errors.log || true
if [ -s php-errors.log ]; then
	echo "PHP logged errors:"
	cat php-errors.log
	status=1
fi
rm -f php-errors.log

if [ $status -eq 0 ]; then
	echo "OK"
fi
exit $status
