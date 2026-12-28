#!/usr/bin/env bash
# Runs the audit-trail SQL (src/Templates/AuditTrail) against a REAL PostgreSQL in the gateway deploy order:
# an OLD application schema with data first, then the actor check (framework_assert_actor) and its tables, then the
# framework functions, then the table declaration (applied twice: idempotent), then behaviour:
#   A. create / update / retrieve records, automatic monthly partitions (outside the public schema)
#   B. delete with children: every row moved into the audit table with its entire row as JSON, one removal_group
#   C. restore round-trip: the rows come back EQUAL (to_jsonb compared), restore recorded, a second restore refused
#   D. refusals leave everything untouched: no primary key, cycle, SET NULL children, row bound, unknown row,
#      deleting audit rows, restore over a row that exists again
#   E. query filters (by record incl. reads, actor, action, tenant), pagination bounds
#   F. identity / generated / composite-key tables round-trip; owner check
#   H. concurrency, partitioned tables, row-level security, type drift, row bound
#   I. secret columns blanked (delete, restore, update, secret primary keys, platform override)
#   J. 16.2: removal group, erase_after, erase sweep, upgrade migration
#   K. actor contract: refused with no actor (actor_required) and for the wrong kind (actor_not_allowed), one pair per scope
# Every framework call passes the actor first: (p_actor_identity_id, p_actor_role). Actors seeded below:
#   OWN  active user holding role 'owner'        USR  active user holding role 'cashier' (a person, not an owner)
#   PLAT platform service account (kind platform) JOB  retention job (kind job)   PUB  public reader (kind public_reader)
# Needs docker and postgres:16-alpine (override with PG_IMAGE). Exit 0 = all pass, 1 = a check failed,
# 77 = docker/image missing.
set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
T="$HERE/../../src/Templates/AuditTrail"
TN="$HERE/../../src/Templates/Tenancy"
IMAGE="${PG_IMAGE:-postgres:16-alpine}"
NAME="ssp-audit-trail-sql-$$"
OWN="d0000000-0000-4000-8000-0000000000a1"
USR="d0000000-0000-4000-8000-0000000000a2"
PLAT="d0000000-0000-4000-8000-0000000000a3"
JOB="d0000000-0000-4000-8000-0000000000a4"
PUB="d0000000-0000-4000-8000-0000000000a5"
NIL="00000000-0000-0000-0000-000000000000"

command -v docker >/dev/null 2>&1 || { echo "SKIP: docker not available"; exit 77; }
docker image inspect "$IMAGE" >/dev/null 2>&1 || { echo "SKIP: $IMAGE image not available"; exit 77; }

docker run -d --name "$NAME" --network none -e POSTGRES_PASSWORD=t "$IMAGE" >/dev/null || { echo "SKIP: cannot start postgres"; exit 77; }
trap 'docker rm -f "$NAME" >/dev/null 2>&1' EXIT
for _ in $(seq 1 60); do docker exec "$NAME" pg_isready -U postgres >/dev/null 2>&1 && break; sleep 1; done
sleep 2

FAILS=0
DB=app
sql() { docker exec -i -e PGOPTIONS='-c client_min_messages=warning' "$NAME" psql -U postgres -d "$DB" -v ON_ERROR_STOP=1 -q "$@"; }
val() { sql -tA -c "$1" 2>&1; }
load() { sql < "$1" >/dev/null || { echo "FAIL: loading $1"; FAILS=$((FAILS + 1)); }; }
expect() { if [ "$2" = "$3" ]; then echo "ok   - $1"; else echo "FAIL - $1: expected [$2] got [$3]"; FAILS=$((FAILS + 1)); fi; }
expect_error() { # description sql expected-substring
  local out; out="$(sql -tA -c "$2" 2>&1)"; local rc=$?
  if [ $rc -ne 0 ] && printf '%s' "$out" | grep -q "$3"; then echo "ok   - $1"; else echo "FAIL - $1: expected an error containing [$3], rc=$rc out=[$out]"; FAILS=$((FAILS + 1)); fi; }

docker exec "$NAME" psql -U postgres -q -c "CREATE DATABASE $DB" >/dev/null

# ---------------------------------------------------------------- old application schema with data
sql <<'SQL'
CREATE TABLE customers (id BIGSERIAL PRIMARY KEY, name TEXT NOT NULL, email TEXT UNIQUE, meta JSONB, created_at TIMESTAMPTZ NOT NULL DEFAULT '2026-01-02 03:04:05+00');
CREATE TABLE products (id INT PRIMARY KEY, title TEXT NOT NULL, price NUMERIC(12,2) NOT NULL);
CREATE TABLE orders (id UUID PRIMARY KEY, customer_id BIGINT NOT NULL REFERENCES customers (id), total NUMERIC(12,2), tags TEXT[], placed_on DATE);
CREATE TABLE order_items (order_id UUID NOT NULL REFERENCES orders (id) ON DELETE CASCADE, line_no INT NOT NULL, product_id INT NOT NULL REFERENCES products (id), qty INT NOT NULL, raw BYTEA, PRIMARY KEY (order_id, line_no));
CREATE TABLE item_notes (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, order_id UUID NOT NULL, line_no INT NOT NULL, note TEXT, note_len INT GENERATED ALWAYS AS (length(note)) STORED, FOREIGN KEY (order_id, line_no) REFERENCES order_items (order_id, line_no));
CREATE TABLE customer_flags (id INT PRIMARY KEY, customer_id BIGINT REFERENCES customers (id) ON DELETE SET NULL);
CREATE TABLE logs_nopk (customer_id BIGINT REFERENCES customers (id), line TEXT);
CREATE TABLE categories (id INT PRIMARY KEY, parent_id INT REFERENCES categories (id), name TEXT);
INSERT INTO customers (id, name, email, meta) VALUES (1, 'Asha', 'asha@example.test', '{"tier": "gold", "n": 1.50}'), (2, 'Ravi', 'ravi@example.test', NULL), (3, 'Meena', NULL, NULL), (4, 'Kiran', NULL, NULL), (5, 'Big', NULL, NULL);
INSERT INTO products VALUES (10, 'Pen', 12.50), (11, 'Book', 99.00);
INSERT INTO orders VALUES ('aaaaaaaa-0000-4000-8000-000000000001', 1, 112.00, '{a,"b c"}', '2026-03-04'), ('aaaaaaaa-0000-4000-8000-000000000002', 1, 0, NULL, NULL), ('aaaaaaaa-0000-4000-8000-000000000003', 2, 5, NULL, NULL);
INSERT INTO order_items VALUES ('aaaaaaaa-0000-4000-8000-000000000001', 1, 10, 1, '\xdeadbeef'), ('aaaaaaaa-0000-4000-8000-000000000001', 2, 11, 1, NULL), ('aaaaaaaa-0000-4000-8000-000000000002', 1, 10, 3, NULL);
INSERT INTO item_notes (order_id, line_no, note) VALUES ('aaaaaaaa-0000-4000-8000-000000000001', 2, 'gift wrap');
INSERT INTO customer_flags VALUES (1, 3);
INSERT INTO logs_nopk VALUES (4, 'x');
INSERT INTO categories VALUES (1, NULL, 'root'), (2, 1, 'child'), (3, NULL, 'lonely');
INSERT INTO orders SELECT ('bbbbbbbb-0000-4000-8000-' || lpad(g::text, 12, '0'))::uuid, 5, g, NULL, NULL FROM generate_series(1, 30) g;
SQL

