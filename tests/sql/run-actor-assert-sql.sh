#!/usr/bin/env bash
# framework_assert_actor (src/Templates/Tenancy/{tenant,main}/functions) on a REAL PostgreSQL, tenant DB and main DB.
# Signature: (p_actor, p_scope, p_handles, p_subjects, p_tenants, p_allowed_roles). Every refusal must come from the SQL alone.
# Needs docker + the postgres:16-alpine image (local), --network none.
# Exit 0 = all pass, 1 = a check failed, 77 = docker/image missing.
set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
T="$HERE/../../src/Templates/Tenancy"
NAME="ssp-actor-assert-sql-$$"
command -v docker >/dev/null 2>&1 || { echo "SKIP: docker not available"; exit 77; }
docker image inspect postgres:16-alpine >/dev/null 2>&1 || { echo "SKIP: postgres:16-alpine image not available"; exit 77; }
docker run -d --rm --network none --name "$NAME" -e POSTGRES_PASSWORD=t postgres:16-alpine >/dev/null || { echo "SKIP: cannot start postgres"; exit 77; }
trap 'docker rm -f "$NAME" >/dev/null 2>&1' EXIT
for _ in $(seq 1 60); do docker exec "$NAME" pg_isready -U postgres >/dev/null 2>&1 && break; sleep 1; done
sleep 2

FAILS=0
sql() { local db="$1"; shift; docker exec -i -e PGOPTIONS='-c client_min_messages=warning' "$NAME" psql -U postgres -d "$db" -v ON_ERROR_STOP=1 -q "$@"; }
mkdb() { docker exec "$NAME" psql -U postgres -q -c "CREATE DATABASE $1" >/dev/null; }
load() { sql "$1" < "$2" >/dev/null || { echo "FAIL: loading $2"; FAILS=$((FAILS + 1)); }; }
# the call must be refused with this exact message (SQLSTATE 42501)
refused() { # description db call message
  local out rc; out="$(sql "$2" -tA -c "SELECT framework_assert_actor($3)" 2>&1)"; rc=$?
  if [ $rc -ne 0 ] && printf '%s' "$out" | grep -q "ERROR:  $4\$" ; then echo "ok   - $1"; else echo "FAIL - $1: want [$4] rc=$rc out=[$out]"; FAILS=$((FAILS + 1)); fi; }
allowed() { # description db call
  local out rc; out="$(sql "$2" -tA -c "SELECT framework_assert_actor($3)" 2>&1)"; rc=$?
  if [ $rc -eq 0 ]; then echo "ok   - $1"; else echo "FAIL - $1: refused [$out]"; FAILS=$((FAILS + 1)); fi; }

A="11111111-1111-4111-8111-111111111111"   # active user
B="22222222-2222-4222-8222-222222222222"   # another active user
C="33333333-3333-4333-8333-333333333333"   # suspended user
P="aaaaaaaa-0000-4000-8000-00000000a001"   # platform service account (kind platform)
V="aaaaaaaa-0000-4000-8000-00000000a002"   # public reader (kind public_reader)
R="aaaaaaaa-0000-4000-8000-00000000a003"   # revoked job
S="aaaaaaaa-0000-4000-8000-00000000a004"   # a service (kind service)
NIL="00000000-0000-0000-0000-000000000000"
TEN="bbbbbbbb-0000-4000-8000-00000000b001"
OTH="bbbbbbbb-0000-4000-8000-00000000b002"

# ------------------------------------------------------------ tenant database
mkdb tdb
for t in users user_roles framework_service_actors; do load tdb "$T/tenant/tables/$t.pgsql.template"; done
load tdb "$T/tenant/functions/framework_assert_actor.pgsql.template"
sql tdb -q -c "INSERT INTO users (id, identity_id, status) VALUES (gen_random_uuid(),'$A','active'),(gen_random_uuid(),'$B','active'),(gen_random_uuid(),'$C','suspended');
  INSERT INTO user_roles (user_id, role_code) SELECT id, 'cashier' FROM users WHERE identity_id='$A';
  INSERT INTO user_roles (user_id, role_code) SELECT id, 'owner' FROM users WHERE identity_id='$B';
  INSERT INTO framework_service_actors (id, name, kind) VALUES ('$P','platform','platform'),('$V','visitor','public_reader'),('$S','svc','service');
  INSERT INTO framework_service_actors (id, name, kind, status) VALUES ('$R','old-job','job','revoked');" >/dev/null || { echo "FAIL: seed tenant"; FAILS=$((FAILS + 1)); }
