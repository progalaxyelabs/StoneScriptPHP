#!/usr/bin/env bash
# Real-Postgres check (no mocks) of the PostgreSQL functions that replaced SQL built in PHP in 17.0:
#   - StandaloneAuth schema (src/Auth/StandaloneAuth/Schema)
#   - email-password scaffold functions (src/Templates/Auth/email-password/functions)
#   - RBAC seed + rbac_create_super_admin (src/Templates/Seeders, src/Templates/Migrations)
# Applied in the gateway's deploy order: functions FIRST (old/empty schema), then migrations/tables.
# Needs docker + postgres:16-alpine. Run: bash tests/Integration/sql/one-db-api-sql.test.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
T="$ROOT/src/Templates"
MT="$T/Tenancy/main"
C="ssp-onedb-$$"
docker run -d --rm --network none --name "$C" -e POSTGRES_PASSWORD=x postgres:16-alpine >/dev/null
trap 'docker stop "$C" >/dev/null 2>&1 || true' EXIT
for i in $(seq 1 40); do docker exec "$C" pg_isready -U postgres >/dev/null 2>&1 && break; sleep 1; done
sleep 2
q() { docker exec -i "$C" psql -U postgres -d "$DB" -v ON_ERROR_STOP=1 -tA "$@"; }
# Main-database actor contract: every function here calls framework_assert_actor FIRST with (actor id, actor role).
# AP = platform service account (accepted by the 'system' and 'public' scopes), AV = public reader (the 'public' scope only),
# PERSON = a person's identity, not a service account (refused by both scopes).
AP=aaaaaaaa-0000-4000-8000-00000000a001
AV=aaaaaaaa-0000-4000-8000-00000000a002
PERSON=eeeeeeee-0000-4000-8000-00000000e001
actors() { # loads the assert + service-account table into the current database, then seeds the two service accounts
  q < "$MT/tables/framework_service_actors.pgsql.template" >/dev/null
  q < "$MT/functions/framework_assert_actor.pgsql.template" >/dev/null
  q -c "INSERT INTO framework_service_actors (id, name, kind) VALUES ('$AP','platform','platform'),('$AV','visitor','public_reader')" >/dev/null
}
newdb() { DB="$1"; docker exec "$C" psql -U postgres -v ON_ERROR_STOP=1 -qc "CREATE DATABASE $1" >/dev/null; actors; }
fail=0
check() { if [ "$2" != "$3" ]; then echo "FAIL: $1 (got '$2', want '$3')"; fail=1; else echo "ok - $1"; fi; }
raises() { local out; out=$(q -c "$2" 2>&1 || true); case "$out" in *"$3"*) echo "ok - $1";; *) echo "FAIL: $1 ($out)"; fail=1;; esac; }