# ---------------------------------------------------------------- actor contract: tenant-database check, its tables and the actors
for t in users user_roles framework_service_actors; do load "$TN/tenant/tables/$t.pgsql.template"; done
load "$TN/tenant/functions/framework_assert_actor.pgsql.template"
sql -q -c "INSERT INTO users (id, identity_id, status) VALUES
  (gen_random_uuid(), '$OWN', 'active'), (gen_random_uuid(), '$USR', 'active'),
  (gen_random_uuid(), '22222222-2222-4222-8222-222222222222', 'active'),
  (gen_random_uuid(), '33333333-3333-4333-8333-333333333333', 'active'),
  (gen_random_uuid(), '44444444-4444-4444-8444-444444444444', 'active');
  INSERT INTO user_roles (user_id, role_code) SELECT id, 'owner' FROM users WHERE identity_id='$OWN';
  INSERT INTO user_roles (user_id, role_code) SELECT id, 'cashier' FROM users WHERE identity_id='$USR';
  INSERT INTO framework_service_actors (id, name, kind) VALUES ('$PLAT','platform','platform'),('$JOB','retention','job'),('$PUB','visitor','public_reader');" >/dev/null || { echo "FAIL: seed actors"; FAILS=$((FAILS + 1)); }

# ---------------------------------------------------------------- gateway order: functions, then tables (twice)
for f in _framework_audit_secret_overrides _framework_audit_is_secret _framework_audit_blank_row _framework_audit_ensure_partition _framework_audit_attach_month _framework_audit_pk_columns _framework_audit_append _framework_audit_delete _framework_audit_erase_expired framework_audit_append framework_audit_delete framework_audit_restore framework_audit_query framework_audit_erase_expired; do load "$T/functions/$f.pgsql.template"; done
# TEST-ONLY shim: the checks below predate 16.2 and call the 11-argument form (plus the actor pair); production callers always pass all 13 (plus the actor pair).
sql >/dev/null <<'SQL'
CREATE FUNCTION framework_audit_delete(p_actor_identity_id UUID, p_actor_role TEXT, p_table TEXT, p_pk JSONB, p_actor_id TEXT, p_actor_kind TEXT, p_reason TEXT, p_source_task TEXT, p_request_id TEXT, p_source TEXT, p_platform_code TEXT, p_tenant_id TEXT, p_max_rows INTEGER)
RETURNS TABLE (o_removal_group UUID, o_rows INTEGER, o_tables JSONB) LANGUAGE sql AS $f$
  SELECT * FROM framework_audit_delete(p_actor_identity_id, p_actor_role, p_table, p_pk, p_actor_id, p_actor_kind, p_reason, p_source_task, p_request_id, p_source, p_platform_code, p_tenant_id, p_max_rows, NULL::uuid, NULL::timestamptz) $f$;
SQL
load "$T/main/functions/framework_audit_is_tenant_owner.pgsql.template"
load "$T/tables/framework_audit_records.pgsql.template"
load "$T/tables/framework_audit_records.pgsql.template"
for f in _framework_audit_ensure_partition framework_audit_append; do load "$T/functions/$f.pgsql.template"; done
expect "table declaration applied twice: one partitioned table" "p" "$(val "SELECT relkind FROM pg_class WHERE relname='framework_audit_records'")"
expect "no partition exists before the first write" "0" "$(val "SELECT count(*) FROM pg_inherits WHERE inhparent='framework_audit_records'::regclass")"

# ---------------------------------------------------------------- A. create / update / retrieve
E='[{"action":"create","table_name":"customers","row_pk":{"id":1},"reason":"signup","source_task":"T-1"},
    {"action":"update","table_name":"customers","row_pk":{"id":1},"changes":{"name":["Asa","Asha"]}},
    {"action":"retrieve","table_name":"customers","row_pks":[{"id":1},{"id":2}]}]'
expect "A: one call writes three records" "3" "$(val "SELECT framework_audit_append('$PLAT', 'system', 'u-1','user','req-1','GET /customers','plat','t-1','$E')")"
expect "A: the partitions for this month and the next were created in their own schema" "2|framework_audit_partitions" "$(val "SELECT count(*) || '|' || min(n.nspname) FROM pg_inherits i JOIN pg_class c ON c.oid=i.inhrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE i.inhparent='framework_audit_records'::regclass")"
expect "A: no partition in public (the gateway diff never sees them)" "0" "$(val "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename LIKE 'framework_audit_records_%'")"
expect "A: update keeps only the changed columns" '{"name": ["Asa", "Asha"]}' "$(val "SELECT changes FROM framework_audit_records WHERE action='update'")"
expect "A: create keeps no row copy" "t" "$(val "SELECT record IS NULL AND changes IS NULL AND row_pk = '{\"id\": \"1\"}' FROM framework_audit_records WHERE action='create'")"
expect "A: retrieve is one row listing the read keys (canonical text values)" '[{"id": "1"}, {"id": "2"}]' "$(val "SELECT row_pks FROM framework_audit_records WHERE action='retrieve'")"
expect "A: common context is stored" "u-1|user|req-1|GET /customers|plat|t-1|signup|T-1" "$(val "SELECT actor_id||'|'||actor_kind||'|'||request_id||'|'||source||'|'||platform_code||'|'||tenant_id||'|'||reason||'|'||source_task FROM framework_audit_records WHERE action='create'")"
expect "A: an empty batch writes nothing" "0" "$(val "SELECT framework_audit_append('$PLAT', 'system', 'u-1','user',NULL,NULL,NULL,NULL,'[]')")"
expect_error "A: delete records cannot be appended" "SELECT framework_audit_append('$PLAT', 'system', 'u','user',NULL,NULL,NULL,NULL,'[{\"action\":\"delete\",\"table_name\":\"x\",\"row_pk\":{\"id\":1}}]')" "written only by framework_audit_delete"
expect_error "A: an update without [old, new] is refused" "SELECT framework_audit_append('$PLAT', 'system', 'u','user',NULL,NULL,NULL,NULL,'[{\"action\":\"update\",\"table_name\":\"x\",\"row_pk\":{\"id\":1},\"changes\":{\"a\":1}}]')" "every change must be"
expect_error "A: an unknown actor kind is refused" "SELECT framework_audit_append('$PLAT', 'system', 'u','admin',NULL,NULL,NULL,NULL,'[]')" "actor_kind"
expect "A: a refused batch wrote nothing" "3" "$(val "SELECT count(*) FROM framework_audit_records")"
expect "A: a future month gets its partition on demand" "framework_audit_records_2031_01" "$(val "SELECT _framework_audit_ensure_partition('$USR', 'user', '2031-01-15 10:00+00')")"
expect "A: ensure is idempotent" "4" "$(val "SELECT _framework_audit_ensure_partition('$USR', 'user', '2031-01-20')" >/dev/null; val "SELECT count(*) FROM pg_inherits WHERE inhparent='framework_audit_records'::regclass")"

