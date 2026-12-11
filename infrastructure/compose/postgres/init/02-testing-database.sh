#!/bin/sh
# Creates the dedicated Pest database on first initialization.
# Runs only when the postgres data volume is empty.
#
# Pest truncates every table through `RefreshDatabase` (docs/TESTING.md §1), so
# tests must never share the database used by the local stack. `phpunit.xml`
# forces `DB_DATABASE` to `<database>_test`; this script creates it and makes
# the application role its owner (the local stack migrates as that role).

set -eu

app_user="${DEPLOYFLOW_APP_USER:-deployflow_app}"
database="${POSTGRES_DB:-deployflow}"
test_database="${database}_test"

psql --set=ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$database" \
    --set=test_db="$test_database" \
    --set=app_user="$app_user" <<'SQL'
SELECT format('CREATE DATABASE %I OWNER %I', :'test_db', :'app_user')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'test_db')\gexec

REVOKE ALL ON DATABASE :"test_db" FROM PUBLIC;

GRANT CONNECT, TEMPORARY ON DATABASE :"test_db" TO :"app_user";
SQL
