#!/usr/bin/env bash
# Runs the data-download SQL (src/Templates/TenantExport) against a REAL PostgreSQL in the gateway deploy order:
# an existing schema with data first, then the framework functions, then the table declaration (applied twice).
# Checks: table list and column types, paging through single, composite and missing primary keys without loss or
# repeats, numbers as exact text, partitioned tables read through the parent, the hourly limit and the one-at-a-time rule.
# Needs docker and postgres:16-alpine (override with PG_IMAGE). Exit 0 = all pass, 1 = a check failed,
# 77 = docker/image missing.
set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
T="$HERE/../../src/Templates/TenantExport"
IMAGE="${PG_IMAGE:-postgres:16-alpine}"
NAME="ssp-tenant-export-sql-$$"

command -v docker >/dev/null 2>&1 || { echo "SKIP: docker not available"; exit 77; }
docker image inspect "$IMAGE" >/dev/null 2>&1 || { echo "SKIP: $IMAGE image not available"; exit 77; }
docker run -d --name "$NAME" --network none -e POSTGRES_PASSWORD=t "$IMAGE" >/dev/null || { echo "SKIP: cannot start postgres"; exit 77; }
trap 'docker rm -f "$NAME" >/dev/null 2>&1' EXIT
for _ in $(seq 1 60); do docker exec "$NAME" pg_isready -U postgres >/dev/null 2>&1 && break; sleep 1; done
sleep 2

FAILS=0
# Actor identities. The actor tables live in schema actor_auth, so the data tables of public (and the export's table
# list, which reads the current schema) stay exactly the fixture below. Sessions see public first, then actor_auth:
# framework_assert_actor (in public) finds users / user_roles / framework_service_actors there at run time.
P="aaaaaaaa-0000-4000-8000-00000000a001"   # platform service account (the export job)
V="aaaaaaaa-0000-4000-8000-00000000a002"   # public reader service account
A="11111111-1111-4111-8111-111111111111"   # active user
NIL="00000000-0000-0000-0000-000000000000"
sql() { docker exec -i -e PGOPTIONS='-c client_min_messages=warning -c search_path=public,actor_auth' "$NAME" psql -U postgres -d postgres -v ON_ERROR_STOP=1 -q "$@"; }
actor_sql() { docker exec -i -e PGOPTIONS='-c client_min_messages=warning -c search_path=actor_auth' "$NAME" psql -U postgres -d postgres -v ON_ERROR_STOP=1 -q "$@"; }
val() { sql -tA -c "$1" 2>&1; }
load() { sql < "$1" >/dev/null || { echo "FAIL: loading $1"; FAILS=$((FAILS + 1)); }; }
# the call must be refused with this exact message (SQLSTATE 42501)
refused() { # description call message
  local out rc; out="$(sql -tA -c "SELECT $2" 2>&1)"; rc=$?
  if [ $rc -ne 0 ] && printf '%s' "$out" | grep -q "ERROR:  $3\$"; then echo "ok   $1"; else echo "FAIL $1: want [$3] rc=$rc out=[$out]"; FAILS=$((FAILS + 1)); fi; }
check() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected [$3] got [$2]"; FAILS=$((FAILS + 1)); fi; }

sql >/dev/null <<'SQL' || exit 1
CREATE TABLE items (id INT PRIMARY KEY, name TEXT, price NUMERIC(12,2), big NUMERIC, made TIMESTAMPTZ, meta JSONB);
INSERT INTO items SELECT g, 'item ' || g, g + 0.5, 12345678901234567890.123, now(), '{"a":1}' FROM generate_series(1, 25) g;
CREATE TABLE pairs (a UUID, b INT, note TEXT, PRIMARY KEY (b, a));
INSERT INTO pairs SELECT md5((g % 4)::text)::uuid, g, NULL FROM generate_series(1, 11) g;
CREATE TABLE "Loose Notes" (body TEXT);
INSERT INTO "Loose Notes" SELECT 'same' FROM generate_series(1, 9);
CREATE TABLE events (id INT, at DATE) PARTITION BY RANGE (at);
CREATE TABLE events_a PARTITION OF events FOR VALUES FROM ('2026-01-01') TO ('2026-07-01');
CREATE TABLE events_b PARTITION OF events FOR VALUES FROM ('2026-07-01') TO ('2027-01-01');
INSERT INTO events VALUES (1, '2026-02-01'), (2, '2026-08-01'), (3, '2026-09-01');
CREATE TABLE wide_keys (k NUMERIC PRIMARY KEY, t TEXT, framework_note TEXT);
INSERT INTO wide_keys SELECT 12345678901234567890.0001 + g * 0.0001, 'col t ' || g FROM generate_series(1, 5) g;
SQL

