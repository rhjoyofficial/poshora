#!/bin/sh
# Two roles on purpose. poshora_owner owns the tables and runs migrations.
# poshora_app is what the website uses: it owns nothing, so it can never
# switch off the rules that keep one shop's rows away from another.
set -eu

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" \
  -v owner_pw="$DB_OWNER_PASSWORD" -v app_pw="$DB_APP_PASSWORD" <<'SQL'
CREATE ROLE poshora_owner LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD :'owner_pw';
CREATE ROLE poshora_app   LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD :'app_pw';
SQL

for db in ${DATABASES:-poshora poshora_test}; do
  psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" -v db="$db" <<'SQL'
CREATE DATABASE :"db" OWNER poshora_owner;
SQL
  psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$db" <<'SQL'
REVOKE ALL ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO poshora_owner;
GRANT USAGE ON SCHEMA public TO poshora_app;
SQL
done