TD="tdb"
allowed "T user: own data" $TD "'$A', 'user', 'user', ARRAY['$A'::uuid]"
refused "T NULL actor" $TD "NULL, 'user', 'user', ARRAY['$A'::uuid]" "actor_required"
refused "T nil actor" $TD "'$NIL', 'user', 'user', ARRAY['$A'::uuid]" "actor_required"
refused "T nil actor, system scope" $TD "'$NIL', 'system', 'system'" "actor_required"
refused "T unknown actor" $TD "'ffffffff-0000-4000-8000-000000000000', 'user', 'user'" "actor_not_allowed"
refused "T someone else's data" $TD "'$A', 'user', 'user', ARRAY['$B'::uuid]" "actor_not_allowed"
refused "T one foreign id in the list refuses all" $TD "'$A', 'user', 'user', ARRAY['$A'::uuid,'$B'::uuid]" "actor_not_allowed"
refused "T empty list is not everyone" $TD "'$A', 'user', 'user', ARRAY[]::uuid[]" "subject_required"
refused "T NULL id inside the list" $TD "'$A', 'user', 'user', ARRAY[NULL::uuid]" "actor_not_allowed"
refused "T suspended user, own data" $TD "'$C', 'user', 'user', ARRAY['$C'::uuid]" "actor_not_allowed"
refused "T suspended user" $TD "'$C', 'user', 'user'" "actor_not_allowed"
allowed "T user: any active user" $TD "'$A', 'user', 'user'"
allowed "T user with a role: has an allowed role" $TD "'$A', 'user', 'user', NULL, NULL, ARRAY['cashier','owner']"
refused "T user with a role: not in the allowed list" $TD "'$A', 'user', 'user', NULL, NULL, ARRAY['owner']" "actor_not_allowed"
refused "T user with a role: empty allowed list" $TD "'$A', 'user', 'user', NULL, NULL, ARRAY[]::text[]" "allowed_roles_required"
allowed "T system: platform account" $TD "'$P', 'system', 'system'"
refused "T system: public reader is not a system actor" $TD "'$V', 'system', 'system'" "actor_not_allowed"
refused "T system: revoked job" $TD "'$R', 'system', 'system'" "actor_not_allowed"
refused "T system: a person is not a service" $TD "'$A', 'system', 'system'" "actor_not_allowed"
refused "T system: a service is not the platform" $TD "'$S', 'system', 'system'" "actor_not_allowed"
allowed "T service: public reader" $TD "'$V', 'service', 'service'"
allowed "T service: a service" $TD "'$S', 'service', 'service'"
refused "T service: the platform account is not a service" $TD "'$P', 'service', 'service'" "actor_not_allowed"
refused "T service: a person is not a service" $TD "'$A', 'service', 'service'" "actor_not_allowed"
refused "T a service account is never a person" $TD "'$P', 'user', 'user', ARRAY['$P'::uuid]" "actor_not_allowed"
refused "T a person is never a service account" $TD "'$V', 'user', 'user'" "actor_not_allowed"
refused "T a system function does not take the user scope" $TD "'$A', 'user', 'system'" "scope_not_handled"
refused "T a user function does not take the system scope" $TD "'$P', 'system', 'user'" "scope_not_handled"
refused "T a service function does not take the system scope" $TD "'$P', 'system', 'service'" "scope_not_handled"
refused "T a system function does not take the service scope" $TD "'$V', 'service', 'system'" "scope_not_handled"
allowed "T helper: takes the system scope" $TD "'$P', 'system', 'helper'"
allowed "T helper: takes the user scope" $TD "'$A', 'user', 'helper'"
allowed "T helper: takes the service scope" $TD "'$V', 'service', 'helper'"
refused "T helper: still checks the actor for the scope it was passed" $TD "'$A', 'system', 'helper'" "actor_not_allowed"
refused "T unknown scope" $TD "'$A', 'admin', 'user'" "unknown_scope"
refused "T the old role names are not scopes" $TD "'$P', 'platform', 'system'" "unknown_scope"
refused "T NULL scope" $TD "'$A', NULL, 'user'" "unknown_scope"
refused "T a caller cannot send the helper scope" $TD "'$P', 'helper', 'helper'" "unknown_scope"
refused "T unknown handles" $TD "'$A', 'user', 'admin'" "unknown_scope"
refused "T NULL handles" $TD "'$A', 'user', NULL" "unknown_scope"