# Actor infrastructure first (the tenant tables the assert reads, then the assert itself), then the functions under test.
sql >/dev/null <<'SQL' || exit 1
CREATE SCHEMA actor_auth;
SQL
for t in users user_roles framework_service_actors; do
    actor_sql < "$T/../Tenancy/tenant/tables/$t.pgsql.template" >/dev/null || { echo "FAIL: loading $t"; FAILS=$((FAILS + 1)); }
done
actor_sql >/dev/null <<SQL || exit 1
INSERT INTO users (identity_id, status) VALUES ('$A', 'active');
INSERT INTO framework_service_actors (id, name, kind) VALUES ('$P', 'platform', 'platform'), ('$V', 'visitor', 'public_reader');
SQL
load "$T/../Tenancy/tenant/functions/framework_assert_actor.pgsql.template"

for f in "$T"/functions/*.template; do load "$f"; done
load "$T/tables/framework_data_exports.pgsql.template"
load "$T/tables/framework_data_exports.pgsql.template"

check "tables listed, partitions hidden" "$(val "SELECT string_agg(o_table, ',' ORDER BY o_table) FROM framework_export_tables('$P', 'system')")" "Loose Notes,events,framework_data_exports,items,pairs,wide_keys"
check "a column named t is data" "$(val "SELECT o_row->>'t' FROM framework_export_rows('$P', 'system', 'wide_keys', NULL, 1)")" "col t 1"
check "column type" "$(val "SELECT c->>'type' FROM framework_export_tables('$P', 'system'), jsonb_array_elements(o_columns) c WHERE o_table='items' AND c->>'name'='price'")" "numeric"
refused "system export: NULL actor is refused" "framework_export_tables(NULL, 'system')" "actor_required"
refused "system export: an active person is refused" "framework_export_tables('$A', 'system')" "actor_not_allowed"
refused "system export: public reader is refused" "framework_export_tables('$V', 'system')" "actor_not_allowed"
refused "system export: a download start with a NULL actor is refused" "framework_export_start(NULL, 'system', 'u1', 2, 600)" "actor_required"
refused "system export: a download start by a person is refused" "framework_export_start('$A', 'system', 'u1', 2, 600)" "actor_not_allowed"

# Page a table to the end, $2 rows at a time; prints "rows distinct".
page_all() {
    sql -tA <<SQL
CREATE TEMP TABLE got (n SERIAL, r JSONB, k JSONB);
DO \$\$
DECLARE v_after JSONB; v_count INT;
BEGIN
    LOOP
        INSERT INTO got (r, k) SELECT o_row, o_key FROM framework_export_rows('$P', 'system', '$1', v_after, $2);
        GET DIAGNOSTICS v_count = ROW_COUNT;
        EXIT WHEN v_count < $2;
        SELECT k INTO v_after FROM got ORDER BY n DESC LIMIT 1;
    END LOOP;
END \$\$;
SELECT count(*) || ' ' || count(DISTINCT k) FROM got;
SQL
}
check "single key pages" "$(page_all items 7)" "25 25"
check "composite key pages" "$(page_all pairs 3)" "11 11"
check "no primary key pages" "$(page_all 'Loose Notes' 2)" "9 9"
check "partitioned parent pages" "$(page_all events 1)" "3 3"
check "long numeric keys pages" "$(page_all wide_keys 2)" "5 5"
check "exact numbers as text" "$(val "SELECT o_row->>'big' || ' ' || (o_row->>'price') || ' ' || jsonb_typeof(o_row->'price') FROM framework_export_rows('$P', 'system', 'items', NULL, 1)")" "12345678901234567890.123 1.50 string"
case "$(val "SELECT * FROM framework_export_rows('$P', 'system', 'pg_class', NULL, 1)")" in *"no table pg_class"*) echo "ok   system table refused";; *) echo "FAIL system table readable"; FAILS=$((FAILS + 1));; esac

check "first download admitted" "$(val "SELECT o_export_id IS NOT NULL FROM framework_export_start('$P', 'system', 'u1', 2, 600)")" "t"
check "second refused while running" "$(val "SELECT coalesce(o_export_id::text, 'no') || ' ' || o_retry_after FROM framework_export_start('$P', 'system', 'u1', 2, 600)")" "no 60"
val "SELECT framework_export_finish('$P', 'system', 1, 'completed', 3, 40, 1000)" >/dev/null
check "recorded" "$(val "SELECT status || ' ' || files || ' ' || total_rows || ' ' || (finished_at IS NOT NULL) FROM framework_data_exports WHERE id = 1")" "completed 3 40 true"
check "second admitted" "$(val "SELECT o_export_id IS NOT NULL FROM framework_export_start('$P', 'system', 'u1', 2, 600)")" "t"
val "SELECT framework_export_finish('$P', 'system', 2, 'completed', 3, 40, 1000)" >/dev/null
check "third over the hourly limit" "$(val "SELECT o_export_id IS NULL AND o_retry_after BETWEEN 3500 AND 3600 FROM framework_export_start('$P', 'system', 'u1', 2, 600)")" "t"

sql -c "TRUNCATE framework_data_exports; INSERT INTO framework_data_exports (identity_id, requested_at) VALUES ('u1', now() - interval '5 minutes')" >/dev/null
check "a run inside the window blocks" "$(val "SELECT o_export_id IS NULL FROM framework_export_start('$P', 'system', 'u1', 5, 600)")" "t"
check "a run older than the window is dead" "$(val "SELECT o_export_id IS NOT NULL FROM framework_export_start('$P', 'system', 'u1', 5, 240)")" "t"

ME=aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa
foreign() { val "SELECT coalesce(string_agg(o_table, ',' ORDER BY o_table), 'none') FROM framework_export_foreign_data('$P', 'system', '$ME')"; }
sql >/dev/null <<SQL || exit 1
CREATE TABLE own_rows (tenant_id UUID, v INT);
INSERT INTO own_rows VALUES ('$ME', 1), (NULL, 2);
CREATE TABLE text_rows (tenant_id TEXT);
INSERT INTO text_rows VALUES (upper('$ME')), (''), (NULL);
CREATE TABLE registry (uuid TEXT, tenant_db_name TEXT);
INSERT INTO registry VALUES ('$ME', 'one');
SQL
check "one tenant's data passes" "$(foreign)" "none"
sql -c "CREATE TABLE framework_audit_records (tenant_id TEXT); INSERT INTO framework_audit_records VALUES ('cccccccc-cccc-4ccc-8ccc-cccccccccccc')" >/dev/null
check "framework bookkeeping does not count" "$(foreign)" "none"
sql -c "INSERT INTO own_rows VALUES ('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 3)" >/dev/null
check "another tenant's row is seen" "$(foreign)" "own_rows"
sql -c "INSERT INTO registry VALUES ('x', 'two')" >/dev/null
check "a registry of several tenants is seen" "$(foreign)" "own_rows,registry"

sql >/dev/null <<'SQL' || exit 1
CREATE DOMAIN rupees AS NUMERIC(10,2);
CREATE TABLE dom (amount rupees);
SQL
check "a domain reports its base type" "$(val "SELECT c->>'type' FROM framework_export_tables('$P', 'system'), jsonb_array_elements(o_columns) c WHERE o_table='dom'")" "numeric"

[ "$FAILS" -eq 0 ] && echo "PASS" || echo "$FAILS check(s) failed"
[ "$FAILS" -eq 0 ]
