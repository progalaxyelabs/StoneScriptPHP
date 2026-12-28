#!/usr/bin/env bash
# Runs the request_logs retention behaviour test against a real PostgreSQL.
# Everything runs in ONE psql session inside a single transaction that is rolled back at the end: the request_logs /
# purge objects are TEMP, the actor check lives in a schema created inside that transaction, and nothing persists.
# Point it at any scratch/dev database with REQUEST_LOGS_TEST_PSQL, for example
#   REQUEST_LOGS_TEST_PSQL="psql -h 127.0.0.1 -U postgres -d postgres" ./run-request-logs-retention-test.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
SCHEMA="$ROOT/src/RequestLogging/Schema"
MAIN="$ROOT/src/Templates/Tenancy/main"
PSQL="${REQUEST_LOGS_TEST_PSQL:-psql -h /var/run/postgresql -d postgres}"
{
  # One transaction, rolled back at the end: the schema below and every object in it vanish with it.
  echo "BEGIN;"
  # The main-database actor check goes in a real (rolled-back) schema, NOT pg_temp: PostgreSQL does not resolve an
  # unqualified call to a pg_temp function from inside another function, and the purge function calls
  # framework_assert_actor unqualified as its first statement.
  echo "CREATE SCHEMA rl_actor_harness;"
  echo "SET search_path = rl_actor_harness, public;"
  echo "CREATE TABLE IF NOT EXISTS tenants (uuid UUID PRIMARY KEY);"
  cat "$MAIN/tables/framework_service_actors.pgsql.template"
  cat "$MAIN/tables/tenant_memberships.pgsql.template"
  cat "$MAIN/functions/framework_assert_actor.pgsql.template"
  echo "SET search_path = pg_temp, rl_actor_harness, public;"
  cat "$SCHEMA/tables/req_001_request_logs.pgsql"
  cat "$SCHEMA/tables/req_001_request_logs.pgsql"   # idempotent: second apply is a no-op
  cat "$SCHEMA/functions/rl_purge_request_logs.pgsql"
  cat "$SCHEMA/functions/rl_purge_request_logs.pgsql"
  cat "$ROOT/tests/Integration/sql/request_logs_retention_test.sql"
  echo "ROLLBACK;"
} | $PSQL -v ON_ERROR_STOP=1 -q 2>&1 | grep -v -i -E "collation|^DETAIL|^HINT"