# ------------------------------------------------------------ main database
mkdb mdb
sql mdb -q -c "CREATE TABLE tenants (uuid UUID PRIMARY KEY);" >/dev/null
for t in tenant_memberships framework_service_actors; do load mdb "$T/main/tables/$t.pgsql.template"; done
load mdb "$T/main/functions/framework_assert_actor.pgsql.template"
sql mdb -q -c "INSERT INTO tenants VALUES ('$TEN'),('$OTH');
  INSERT INTO tenant_memberships (id, identity_id, tenant_id, status) VALUES (gen_random_uuid(),'$A','$TEN','active'),(gen_random_uuid(),'$C','$TEN','suspended'),(gen_random_uuid(),'$B','$OTH','active');
  INSERT INTO framework_service_actors (id, name, kind) VALUES ('$P','platform','platform'),('$V','visitor','public_reader'),('$S','svc','service');" >/dev/null || { echo "FAIL: seed main"; FAILS=$((FAILS + 1)); }
MD="mdb"
allowed "M user: active member, own data" $MD "'$A', 'user', 'user', ARRAY['$A'::uuid]"
refused "M user: someone else" $MD "'$A', 'user', 'user', ARRAY['$B'::uuid]" "actor_not_allowed"
refused "M user: suspended membership" $MD "'$C', 'user', 'user', ARRAY['$C'::uuid]" "actor_not_allowed"
refused "M user: NULL actor" $MD "NULL, 'user', 'user', ARRAY['$A'::uuid]" "actor_required"
refused "M user: empty list" $MD "'$A', 'user', 'user', ARRAY[]::uuid[]" "subject_required"
allowed "M user: member of the named tenant" $MD "'$A', 'user', 'user', NULL, ARRAY['$TEN'::uuid]"
refused "M user: member of ANOTHER tenant" $MD "'$A', 'user', 'user', NULL, ARRAY['$OTH'::uuid]" "actor_not_allowed"
refused "M user: one tenant of two is not enough" $MD "'$A', 'user', 'user', NULL, ARRAY['$TEN'::uuid,'$OTH'::uuid]" "actor_not_allowed"
refused "M user: empty tenant list" $MD "'$A', 'user', 'user', NULL, ARRAY[]::uuid[]" "subject_required"
refused "M user: suspended member of the tenant" $MD "'$C', 'user', 'user', NULL, ARRAY['$TEN'::uuid]" "actor_not_allowed"
allowed "M system: platform account" $MD "'$P', 'system', 'system'"
refused "M system: a person" $MD "'$A', 'system', 'system'" "actor_not_allowed"
allowed "M service: public reader" $MD "'$V', 'service', 'service'"
allowed "M service: a service" $MD "'$S', 'service', 'service'"
refused "M service: a person" $MD "'$A', 'service', 'service'" "actor_not_allowed"
refused "M a system function does not take the service scope" $MD "'$V', 'service', 'system'" "scope_not_handled"
allowed "M helper: takes the user scope" $MD "'$A', 'user', 'helper'"
refused "M helper: still checks the actor for the scope it was passed" $MD "'$A', 'service', 'helper'" "actor_not_allowed"
refused "M nil actor" $MD "'$NIL', 'system', 'system'" "actor_required"
refused "M the old role names are not scopes" $MD "'$P', 'platform', 'system'" "unknown_scope"

# ------------------------------------------------------------ registering service accounts (both kinds of database, from empty)
reg_refused() { # description db args message
  local out rc; out="$(sql "$2" -tA -c "SELECT framework_register_service_actor($3)" 2>&1)"; rc=$?
  if [ $rc -ne 0 ] && printf '%s' "$out" | grep -q "ERROR:  $4\$" ; then echo "ok   - $1"; else echo "FAIL - $1: want [$4] rc=$rc out=[$out]"; FAILS=$((FAILS + 1)); fi; }