# ---------------------------------------------------------------- B. delete with children
sql -c "CREATE TABLE snap AS SELECT 'customers' t, to_jsonb(x) j FROM customers x WHERE id=1
        UNION ALL SELECT 'orders', to_jsonb(x) FROM orders x WHERE customer_id=1
        UNION ALL SELECT 'order_items', to_jsonb(x) FROM order_items x WHERE order_id IN (SELECT id FROM orders WHERE customer_id=1)
        UNION ALL SELECT 'item_notes', to_jsonb(x) FROM item_notes x WHERE order_id IN (SELECT id FROM orders WHERE customer_id=1)" >/dev/null
OUT="$(val "SELECT o_removal_group || '|' || o_rows || '|' || o_tables::text FROM framework_audit_delete('$JOB', 'system', 'customers', '{\"id\": 1}', 'svc-cleaner', 'service', 'test data cleanup', 'T-10621', 'req-2', 'cli:cleanup', 'plat', 't-1', NULL)")"
GROUP="${OUT%%|*}"
expect "B: 1 customer + 2 orders + 3 items + 1 note moved" "7" "$(printf '%s' "$OUT" | cut -d'|' -f2)"
expect "B: per-table counts" '{"public.orders": 2, "public.customers": 1, "public.item_notes": 1, "public.order_items": 3}' "$(printf '%s' "$OUT" | cut -d'|' -f3)"
expect "B: the rows are gone from the live tables" "0|0|0|0" "$(val "SELECT (SELECT count(*) FROM customers WHERE id=1)||'|'||(SELECT count(*) FROM orders WHERE customer_id=1)||'|'||(SELECT count(*) FROM order_items WHERE order_id::text LIKE 'aaaaaaaa-0000-4000-8000-00000000000_' AND order_id <> 'aaaaaaaa-0000-4000-8000-000000000003')||'|'||(SELECT count(*) FROM item_notes)")"
expect "B: every moved row is in the audit table with its ENTIRE row, equal to the snapshot" "7" "$(val "SELECT count(*) FROM snap s JOIN framework_audit_records a ON a.table_name=s.t AND a.record=s.j WHERE a.action='delete' AND a.removal_group='$GROUP'")"
expect "B: one removal group, actor + reason + task + request on every row" "7" "$(val "SELECT count(*) FROM framework_audit_records WHERE removal_group='$GROUP' AND actor_id='svc-cleaner' AND actor_kind='service' AND reason='test data cleanup' AND source_task='T-10621' AND request_id='req-2'")"
expect "B: depths: root 0, orders 1, items 2, notes 3" "customers:0,orders:1,order_items:2,item_notes:3" "$(val "SELECT string_agg(DISTINCT table_name||':'||removal_depth, ',' ORDER BY table_name||':'||removal_depth) FROM framework_audit_records WHERE removal_group='$GROUP'" | tr ',' '\n' | sort -t: -k2 | paste -sd, -)"
expect "B: column types are kept for the restore" "bytea" "$(val "SELECT column_types->>'raw' FROM framework_audit_records WHERE removal_group='$GROUP' AND table_name='order_items' LIMIT 1")"
expect "B: referenced (not referencing) rows are untouched" "2" "$(val "SELECT count(*) FROM products")"
expect "B: other customers' rows are untouched" "1|1" "$(val "SELECT (SELECT count(*) FROM orders WHERE customer_id=2)||'|'||(SELECT count(*) FROM customers WHERE id=2)")"

# ---------------------------------------------------------------- C. restore round-trip
expect "C: restore puts 7 rows back" "7" "$(val "SELECT o_rows FROM framework_audit_restore('$PLAT', 'system', '$GROUP', 'owner-1', 'user', 'removed by mistake', NULL, 'req-3', 'POST /audit/restore', 'plat', 't-1')")"
expect "C: restored rows are EQUAL to the originals (to_jsonb)" "7|7" "$(val "SELECT (SELECT count(*) FROM snap) || '|' || (SELECT count(*) FROM snap s WHERE s.j IN (SELECT to_jsonb(x) FROM customers x UNION ALL SELECT to_jsonb(x) FROM orders x UNION ALL SELECT to_jsonb(x) FROM order_items x UNION ALL SELECT to_jsonb(x) FROM item_notes x))")"
expect "C: the restore is recorded, delete records unchanged" "7|7" "$(val "SELECT count(*) FILTER (WHERE action='restore') || '|' || count(*) FILTER (WHERE action='delete') FROM framework_audit_records WHERE removal_group='$GROUP'")"
expect_error "C: a second restore of the group is refused" "SELECT * FROM framework_audit_restore('$PLAT', 'system', '$GROUP', 'o', 'user', 'again', NULL, NULL, NULL, NULL, NULL)" "framework_audit_already_restored"
expect "C: the identity sequence still issues new ids after the restore" "t" "$(val "INSERT INTO item_notes (order_id, line_no, note) VALUES ('aaaaaaaa-0000-4000-8000-000000000001', 1, 'n') RETURNING id > 1")"
sql -c "DELETE FROM item_notes WHERE note='n'" >/dev/null