# ---------------------------------------------------------------- StandaloneAuth
newdb sa
S="$ROOT/src/Auth/StandaloneAuth/Schema"
for f in "$S"/functions/*.pgsql; do q < "$f" >/dev/null; done        # functions first, tables do not exist yet
for f in "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
for f in "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done            # idempotent re-run
raises "sa: NULL actor is refused"               "SELECT count(*) FROM auth_sa_find_user_by_email(NULL, NULL, 'x@example.test')" "actor_required"
raises "sa: a person is not the public reader"   "SELECT count(*) FROM auth_sa_find_user_by_email('$PERSON', NULL, 'x@example.test')" "actor_not_allowed"
check "sa: create user returns an id"            "$(q -c "SELECT count(*) FROM auth_sa_create_user('$AV', NULL, 'Ann@Example.test','h1','Ann')")" 1
check "sa: same email, other case, no row"       "$(q -c "SELECT count(*) FROM auth_sa_create_user('$AV', NULL, 'ann@example.TEST','h2','Dup')")" 0
check "sa: only one account exists"              "$(q -c "SELECT count(*) FROM auth_standalone_users")" 1
check "sa: find by email is case-insensitive"    "$(q -c "SELECT o_password_hash FROM auth_sa_find_user_by_email('$AV', NULL, 'ANN@example.test')")" h1
check "sa: unknown email finds nothing"          "$(q -c "SELECT count(*) FROM auth_sa_find_user_by_email('$AV', NULL, 'nobody@example.test')")" 0
UID1="$(q -c "SELECT id FROM auth_standalone_users")"
check "sa: store refresh token"                  "$(q -c "SELECT o_stored FROM auth_sa_store_refresh_token('$AV', NULL, $UID1,'hashA',NOW()+interval '1 day')")" 1
check "sa: storing the same hash again is a no-op" "$(q -c "SELECT o_stored FROM auth_sa_store_refresh_token('$AV', NULL, $UID1,'hashA',NOW()+interval '1 day')")" 0
check "sa: token resolves to its user"           "$(q -c "SELECT o_email FROM auth_sa_find_refresh_token_user('$AV', NULL, 'hashA')")" Ann@Example.test
q -c "SELECT auth_sa_store_refresh_token('$AV', NULL, $UID1,'hashOld',NOW()-interval '1 second')" >/dev/null
check "sa: expired token resolves to nobody"     "$(q -c "SELECT count(*) FROM auth_sa_find_refresh_token_user('$AV', NULL, 'hashOld')")" 0
q -c "SELECT auth_sa_store_refresh_token('$AV', NULL, $UID1,'hashB',NOW()+interval '1 day')" >/dev/null
check "sa: storing reaps expired rows"           "$(q -c "SELECT count(*) FROM auth_standalone_refresh_tokens WHERE token_hash='hashOld'")" 0
check "sa: delete revokes"                       "$(q -c "SELECT o_deleted FROM auth_sa_delete_refresh_token('$AV', NULL, 'hashA')")" 1
check "sa: revoked token resolves to nobody"     "$(q -c "SELECT count(*) FROM auth_sa_find_refresh_token_user('$AV', NULL, 'hashA')")" 0
check "sa: deleting again is a no-op"            "$(q -c "SELECT o_deleted FROM auth_sa_delete_refresh_token('$AV', NULL, 'hashA')")" 0
q -c "DELETE FROM auth_standalone_users" >/dev/null
check "sa: deleting the user removes its tokens" "$(q -c "SELECT count(*) FROM auth_standalone_refresh_tokens")" 0

# ---------------------------------------------------------------- StandaloneAuth: copy pre-17.0 data (UPGRADE-17)
COPY_SQL="$ROOT/docs/upgrading/sql/standalone-auth-copy-from-16.sql"
OLD_DDL="CREATE TABLE users (id SERIAL PRIMARY KEY, email VARCHAR(255) UNIQUE NOT NULL, password_hash VARCHAR(255) NOT NULL,
  name VARCHAR(255), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE refresh_tokens (id SERIAL PRIMARY KEY, user_id INTEGER NOT NULL, token VARCHAR(512) UNIQUE NOT NULL,
  expires_at TIMESTAMP NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE);"
newdb sacopy
q -c "$OLD_DDL" >/dev/null                                                         # the tables 16.x created at runtime
q -c "INSERT INTO users (id, email, password_hash, name) VALUES (5,'old@example.test','oldhash','Old');
      INSERT INTO refresh_tokens (user_id, token, expires_at) VALUES (5,'rawtok',NOW()+interval '1 day'), (5,'deadtok',NOW()-interval '1 day');
      SELECT setval('users_id_seq', 5);" >/dev/null
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
q < "$COPY_SQL" >/dev/null
q < "$COPY_SQL" >/dev/null                                                          # re-run is a no-op
RAW_HASH="$(printf '%s' rawtok | sha256sum | cut -d' ' -f1)"                       # = PHP hash('sha256', ...)
check "sacopy: old account copied with its id"   "$(q -c "SELECT id || ':' || o_password_hash FROM auth_standalone_users, auth_sa_find_user_by_email('$AV', NULL, 'OLD@example.test')")" 5:oldhash
check "sacopy: an old live token still works"    "$(q -c "SELECT o_user_id FROM auth_sa_find_refresh_token_user('$AV', NULL, '$RAW_HASH')")" 5
check "sacopy: raw token is not stored"          "$(q -c "SELECT count(*) FROM auth_standalone_refresh_tokens WHERE token_hash IN ('rawtok','deadtok')")" 0
check "sacopy: expired tokens are not copied"    "$(q -c "SELECT count(*) FROM auth_standalone_refresh_tokens")" 1
check "sacopy: re-run copied nothing twice"      "$(q -c "SELECT count(*) FROM auth_standalone_users")" 1
check "sacopy: new ids continue after old ones"  "$(q -c "SELECT o_id FROM auth_sa_create_user('$AV', NULL, 'new@example.test','h','New')")" 6
check "sacopy: old tables left untouched"        "$(q -c "SELECT (SELECT count(*) FROM users) || ':' || (SELECT count(*) FROM refresh_tokens)")" 1:2
newdb sadupe
q -c "$OLD_DDL" >/dev/null
q -c "INSERT INTO users (email, password_hash) VALUES ('Dup@example.test','a'), ('dup@example.test','b')" >/dev/null
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
DUPE_OUT="$(q < "$COPY_SQL" 2>&1 || true)"
check "sadupe: case-only duplicate emails refuse" "$(grep -c 'dup@example.test. Merge them first' <<<"$DUPE_OUT")" 1
check "sadupe: refusal copied nothing"           "$(q -c "SELECT count(*) FROM auth_standalone_users")" 0
# Someone signed up on 17.0 before the copy ran. Every shape must refuse and move nothing:
#   victim   - registers the old account's email and gets its id 1 (registration does not prove email ownership)
#   id       - another email, but gets id 1 (ids restart at 1 in the 17.0 table)
#   email    - the old email in another case, another id
#   fresh    - an unrelated account with a fresh id and email (still not a copy: the copy must run first)
A_HASH="$(printf '%s' atok | sha256sum | cut -d' ' -f1)"
for kind in victim id email fresh; do
  newdb "saclash_$kind"
  q -c "$OLD_DDL" >/dev/null
  q -c "INSERT INTO users (id, email, password_hash) VALUES (1,'a@example.test','ha');
        INSERT INTO refresh_tokens (user_id, token, expires_at) VALUES (1,'atok',NOW()+interval '1 day');
        SELECT setval('users_id_seq', 1);" >/dev/null
  for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
  case "$kind" in
    victim) q -c "SELECT auth_sa_create_user('$AV', NULL, 'a@example.test','attackerhash','Mallory')" >/dev/null ;;
    id)     q -c "SELECT auth_sa_create_user('$AV', NULL, 'b@example.test','hb','B')" >/dev/null ;;
    email)  q -c "INSERT INTO auth_standalone_users (id, email, password_hash) VALUES (9,'A@example.test','hx')" >/dev/null ;;
    fresh)  q -c "INSERT INTO auth_standalone_users (id, email, password_hash) VALUES (50,'c@example.test','hc')" >/dev/null ;;
  esac
  CLASH_OUT="$(q < "$COPY_SQL" 2>&1 || true)"
  check "saclash_$kind: refuses"                  "$(grep -c 'already holds accounts that were not copied' <<<"$CLASH_OUT")" 1
  check "saclash_$kind: no token was handed over" "$(q -c "SELECT count(*) FROM auth_standalone_refresh_tokens")" 0
  check "saclash_$kind: old token resolves to nobody" "$(q -c "SELECT count(*) FROM auth_sa_find_refresh_token_user('$AV', NULL, '$A_HASH')")" 0
  check "saclash_$kind: no account was copied"    "$(q -c "SELECT count(*) FROM auth_standalone_users")" 1
  if [ "$kind" = victim ]; then
    check "saclash_victim: still the sign-up's own hash" "$(q -c "SELECT password_hash FROM auth_standalone_users")" attackerhash
  fi
done
# A session logged out on 17.0 after the copy is not brought back by a re-run.
newdb salogout
q -c "$OLD_DDL" >/dev/null
q -c "INSERT INTO users (id, email, password_hash) VALUES (1,'a@example.test','ha');
      INSERT INTO refresh_tokens (user_id, token, expires_at) VALUES (1,'atok',NOW()+interval '1 day');" >/dev/null
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
q < "$COPY_SQL" >/dev/null
check "salogout: old token works after the copy" "$(q -c "SELECT o_email FROM auth_sa_find_refresh_token_user('$AV', NULL, '$A_HASH')")" a@example.test
check "salogout: logout deletes it"              "$(q -c "SELECT o_deleted FROM auth_sa_delete_refresh_token('$AV', NULL, '$A_HASH')")" 1
q < "$COPY_SQL" >/dev/null
check "salogout: re-run does not revive it"      "$(q -c "SELECT count(*) FROM auth_sa_find_refresh_token_user('$AV', NULL, '$A_HASH')")" 0
check "salogout: re-run copied no account twice" "$(q -c "SELECT count(*) FROM auth_standalone_users")" 1
# An account deleted on 17.0 after the copy is not restored (with its old sessions) by a re-run.
newdb sadeleted
q -c "$OLD_DDL" >/dev/null
q -c "INSERT INTO users (id, email, password_hash) VALUES (1,'a@example.test','ha'), (2,'b@example.test','hb');
      INSERT INTO refresh_tokens (user_id, token, expires_at) VALUES (1,'atok',NOW()+interval '1 day');" >/dev/null
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
q < "$COPY_SQL" >/dev/null
q -c "DELETE FROM auth_standalone_users WHERE id = 1" >/dev/null
DEL_OUT="$(q < "$COPY_SQL" 2>&1 || true)"
check "sadeleted: re-run refuses"                "$(grep -c 'already ran, and old accounts (id 1)' <<<"$DEL_OUT")" 1
check "sadeleted: account stays deleted"         "$(q -c "SELECT count(*) FROM auth_standalone_users WHERE id = 1")" 0
check "sadeleted: its old session stays gone"    "$(q -c "SELECT count(*) FROM auth_sa_find_refresh_token_user('$AV', NULL, '$A_HASH')")" 0
# A re-run from a session in another TimeZone refuses (it cannot prove the rows are copies) and says why.
newdb satz
q -c "$OLD_DDL" >/dev/null
q -c "INSERT INTO users (id, email, password_hash, created_at) VALUES (1,'a@example.test','ha','2025-01-01 10:00');" >/dev/null
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
q < <(printf "SET TIME ZONE 'UTC';\n"; cat "$COPY_SQL") >/dev/null
TZ_OUT="$(q < <(printf "SET TIME ZONE 'Asia/Tokyo';\n"; cat "$COPY_SQL") 2>&1 || true)"
check "satz: other TimeZone refuses and names it" "$(grep -c 'same TimeZone as the first run' <<<"$TZ_OUT")" 1
check "satz: same TimeZone re-run succeeds"       "$(q < <(printf "SET TIME ZONE 'UTC';\n"; cat "$COPY_SQL") >/dev/null 2>&1 && echo ok)" ok
check "satz: and changed nothing"                 "$(q -c "SELECT (SELECT count(*) FROM auth_standalone_users) || ':' || (SELECT count(*) FROM auth_standalone_refresh_tokens)")" 1:0
# While the copy holds its lock, a 17.0 sign-up cannot slip in (it waits; here it times out).
newdb salock
q -c "$OLD_DDL" >/dev/null
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
LOCK_SQL="$(sed 's/^COMMIT;$/SELECT pg_sleep(4);\nCOMMIT;/' "$COPY_SQL")"
( q <<<"$LOCK_SQL" >/dev/null 2>&1 ) &
LOCK_PID=$!
sleep 2
SIGNUP_OUT="$(q -c "SET lock_timeout = '500ms'; SELECT auth_sa_create_user('$AV', NULL, 'z@example.test','hz','Z')" 2>&1 || true)"
wait "$LOCK_PID"
check "salock: a sign-up during the copy waits"  "$(grep -c 'lock timeout' <<<"$SIGNUP_OUT")" 1
newdb sanone
for f in "$S"/functions/*.pgsql "$S"/tables/*.pgsql; do q < "$f" >/dev/null; done
NONE_OUT="$(q < "$COPY_SQL" 2>&1 || true)"
check "sanone: no old tables refuses loudly"     "$(grep -c 'No pre-17.0 StandaloneAuth tables here' <<<"$NONE_OUT")" 1

# ---------------------------------------------------------------- email-password scaffold
newdb ep
for f in "$T"/Auth/email-password/functions/*.pgsql; do q < "$f" >/dev/null; done   # functions first
q < "$T/Migrations/base/001_create_users_table.sql" >/dev/null
q < "$T/Migrations/auth-email-password/002_add_email_password_auth.sql" >/dev/null
check "ep: new install gets a unique lower(email) index" "$(q -c "SELECT indisunique FROM pg_index WHERE indexrelid = 'idx_users_email_lower_unique'::regclass")" t
q < "$T/Migrations/base/001_create_users_table.sql" >/dev/null                         # re-run is a no-op
ER="$(q -c "INSERT INTO users (email) VALUES ('x@example.test'), ('X@example.test')" 2>&1 || true)"
check "ep: the index refuses a case-variant email" "$(grep -c 'idx_users_email_lower_unique' <<<"$ER")" 1
newdb epdupe                                                                            # an existing DB with case variants
q -c "CREATE TABLE users (user_id SERIAL PRIMARY KEY, display_name TEXT, email TEXT,
      created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW());
      INSERT INTO users (email) VALUES ('d@example.test'), ('D@example.test');" >/dev/null
DUPE_WARN="$(q < "$T/Migrations/base/001_create_users_table.sql" 2>&1 >/dev/null)"
check "epdupe: case variants warn, not fail"     "$(grep -c 'differ only in case' <<<"$DUPE_WARN")" 1
check "epdupe: still gets a lower(email) index"  "$(q -c "SELECT indisunique FROM pg_index WHERE indexrelid = 'idx_users_email_lower'::regclass")" f
DB=ep
check "ep: register returns an id"               "$(q -c "SELECT count(*) FROM auth_ep_register('$AV', NULL, 'bo@example.test','ph','Bo',false)")" 1
check "ep: duplicate email, no row"              "$(q -c "SELECT count(*) FROM auth_ep_register('$AV', NULL, 'bo@example.test','ph2','Bo2',true)")" 0
check "ep: same email in other case, no row"     "$(q -c "SELECT count(*) FROM auth_ep_register('$AV', NULL, 'Bo@Example.TEST','ph3','Bo3',true)")" 0
check "ep: still one account for that email"     "$(q -c "SELECT count(*) FROM users WHERE lower(email)='bo@example.test'")" 1
check "ep: unverified after register"            "$(q -c "SELECT o_email_verified FROM auth_ep_find_login('$AV', NULL, 'BO@example.test')")" f
check "ep: register verified sets verified_at"   "$(q -c "SELECT count(*) FROM auth_ep_register('$AV', NULL, 'cy@example.test','ph','Cy',true)")" 1
check "ep: verified_at is set"                   "$(q -c "SELECT email_verified_at IS NOT NULL FROM users WHERE email='cy@example.test'")" t
q -c "INSERT INTO users (email, display_name) VALUES ('oauth@example.test','O')" >/dev/null
check "ep: a user without a password cannot log in by password" "$(q -c "SELECT count(*) FROM auth_ep_find_login('$AV', NULL, 'oauth@example.test')")" 0
BO="$(q -c "SELECT user_id FROM users WHERE email='bo@example.test'")"
q -c "SELECT auth_ep_save_verification_token('$AV', NULL, $BO,'v1',NOW()+interval '1 day')" >/dev/null
q -c "SELECT auth_ep_save_verification_token('$AV', NULL, $BO,'v2',NOW()+interval '1 day')" >/dev/null
check "ep: only the newest verification token is kept" "$(q -c "SELECT string_agg(token, ',') FROM email_verification_tokens WHERE user_id=$BO")" v2
check "ep: old verification token is invalid"    "$(q -c "SELECT o_status FROM auth_ep_verify_email('$AV', NULL, 'v1')")" invalid
check "ep: newest verification token verifies"   "$(q -c "SELECT o_status || ':' || o_email FROM auth_ep_verify_email('$AV', NULL, 'v2')")" verified:bo@example.test
check "ep: user is now verified"                 "$(q -c "SELECT o_email_verified FROM auth_ep_find_login('$AV', NULL, 'bo@example.test')")" t
check "ep: a used token cannot verify again"     "$(q -c "SELECT o_status FROM auth_ep_verify_email('$AV', NULL, 'v2')")" invalid
q -c "SELECT auth_ep_save_verification_token('$AV', NULL, $BO,'vx',NOW()-interval '1 second')" >/dev/null
check "ep: expired verification token"           "$(q -c "SELECT o_status FROM auth_ep_verify_email('$AV', NULL, 'vx')")" expired
q -c "SELECT auth_ep_save_password_reset_token('$AV', NULL, $BO,'r1',NOW()+interval '1 hour')" >/dev/null
check "ep: reset with a valid token"             "$(q -c "SELECT o_status FROM auth_ep_reset_password('$AV', NULL, 'r1','newhash')")" reset
check "ep: password hash changed"                "$(q -c "SELECT o_password_hash FROM auth_ep_find_login('$AV', NULL, 'bo@example.test')")" newhash
check "ep: reset token is single-use"            "$(q -c "SELECT o_status FROM auth_ep_reset_password('$AV', NULL, 'r1','other')")" invalid
q -c "SELECT auth_ep_save_password_reset_token('$AV', NULL, $BO,'rx',NOW()-interval '1 second')" >/dev/null
check "ep: expired reset token"                  "$(q -c "SELECT o_status FROM auth_ep_reset_password('$AV', NULL, 'rx','other')")" expired
check "ep: expired reset changed nothing"        "$(q -c "SELECT o_password_hash FROM auth_ep_find_login('$AV', NULL, 'bo@example.test')")" newhash

# ---------------------------------------------------------------- RBAC seed + create:admin
newdb rbac
q < "$T/Seeders/rbac_create_super_admin.pgsql" >/dev/null                          # functions first
q < "$T/Migrations/base/001_create_users_table.sql" >/dev/null
q < "$T/Migrations/auth-email-password/002_add_email_password_auth.sql" >/dev/null
q < "$T/Migrations/rbac/005_create_rbac_tables.sql" >/dev/null
raises "rbac: NULL actor is refused"             "SELECT o_status FROM rbac_create_super_admin(NULL, NULL, 'ad@example.test','Ad','h')" "actor_required"
raises "rbac: public reader is not a system actor" "SELECT o_status FROM rbac_create_super_admin('$AV', NULL, 'ad@example.test','Ad','h')" "actor_not_allowed"
check "rbac: no super_admin role yet"            "$(q -c "SELECT o_status FROM rbac_create_super_admin('$AP', NULL, 'ad@example.test','Ad','h')")" no_role
check "rbac: no_role created no user"            "$(q -c "SELECT count(*) FROM users")" 0
q < "$T/Seeders/rbac_seed.sql" >/dev/null
q < "$T/Seeders/rbac_seed.sql" >/dev/null                                              # the staged seed migration is idempotent
check "rbac: seed is idempotent (one super_admin)" "$(q -c "SELECT count(*) FROM roles WHERE name='super_admin'")" 1
check "rbac: create admin"                       "$(q -c "SELECT o_status FROM rbac_create_super_admin('$AP', NULL, 'ad@example.test','Ad','h')")" created
check "rbac: admin holds super_admin"            "$(q -c "SELECT r.name FROM user_roles ur JOIN roles r USING (role_id) JOIN users u USING (user_id) WHERE u.email='ad@example.test'")" super_admin
check "rbac: admin is verified"                  "$(q -c "SELECT email_verified FROM users WHERE email='ad@example.test'")" t
check "rbac: same email again"                   "$(q -c "SELECT o_status FROM rbac_create_super_admin('$AP', NULL, 'ad@example.test','Ad2','h2')")" exists
check "rbac: still one user"                     "$(q -c "SELECT count(*) FROM users")" 1
check "rbac: same email in other case"           "$(q -c "SELECT o_status FROM rbac_create_super_admin('$AP', NULL, 'AD@Example.test','Ad3','h3')")" exists
check "rbac: still one user after case variant"  "$(q -c "SELECT count(*) FROM users")" 1

# ---------------------------------------------------------------- data-export page function (UPGRADE-17 §12 example)
newdb dex
q -c "CREATE OR REPLACE FUNCTION export_page_orders(p_scope_value TEXT, p_after_key TEXT, p_limit INTEGER)
RETURNS TABLE (id BIGINT, tenant_id TEXT, total_amount NUMERIC, created_at TIMESTAMPTZ)
LANGUAGE plpgsql STABLE AS \$\$
BEGIN
    RETURN QUERY
    SELECT o.id, o.tenant_id, o.total_amount, o.created_at
      FROM orders o
     WHERE o.tenant_id = p_scope_value
       AND (p_after_key IS NULL OR o.id > p_after_key::BIGINT)
     ORDER BY o.id
     LIMIT p_limit;
END;
\$\$;" >/dev/null                                                                     # function first, table later
q -c "CREATE TABLE orders (id BIGSERIAL PRIMARY KEY, tenant_id TEXT NOT NULL, total_amount NUMERIC, created_at TIMESTAMPTZ DEFAULT NOW());
      INSERT INTO orders (tenant_id, total_amount) SELECT CASE WHEN g % 3 = 0 THEN 't2' ELSE 't1' END, g FROM generate_series(1, 12) g;" >/dev/null
check "dex: first page (NULL key)"               "$(q -c "SELECT string_agg(id::text, ',') FROM export_page_orders('t1', NULL, 3)")" 1,2,4
check "dex: next page after key 4"               "$(q -c "SELECT string_agg(id::text, ',') FROM export_page_orders('t1', '4', 3)")" 5,7,8
check "dex: last short page"                     "$(q -c "SELECT string_agg(id::text, ',') FROM export_page_orders('t1', '10', 3)")" 11
check "dex: past the end is empty"               "$(q -c "SELECT count(*) FROM export_page_orders('t1', '11', 3)")" 0
check "dex: only the scope's rows"               "$(q -c "SELECT count(*) FROM export_page_orders('t2', NULL, 100) WHERE tenant_id <> 't2'")" 0

exit $fail