reg_allowed() { # description db args
  local out rc; out="$(sql "$2" -tA -c "SELECT framework_register_service_actor($3)" 2>&1)"; rc=$?
  if [ $rc -eq 0 ]; then echo "ok   - $1"; else echo "FAIL - $1: refused [$out]"; FAILS=$((FAILS + 1)); fi; }
for kind in tenant main; do
  db="reg_$kind"; mkdb "$db"
  [ "$kind" = tenant ] && for t in users user_roles framework_service_actors; do load "$db" "$T/tenant/tables/$t.pgsql.template"; done
  if [ "$kind" = main ]; then
    sql "$db" -q -c "CREATE TABLE tenants (uuid UUID PRIMARY KEY);" >/dev/null
    for t in tenant_memberships framework_service_actors; do load "$db" "$T/main/tables/$t.pgsql.template"; done
  fi
  load "$db" "$T/$kind/functions/framework_assert_actor.pgsql.template"
  load "$db" "$T/$kind/functions/framework_register_service_actor.pgsql.template"
  reg_refused "R/$kind empty db: a stranger cannot register a public reader" "$db" "'$A', 'system', '$V', 'visitor', 'public_reader'" "actor_not_allowed"
  reg_refused "R/$kind empty db: a platform cannot bootstrap a different id" "$db" "'$P', 'system', '$V', 'platform', 'platform'" "actor_not_allowed"
  reg_refused "R/$kind empty db: bootstrap must be kind platform" "$db" "'$P', 'system', '$P', 'platform', 'job'" "actor_not_allowed"
  reg_refused "R/$kind empty db: bootstrap only in the system scope" "$db" "'$P', 'service', '$P', 'platform', 'platform'" "scope_not_handled"
  reg_refused "R/$kind NULL actor" "$db" "NULL, 'system', '$P', 'platform', 'platform'" "actor_required"
  reg_refused "R/$kind direct bootstrap call with a different subject" "$db" "'$P', 'system', '$V', 'x', 'job'" "actor_not_allowed"
  reg_allowed "R/$kind empty db: the platform registers itself" "$db" "'$P', 'system', '$P', 'platform', 'platform'"
  reg_allowed "R/$kind again with the same values is a no-op" "$db" "'$P', 'system', '$P', 'platform', 'platform'"
  reg_allowed "R/$kind the platform registers the public reader" "$db" "'$P', 'system', '$V', 'visitor', 'public_reader'"
  reg_allowed "R/$kind the platform registers a service" "$db" "'$P', 'system', '$S', 'svc', 'service'"
  reg_refused "R/$kind a second self-registered platform is refused" "$db" "'$R', 'system', '$R', 'other', 'platform'" "actor_not_allowed"
  reg_refused "R/$kind the public reader cannot register accounts" "$db" "'$V', 'service', '$R', 'job1', 'job'" "scope_not_handled"
  reg_refused "R/$kind same id, other name" "$db" "'$P', 'system', '$V', 'renamed', 'public_reader'" "service_actor_conflict"
  reg_refused "R/$kind name of another id" "$db" "'$P', 'system', '$R', 'visitor', 'job'" "service_actor_conflict"
  reg_refused "R/$kind blank name" "$db" "'$P', 'system', '$R', '  ', 'job'" "name_required"
  reg_refused "R/$kind unknown kind" "$db" "'$P', 'system', '$R', 'j', 'admin'" "kind_invalid"
  reg_allowed "R/$kind the platform registers a job" "$db" "'$P', 'system', '$R', 'nightly', 'job'"
  sql "$db" -c "UPDATE framework_service_actors SET status='revoked', revoked_at=NOW() WHERE id='$R'" >/dev/null
  reg_refused "R/$kind a revoked account is not revived" "$db" "'$P', 'system', '$R', 'nightly', 'job'" "service_actor_conflict"
  reg_refused "R/$kind a revoked job cannot act as system" "$db" "'$R', 'system', '$S', 'svc', 'service'" "actor_not_allowed"
done

if [ "$FAILS" -ne 0 ]; then echo "FAILED: $FAILS check(s)"; exit 1; fi
echo "PASSED: framework_assert_actor on a real PostgreSQL (tenant + main)"