# ---------------------------------------------------------------- D. refusals change nothing
before() { val "SELECT (SELECT count(*) FROM framework_audit_records)||'|'||(SELECT count(*) FROM customers)||'|'||(SELECT count(*) FROM orders)||'|'||(SELECT count(*) FROM customer_flags)||'|'||(SELECT count(*) FROM categories)"; }
B0="$(before)"
expect_error "D: SET NULL children are refused" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 3}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "ON DELETE SET NULL"
expect_error "D: a referencing table without a primary key is refused" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 4}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "has no primary key"
expect_error "D: a self-referencing table with referencing rows is a cycle" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'categories', '{\"id\": 1}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "cycle"
expect_error "D: the row bound is enforced" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 5}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, 10)" "more than 10 rows"
expect_error "D: an unknown row is refused" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 999}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "framework_audit_not_found"
expect_error "D: a pk that is not the primary key is refused" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"email\": \"x\"}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "exactly the primary key"
expect_error "D: a reason is required" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 2}', 'u', 'user', ' ', NULL, NULL, NULL, NULL, NULL, NULL)" "reason is required"
expect_error "D: audit records are never deleted" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'framework_audit_records', '{\"id\": 1}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "never deleted"
expect_error "D: max_rows above 10000 is refused" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 2}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, 10001)" "between 1 and 10000"
expect "D: every refusal left data and audit untouched" "$B0" "$(before)"
expect "D: a self-referencing row without referencing rows can be removed" "1" "$(val "SELECT o_rows FROM framework_audit_delete('$PLAT', 'system', 'categories', '{\"id\": 3}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)")"
expect "D: SET NULL foreign key without referencing rows does not block" "2" "$(val "SELECT o_rows FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 2}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)")"
G2="$(val "SELECT removal_group FROM framework_audit_records WHERE action='delete' AND table_name='customers' AND row_pk='{\"id\": \"2\"}'")"
sql -c "INSERT INTO customers (id, name) VALUES (2, 'Someone new')" >/dev/null
B1="$(before)"
expect_error "D: restore over a row that exists again is refused, naming it" "SELECT * FROM framework_audit_restore('$PLAT', 'system', '$G2', 'o', 'user', 'r', NULL, NULL, NULL, NULL, NULL)" 'a row of public.customers exists again'
expect "D: the refused restore put nothing back" "$B1" "$(before)"
sql -c "DELETE FROM customers WHERE id=2 AND name='Someone new'" >/dev/null
sql -c "UPDATE customers SET email='ravi@example.test' WHERE id=3" >/dev/null
expect_error "D: a unique key taken since fails the whole restore" "SELECT * FROM framework_audit_restore('$PLAT', 'system', '$G2', 'o', 'user', 'r', NULL, NULL, NULL, NULL, NULL)" "duplicate key"
expect "D: nothing of that group came back" "0|0" "$(val "SELECT (SELECT count(*) FROM customers WHERE id=2)||'|'||(SELECT count(*) FROM orders WHERE customer_id=2)")"
sql -c "UPDATE customers SET email=NULL WHERE id=3" >/dev/null
expect "D: after the conflict is gone the restore works" "2" "$(val "SELECT o_rows FROM framework_audit_restore('$PLAT', 'system', '$G2', 'o', 'user', 'r', NULL, NULL, NULL, NULL, NULL)")"

# ---------------------------------------------------------------- E. query
expect "E: a record's history includes the request that only READ it (key given as a number)" "create,update,retrieve,delete,restore" "$(val "SELECT string_agg(o_action, ',' ORDER BY o_id) FROM framework_audit_query('$PLAT', 'system', 'public', 'customers', '{\"id\": 1}', NULL, NULL, NULL, NULL, NULL, NULL, 200)")"
expect "E: the same history when the key is given as text" "5" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', NULL, 'customers', '{\"id\": \"1\"}', NULL, NULL, NULL, NULL, NULL, NULL, 200)")"
expect "E: another schema has no such history" "0" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', 'other', 'customers', '{\"id\": 1}', NULL, NULL, NULL, NULL, NULL, NULL, 200)")"
expect "E: by actor" "7" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', NULL, NULL, NULL, 'svc-cleaner', NULL, NULL, NULL, NULL, NULL, 200)")"
expect "E: by action + tenant" "1" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', NULL, NULL, NULL, NULL, 'retrieve', NULL, NULL, 't-1', NULL, 200)")"
expect "E: another tenant sees none of them" "0" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL, 't-2', NULL, 200)")"
expect "E: by time range (none in the future)" "0" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', NULL, NULL, NULL, NULL, NULL, now() + interval '1 day', NULL, NULL, NULL, 50)")"
expect "E: keyset pagination" "2" "$(val "SELECT count(*) FROM framework_audit_query('$PLAT', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, (SELECT min(id) + 2 FROM framework_audit_records), 50)")"
expect_error "E: limit above 200 is refused" "SELECT * FROM framework_audit_query('$PLAT', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 201)" "between 1 and 200"
expect_error "E: a pk filter needs a table" "SELECT * FROM framework_audit_query('$PLAT', 'system', NULL, NULL, '{\"id\":1}', NULL, NULL, NULL, NULL, NULL, NULL, 10)" "needs table_name"

# ---------------------------------------------------------------- F. owner check
expect_error "F: the owner check fails closed without the tenancy table" "SELECT framework_audit_is_tenant_owner('22222222-2222-4222-8222-222222222222', 'user', '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222')" "tenant_memberships"
sql -c "CREATE TABLE tenant_memberships (id UUID PRIMARY KEY, identity_id UUID NOT NULL, tenant_id UUID NOT NULL, is_tenant_owner BOOLEAN NOT NULL DEFAULT FALSE, status TEXT NOT NULL DEFAULT 'active');
        INSERT INTO tenant_memberships VALUES ('a0000000-0000-4000-8000-000000000001', '22222222-2222-4222-8222-222222222222', '11111111-1111-4111-8111-111111111111', true, 'active'),
                                              ('a0000000-0000-4000-8000-000000000002', '33333333-3333-4333-8333-333333333333', '11111111-1111-4111-8111-111111111111', false, 'active'),
                                              ('a0000000-0000-4000-8000-000000000003', '44444444-4444-4444-8444-444444444444', '11111111-1111-4111-8111-111111111111', true, 'suspended');" >/dev/null
expect "F: the active owner is an owner" "t" "$(val "SELECT framework_audit_is_tenant_owner('22222222-2222-4222-8222-222222222222', 'user', '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222')")"
expect "F: staff is not" "f" "$(val "SELECT framework_audit_is_tenant_owner('33333333-3333-4333-8333-333333333333', 'user', '11111111-1111-4111-8111-111111111111', '33333333-3333-4333-8333-333333333333')")"
expect "F: a suspended owner is not" "f" "$(val "SELECT framework_audit_is_tenant_owner('44444444-4444-4444-8444-444444444444', 'user', '11111111-1111-4111-8111-111111111111', '44444444-4444-4444-8444-444444444444')")"
expect "F: an owner of ANOTHER tenant is not" "f" "$(val "SELECT framework_audit_is_tenant_owner('22222222-2222-4222-8222-222222222222', 'user', '99999999-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222')")"

# ---------------------------------------------------------------- H. review cases: concurrency, partitions, RLS, drift
# H1: eight sessions create the same NEW month at once (the first write of a month on a busy platform)
PIDS=()
for i in $(seq 1 8); do
  ( sql -tA -c "BEGIN; SELECT _framework_audit_ensure_partition('$USR', 'user', '2033-05-10'); SELECT pg_sleep(0.3); COMMIT;" >/dev/null 2>"/tmp/ssp-audit-h1-$$-$i" ) &
  PIDS+=($!)
done
H1FAIL=0
for p in "${PIDS[@]}"; do wait "$p" || H1FAIL=$((H1FAIL + 1)); done
expect "H1: concurrent first writes of a month all succeed" "0" "$H1FAIL"
rm -f /tmp/ssp-audit-h1-$$-*
expect "H1: exactly one partition for that month, attached" "1" "$(val "SELECT count(*) FROM pg_inherits i JOIN pg_class c ON c.oid=i.inhrelid WHERE i.inhparent='framework_audit_records'::regclass AND c.relname='framework_audit_records_2033_05'")"
# H2: a long-running audit writer does not block creating (attaching) a new month's partition
( sql -tA -c "BEGIN; SELECT framework_audit_append('$PLAT', 'system', 'u','user',NULL,NULL,NULL,NULL,'[{\"action\":\"create\",\"table_name\":\"x\",\"row_pk\":{\"id\":1}}]'); SELECT pg_sleep(4); COMMIT;" >/dev/null 2>&1 ) &
HOLDER=$!
sleep 1
expect "H2: a new month is attached while another session holds an open audit write" "framework_audit_records_2034_01" "$(val "SET statement_timeout = '2500ms'; SELECT _framework_audit_ensure_partition('$USR', 'user', '2034-01-03')")"
wait "$HOLDER"
# M1: partitioned application tables
sql -c "CREATE TABLE events (id INT, at DATE, label TEXT, PRIMARY KEY (id, at)) PARTITION BY RANGE (at);
        CREATE TABLE events_2026 PARTITION OF events FOR VALUES FROM ('2026-01-01') TO ('2027-01-01');
        CREATE TABLE event_notes (id INT PRIMARY KEY, event_id INT NOT NULL, event_at DATE NOT NULL, FOREIGN KEY (event_id, event_at) REFERENCES events (id, at) ON DELETE CASCADE);
        INSERT INTO events VALUES (1, '2026-05-01', 'launch'); INSERT INTO event_notes VALUES (1, 1, '2026-05-01');" >/dev/null
expect_error "H: a partition as the root is refused (its children would cascade unrecorded)" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'events_2026', '{\"id\": 1, \"at\": \"2026-05-01\"}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "is a partition"
expect "H: the event note still exists after the refusal" "1" "$(val "SELECT count(*) FROM event_notes")"
expect "H: deleting through the partitioned table moves the row and its child" "2" "$(val "SELECT o_rows FROM framework_audit_delete('$PLAT', 'system', 'events', '{\"id\": 1, \"at\": \"2026-05-01\"}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)")"
GE="$(val "SELECT removal_group FROM framework_audit_records WHERE action='delete' AND table_name='events'")"
expect "H: ...and restores" "2|1" "$(val "SELECT o_rows FROM framework_audit_restore('$PLAT', 'system', '$GE', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)")|$(val "SELECT count(*) FROM event_notes")"
# M2: row-level security
sql -c "INSERT INTO customers (id, name) VALUES (6, 'Rls'); CREATE TABLE cards (id INT PRIMARY KEY, customer_id BIGINT REFERENCES customers (id)); INSERT INTO cards VALUES (1, 6); ALTER TABLE cards ENABLE ROW LEVEL SECURITY;" >/dev/null
expect_error "H: a table with row-level security on the way is refused" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 6}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)" "row-level security"
expect "H: nothing removed" "1|1" "$(val "SELECT (SELECT count(*) FROM customers WHERE id=6)||'|'||(SELECT count(*) FROM cards)")"
# M10: a column whose type changed since the removal
sql -c "CREATE TABLE typed (id INT PRIMARY KEY, v INT); INSERT INTO typed VALUES (1, 5);" >/dev/null
GT="$(val "SELECT o_removal_group FROM framework_audit_delete('$PLAT', 'system', 'typed', '{\"id\": 1}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL)")"
sql -c "ALTER TABLE typed ALTER COLUMN v TYPE TEXT" >/dev/null
expect_error "H: restore refuses a column whose type changed" "SELECT * FROM framework_audit_restore('$PLAT', 'system', '$GT', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)" "type of column(s) v changed"
expect "H: nothing restored" "0" "$(val "SELECT count(*) FROM typed")"
# M3: the row bound stops the walk early (does not fetch every child first)
expect_error "H: a wide fan-out is refused by the bound" "SELECT * FROM framework_audit_delete('$PLAT', 'system', 'customers', '{\"id\": 5}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, 3)" "more than 3 rows"

# ---------------------------------------------------------------- I. secret columns are blanked
SECRETS="password_hash password signin_password_hash portal_password_hash password_reset_token token token_hash access_token refresh_token id_token refresh_token_hash access_token_encrypted refresh_token_encrypted auth_code authorization_code user_code_hash device_code_hash device_token_hash device_token_plain code_hash code_verifier client_secret client_secret_hash secret_hash two_factor_secret totp_secret_enc totp_pending_enc backup_code_hashes rzp_key_secret_enc api_key apikey key_hash private_key email_verification_token verification_token cancel_token card_token encrypted_token otp_code pin refresh_expiry_secret TOTP_SECRET_ENC"
for c in $SECRETS; do expect "I: default pattern treats [$c] as secret" "t" "$(val "SELECT _framework_audit_is_secret('$USR', 'user', 'public','any','$c')")"; done
PLAIN="id name email phone pincode request_hash ip_hash img_hash commit_hash token_expires_at refresh_expires_at password_changed_at password_version totp_enabled totp_confirmed_at totp_last_step rzp_secret_last4 token_type token_id client_id scope revoked_at has_password is_active hsn_code plan_code code currency invoice_hash"
for c in $PLAIN; do expect "I: [$c] is NOT secret" "f" "$(val "SELECT _framework_audit_is_secret('$USR', 'user', 'public','any','$c')")"; done

sql <<'SQL'
CREATE TABLE accounts (id INT PRIMARY KEY, email TEXT, pincode TEXT, password_hash TEXT NOT NULL, api_key TEXT, access_token_encrypted BYTEA,
  refresh_token TEXT, id_token TEXT, auth_code TEXT, code_verifier TEXT, client_secret TEXT, token_hash TEXT, totp_secret_enc TEXT,
  totp_enabled BOOLEAN, token_expires_at TIMESTAMPTZ, request_hash TEXT, scope TEXT, legacy_pin TEXT);
CREATE TABLE social_users (id INT PRIMARY KEY, email TEXT, password_hash TEXT, api_key TEXT NOT NULL DEFAULT 'none', refresh_token TEXT, pincode TEXT);
INSERT INTO accounts VALUES (1, 'pii@example.test', '560001', '$2y$hash-1', 'key-AAA', '\xdeadbeef', 'rt-1', 'idt-1', 'code-1', 'ver-1', 'cs-1', 'th-1', 'totp-1',
  TRUE, '2030-01-01 00:00+00', 'rq-1', 'read write', 'keepme');
INSERT INTO social_users VALUES (1, 'oauth@example.test', NULL, 'key-BBB', 'rt-2', '560002');
SQL
sql -c "CREATE TABLE snapa AS SELECT to_jsonb(x) j FROM accounts x WHERE id=1" >/dev/null
GA="$(val "SELECT o_removal_group FROM framework_audit_delete('$PLAT', 'system', 'accounts', '{\"id\": 1}', 'u', 'user', 'secrets', NULL, NULL, NULL, NULL, NULL, NULL)")"
REC="SELECT record FROM framework_audit_records WHERE removal_group='$GA' AND action='delete'"
for c in password_hash api_key access_token_encrypted refresh_token id_token auth_code code_verifier client_secret token_hash totp_secret_enc; do
  expect "I: deleted row: [$c] is blanked" "[blanked]" "$(val "SELECT ($REC)->>'$c'")"
done
expect "I: deleted row: no secret value anywhere in the audit copy" "0" "$(val "SELECT count(*) FROM framework_audit_records WHERE removal_group='$GA' AND record::text ~ '(hash-1|key-AAA|deadbeef|rt-1|idt-1|code-1|ver-1|cs-1|th-1|totp-1)'")"
expect "I: deleted row: every other column intact (PII, metadata, plain)" "pii@example.test|560001|true|2030-01-01T00:00:00+00:00|rq-1|read write|keepme" "$(val "SELECT concat_ws('|', ($REC)->>'email', ($REC)->>'pincode', ($REC)->>'totp_enabled', ($REC)->>'token_expires_at', ($REC)->>'request_hash', ($REC)->>'scope', ($REC)->>'legacy_pin')")"
expect "I: deleted row: exactly the secret keys differ from the original" "10" "$(val "SELECT count(*) FROM jsonb_each((SELECT j FROM snapa)) o JOIN jsonb_each(($REC)) a USING (key) WHERE o.value IS DISTINCT FROM a.value")"
expect_error "I: restore of a NOT NULL secret without default is refused, naming the column" "SELECT * FROM framework_audit_restore('$PLAT', 'system', '$GA', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)" "framework_audit_restore_secret_required: public.accounts: column(s) password_hash"
expect "I: refused restore restored nothing" "0" "$(val "SELECT count(*) FROM accounts")"

# NULL secret stays NULL, a secret with a default is restored, bytea/others fine, warning returned, marker never written
GS="$(val "SELECT o_removal_group FROM framework_audit_delete('$PLAT', 'system', 'social_users', '{\"id\": 1}', 'u', 'user', 'secrets', NULL, NULL, NULL, NULL, NULL, NULL)")"
RS="SELECT record FROM framework_audit_records WHERE removal_group='$GS' AND action='delete'"
expect "I: a NULL secret stays NULL (no password) while a set one is blanked" "null|[blanked]|[blanked]|oauth@example.test|560002" "$(val "SELECT concat_ws('|', coalesce(jsonb_typeof(($RS)->'password_hash'), 'x'), ($RS)->>'api_key', ($RS)->>'refresh_token', ($RS)->>'email', ($RS)->>'pincode')")"
expect "I: restore returns the blanked columns as a warning" '{"public.social_users": ["api_key", "refresh_token"]}' "$(val "SELECT o_blanked FROM framework_audit_restore('$PLAT', 'system', '$GS', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)")"
expect "I: restored: secrets NULL / default, never the marker; other columns as they were" "oauth@example.test|560002|none" "$(val "SELECT concat_ws('|', email, pincode, password_hash, api_key, refresh_token) FROM social_users WHERE id=1")"
expect "I: the marker text never reached a live table" "0" "$(val "SELECT count(*) FROM social_users WHERE to_jsonb(social_users)::text LIKE '%blanked%'")"

# updates: old and new blanked, other changed columns kept; NULL -> value shows the set
UP='[{"action":"update","table_name":"social_users","row_pk":{"id":1},"changes":{"refresh_token":["old-secret","new-secret"],"password_hash":[null,"$2y$x"],"email":["a@x.test","b@x.test"],"api_key":["k1",null]}}]'
sql -tA -c "SELECT framework_audit_append('$PLAT', 'system', 'u','user',NULL,NULL,NULL,NULL,'$UP')" >/dev/null
expect "I: update: secret old/new blanked, NULL kept, other columns intact" '{"email": ["a@x.test", "b@x.test"], "api_key": ["[blanked]", null], "password_hash": [null, "[blanked]"], "refresh_token": ["[blanked]", "[blanked]"]}' "$(val "SELECT changes FROM framework_audit_records WHERE action='update' AND table_name='social_users' ORDER BY id DESC LIMIT 1")"
expect "I: update: no secret value stored" "0" "$(val "SELECT count(*) FROM framework_audit_records WHERE action='update' AND table_name='social_users' AND changes::text ~ '(old-secret|new-secret|2y|k1)'")"

# numbers / booleans are business data, never blanked; more default names
sql <<'SQL'
CREATE TABLE tickets (id INT PRIMARY KEY, token_number INT, token_valid BOOLEAN, mgmt_secret_gen INT, refresh_token TEXT);
INSERT INTO tickets VALUES (1, 42, TRUE, 3, 'rt-t');
SQL
sql -tA -c "SELECT framework_audit_delete('$PLAT', 'system', 'tickets', '{\"id\": 1}', 'u', 'user', 'typed', NULL, NULL, NULL, NULL, NULL, NULL)" >/dev/null
expect "I: number / boolean columns with secret-looking names keep their values, the text secret is blanked" "42|true|3|[blanked]" "$(val "SELECT concat_ws('|', record->>'token_number', record->>'token_valid', record->>'mgmt_secret_gen', record->>'refresh_token') FROM framework_audit_records WHERE table_name='tickets' AND action='delete'")"
expect "I: update of number/boolean keeps old/new, text secret blanked" '{"token_number": [1, 2], "refresh_token": ["[blanked]", "[blanked]"]}' "$(sql -tA -c "SELECT framework_audit_append('$PLAT', 'system', 'u','user',NULL,NULL,NULL,NULL,'[{\"action\":\"update\",\"table_name\":\"tickets\",\"row_pk\":{\"id\":1},\"changes\":{\"token_number\":[1,2],\"refresh_token\":[\"a\",\"b\"]}}]')" >/dev/null; val "SELECT changes FROM framework_audit_records WHERE action='update' AND table_name='tickets'")"
for c in recovery_code verification_code reset_code magic_code access_key signing_key hmac_key license_key otp_hash pin_hash oauth_tokens push_tokens passcode salt credentials; do expect "I: default pattern treats [$c] as secret" "t" "$(val "SELECT _framework_audit_is_secret('$USR', 'user', 'public','any','$c')")"; done

# a secret PRIMARY KEY (token hash): never stored in row_pk, create/update/retrieve either; restore skips that row, restores the rest
sql <<'SQL'
CREATE TABLE sessions_x (id INT PRIMARY KEY, label TEXT);
CREATE TABLE session_tokens (token_hash TEXT PRIMARY KEY, session_id INT NOT NULL REFERENCES sessions_x (id), note TEXT);
INSERT INTO sessions_x VALUES (1, 'phone');
INSERT INTO session_tokens VALUES ('sha256-SECRETKEY', 1, 'n1');
SQL
RC="$(val "SELECT o_removal_group || '|' || o_rows FROM framework_audit_delete('$PLAT', 'system', 'sessions_x', '{\"id\": 1}', 'u', 'user', 'secret pk', NULL, NULL, NULL, NULL, NULL, NULL)")"
GP="${RC%%|*}"
expect "I: secret primary key is blanked in row_pk and record; 2 rows moved" "[blanked]|[blanked]|2" "$(val "SELECT (SELECT row_pk->>'token_hash' FROM framework_audit_records WHERE removal_group='$GP' AND table_name='session_tokens') || '|' || (SELECT record->>'token_hash' FROM framework_audit_records WHERE removal_group='$GP' AND table_name='session_tokens') || '|' || '${RC##*|}'")"
expect "I: secret primary key value is nowhere in the audit table" "0" "$(val "SELECT count(*) FROM framework_audit_records WHERE row_pk::text LIKE '%SECRETKEY%' OR record::text LIKE '%SECRETKEY%'")"
OUTR="$(val "SELECT o_rows || '|' || o_skipped::text FROM framework_audit_restore('$PLAT', 'system', '$GP', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)")"
expect "I: restore skips the secret-key row, restores the parent, reports the skip" '1|{"public.session_tokens": 1}' "$OUTR"
expect "I: parent is back, token row is not" "1|0" "$(val "SELECT (SELECT count(*) FROM sessions_x) || '|' || (SELECT count(*) FROM session_tokens)")"
sql -tA -c "SELECT framework_audit_append('$PLAT', 'system', 'u','user',NULL,NULL,NULL,NULL,'[{\"action\":\"create\",\"table_name\":\"session_tokens\",\"row_pk\":{\"token_hash\":\"sha256-SECRETKEY2\"}},{\"action\":\"retrieve\",\"table_name\":\"session_tokens\",\"row_pks\":[{\"token_hash\":\"sha256-SECRETKEY3\"}]},{\"action\":\"update\",\"table_name\":\"session_tokens\",\"row_pk\":{\"token_hash\":\"sha256-SECRETKEY4\"},\"changes\":{\"note\":[\"a\",\"b\"]}}]')" >/dev/null
expect "I: create / retrieve / update keys on a secret pk are blanked, nothing leaks" "0" "$(val "SELECT count(*) FROM framework_audit_records WHERE row_pk::text LIKE '%SECRETKEY%' OR row_pks::text LIKE '%SECRETKEY%'")"
expect "I: retrieve keeps its shape" '[{"token_hash": "[blanked]"}]' "$(val "SELECT row_pks FROM framework_audit_records WHERE action='retrieve' AND table_name='session_tokens'")"

# platform override: add a secret column, exempt a default one; table-specific and global scopes
sql -c "CREATE OR REPLACE FUNCTION _framework_audit_secret_overrides(p_actor UUID, p_scope TEXT) RETURNS JSONB LANGUAGE plpgsql IMMUTABLE AS \$\$ BEGIN RETURN '{\"public.accounts\": {\"secret\": [\"legacy_pin\"], \"keep\": [\"api_key\"]}, \"*\": {\"secret\": [\"scope\"]}}'::JSONB; END; \$\$" >/dev/null
expect "I: override: table-specific secret, keep and global secret" "t|f|t|f" "$(val "SELECT concat_ws('|', _framework_audit_is_secret('$USR', 'user', 'public','accounts','legacy_pin'), _framework_audit_is_secret('$USR', 'user', 'public','accounts','api_key'), _framework_audit_is_secret('$USR', 'user', 'public','other','scope'), _framework_audit_is_secret('$USR', 'user', 'public','other','legacy_pin'))")"
expect "I: override applies to the audit copy (kept api_key stays, legacy_pin blanked)" "key-Z|[blanked]" "$(val "SELECT concat_ws('|', r->>'api_key', r->>'legacy_pin') FROM _framework_audit_blank_row('$USR', 'user', 'public','accounts','{\"api_key\":\"key-Z\",\"legacy_pin\":\"1234\",\"password_hash\":\"h\"}'::jsonb,'row') r")"
sql -f /dev/stdin <"$T/functions/_framework_audit_secret_overrides.pgsql.template" >/dev/null
expect "I: the shipped override returns to defaults" "{}" "$(val "SELECT _framework_audit_secret_overrides('$USR', 'user')")"

# ---------------------------------------------------------------- J. 16.2: removal group, erase_after, erase sweep, upgrade migration
sql >/dev/null <<'SQL'
CREATE TABLE j_owner (id INT PRIMARY KEY, label TEXT);
CREATE TABLE j_child (id INT PRIMARY KEY, owner_id INT NOT NULL REFERENCES j_owner (id), note TEXT);
INSERT INTO j_owner VALUES (1, 'a'), (2, 'b'), (3, 'c');
INSERT INTO j_child VALUES (10, 1, 'x'), (20, 2, 'y');
SQL
JG='cccccccc-0000-4000-8000-000000000001'
expect "J: a named removal group is used for BOTH deletes of one request" "$JG|$JG" "$(val "SELECT (SELECT o_removal_group FROM framework_audit_delete('$JOB', 'system', 'j_owner', '{\"id\": 1}', 'u', 'user', 'tenant removal', 'T-1', 'req-j', 'deprovision', 'plat', NULL, 1000, '$JG', '2027-01-01T00:00:00+00:00')) || '|' || (SELECT o_removal_group FROM framework_audit_delete('$JOB', 'system', 'j_owner', '{\"id\": 2}', 'u', 'user', 'tenant removal', 'T-1', 'req-j', 'deprovision', 'plat', NULL, 1000, '$JG', '2027-01-01T00:00:00+00:00'))")"
expect "J: every archived row (parents and children) carries erase_after" "4|4" "$(val "SELECT count(*) || '|' || count(erase_after) FROM framework_audit_records WHERE removal_group = '$JG'")"
JU="$(val "SELECT o_removal_group FROM framework_audit_delete('$PLAT', 'system', 'j_owner', '{\"id\": 3}', 'u', 'user', 'no date', NULL, NULL, NULL, NULL, NULL, 1000)")"
expect "J: a delete without a date keeps erase_after NULL (kept forever)" "1|0" "$(val "SELECT count(*) || '|' || count(erase_after) FROM framework_audit_records WHERE removal_group = '$JU'")"
expect_error "J: the sweep refuses a bad limit" "SELECT * FROM framework_audit_erase_expired('$JOB', 'system', now(), 0)" "framework_audit_invalid"
expect "J: nothing is erased before its date" "0" "$(val "SELECT o_erased FROM framework_audit_erase_expired('$JOB', 'system', '2026-12-31T00:00:00+00:00', 100)")"
expect "J: restoring a dated group before its date brings all 4 rows back" "4" "$(val "SELECT o_rows FROM framework_audit_restore('$PLAT', 'system', '$JG', 'u', 'user', 'undo', NULL, NULL, NULL, NULL, NULL)")"
JG2='cccccccc-0000-4000-8000-000000000002'
sql >/dev/null -c "SELECT * FROM framework_audit_delete('$JOB', 'system', 'j_owner', '{\"id\": 1}', 'u', 'user', 'again', NULL, NULL, NULL, NULL, NULL, 1000, '$JG2'::uuid, '2027-01-01T00:00:00+00:00'::timestamptz)" || echo "FAIL: J second removal"
expect "J: after the date the sweep destroys the dated group and reports counts only" "t" "$(val "SELECT (o_erased >= 2 AND o_groups ? '$JG2') FROM framework_audit_erase_expired('$JOB', 'system', '2027-06-01T00:00:00+00:00', 100)")"
expect "J: the erased group has no rows left" "0" "$(val "SELECT count(*) FROM framework_audit_records WHERE removal_group = '$JG2'")"
expect "J: the undated removal is never erased" "1" "$(val "SELECT count(*) FROM framework_audit_records WHERE removal_group = '$JU'")"
expect "J: non-delete records are never erased" "t" "$(val "SELECT count(*) > 0 FROM framework_audit_records WHERE action <> 'delete'")"
# upgrade path: a table from before 16.2 gets the column from the migration, twice, without touching rows
sql >/dev/null -c "ALTER TABLE framework_audit_records DROP COLUMN erase_after" 2>/dev/null
load "$T/migrations/framework_audit_erase_after.pgsql.template"
load "$T/migrations/framework_audit_erase_after.pgsql.template"
expect "J: the migration (run twice) restores the erase_after column" "1" "$(val "SELECT count(*) FROM information_schema.columns WHERE table_name = 'framework_audit_records' AND column_name = 'erase_after'")"

# ---------------------------------------------------------------- K. actor contract: refused with no actor, refused for the wrong kind (one pair per scope)
# member (append, ensure_partition, ...): NULL -> actor_required; public reader -> actor_not_allowed
expect_error "K member: append with no actor is refused (actor_required)" "SELECT framework_audit_append(NULL, 'system', 'u','user',NULL,NULL,NULL,NULL,'[]')" "actor_required"
expect_error "K member: append by a public reader is refused (actor_not_allowed)" "SELECT framework_audit_append('$PUB', 'system', 'u','user',NULL,NULL,NULL,NULL,'[]')" "actor_not_allowed"
expect_error "K member: ensure_partition with the nil actor is refused (actor_required)" "SELECT _framework_audit_ensure_partition('$NIL', NULL, now())" "actor_required"
# system (erase_expired: the retention job only): NULL -> actor_required; a person -> actor_not_allowed
expect_error "K system: erase_expired with no actor is refused (actor_required)" "SELECT * FROM framework_audit_erase_expired(NULL, 'system', now(), 10)" "actor_required"
expect_error "K system: erase_expired by a person is refused (actor_not_allowed)" "SELECT * FROM framework_audit_erase_expired('$USR', 'system', now(), 10)" "actor_not_allowed"
# role 'owner' (delete, restore, query): NULL -> actor_required; a public reader -> actor_not_allowed; a person without the role -> actor_not_allowed
expect_error "K role: delete with no actor is refused (actor_required)" "SELECT * FROM framework_audit_delete(NULL, 'system', 'customers', '{\"id\": 5}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)" "actor_required"
expect_error "K role: delete by a public reader is refused (actor_not_allowed)" "SELECT * FROM framework_audit_delete('$PUB', 'system', 'customers', '{\"id\": 5}', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)" "actor_not_allowed"
expect_error "K role: restore with no actor is refused (actor_required)" "SELECT * FROM framework_audit_restore(NULL, 'system', 'dddddddd-0000-4000-8000-000000000001', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)" "actor_required"
expect_error "K role: restore by a public reader is refused (actor_not_allowed)" "SELECT * FROM framework_audit_restore('$PUB', 'system', 'dddddddd-0000-4000-8000-000000000001', 'u', 'user', 'r', NULL, NULL, NULL, NULL, NULL)" "actor_not_allowed"
expect_error "K role: query by a person without the owner role is refused (actor_not_allowed)" "SELECT * FROM framework_audit_query('$USR', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 10)" "actor_not_allowed"
expect_error "K role: query with no actor is refused (actor_required)" "SELECT * FROM framework_audit_query(NULL, 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 10)" "actor_required"
# self (owner check: a person may ask only about themselves): NULL -> actor_required; public reader -> actor_not_allowed
expect_error "K self: owner check with no actor is refused (actor_required)" "SELECT framework_audit_is_tenant_owner(NULL, 'user', '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222')" "actor_required"
expect_error "K self: owner check by a public reader is refused (actor_not_allowed)" "SELECT framework_audit_is_tenant_owner('$PUB', 'user', '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222')" "actor_not_allowed"
expect_error "K self: owner check about someone else is refused (actor_not_allowed)" "SELECT framework_audit_is_tenant_owner('22222222-2222-4222-8222-222222222222', 'user', '11111111-1111-4111-8111-111111111111', '33333333-3333-4333-8333-333333333333')" "actor_not_allowed"

# ---------------------------------------------------------------- G. overhead
MS="$(val "DO \$\$ DECLARE b TIMESTAMPTZ := clock_timestamp(); BEGIN FOR i IN 1..500 LOOP PERFORM framework_audit_append('$PLAT', 'system', 'u','user','r','GET /x','p','t','[{\"action\":\"retrieve\",\"table_name\":\"orders\",\"row_pks\":[{\"id\":1},{\"id\":2},{\"id\":3}]},{\"action\":\"update\",\"table_name\":\"orders\",\"row_pk\":{\"id\":1},\"changes\":{\"total\":[1,2]}}]'); END LOOP; CREATE TEMP TABLE perf AS SELECT round((extract(epoch FROM clock_timestamp() - b) * 1000 / 500)::numeric, 3) AS ms; END \$\$; SELECT ms FROM perf")"
echo "info - in-database cost of one flush call (1 retrieve + 1 update entry), mean of 500: ${MS} ms"

echo
if [ "$FAILS" -eq 0 ]; then echo "ALL AUDIT-TRAIL SQL CHECKS PASSED"; exit 0; fi
echo "$FAILS CHECK(S) FAILED"; exit 1
