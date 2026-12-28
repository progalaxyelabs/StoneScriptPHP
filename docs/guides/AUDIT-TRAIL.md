# Audit trail (16.1+)

Every StoneScriptPHP application gets one generic audit trail per database: `framework_audit_records`, in the main
database and in every tenant database, so each database audits its own records. It answers "who did what to record
X, when, from where" for four actions, storing only what an investigation needs:

| action     | stored                                                                   | not stored                    |
|------------|--------------------------------------------------------------------------|-------------------------------|
| `create`   | actor, time, reason / task id, table, primary key                        | the row (it is in the table)  |
| `retrieve` | actor, time, table, the primary keys READ (one record per table per request) | any data                  |
| `update`   | actor, time, reason / task id, primary key, ONLY changed columns `{col: [old, new]}` | unchanged columns     |
| `delete`   | actor, time, reason / task id, primary key, the ENTIRE row (JSON), its `removal_group` | -                    |
| `restore`  | actor, time, reason, primary key, the `removal_group` it came from       | -                             |

Common to all: `request_id` (the same id as the `request_logs` row), `source` (`GET /orders/{id}`, `cli:<script>`),
`platform_code`, `tenant_id`, actor id + kind (`user`, `service`, `system`).

Audit records are **kept forever** and are **append-only**: the framework has no route, method or function that changes
or removes one, and its delete / restore never touch existing audit rows. (This is enforced in the framework, not with
Postgres grants: anyone with direct database access can read them.)

## Install

```
php stone generate audit-trail          # main + tenant (when src/postgresql/tenant exists); --no-tenant for main only
php stone gateway:migrate-main
php stone gateway:migrate-tenant --database-id=<uuid>   # once per EXISTING tenant database; new tenants get it at creation
```

No migration file is involved: the gateway deploys the functions, then creates the table from its declaration.

## Use

```php
use StoneScriptPHP\AuditTrail\AuditTrail;

$audit = AuditTrail::current();
$audit->created('orders', ['id' => $id]);
$audit->updated('orders', ['id' => $id], $rowBefore, $rowAfter);      // records only what changed
$audit->retrieved('orders', array_map(fn ($r) => ['id' => $r['id']], $rows));
```

The actor is the request's VERIFIED identity (token identity id); jobs act as a service:
`AuditTrail::current()->actingAs(AuditActor::service('svc-cleaner'))`. Records go to the database the request is routed
to (tenant or main). They are buffered and written in ONE gateway call after the response was sent (no added latency); a
failed write is logged loudly (`AuditTrail: could not write ...`) and never fails the request.

### Deleting: THE way to delete in a StoneScriptPHP app

```php
$removal = AuditTrail::current()->delete('orders', ['id' => $id], 'customer asked', sourceTask: 'T-123');
// $removal->removalGroup, ->rows, ->tables (["public.orders" => 1, "public.order_items" => 3])
AuditTrail::current()->restore($removal->removalGroup, 'deleted by mistake');
```

`framework_audit_delete` removes the row and every row that references it through foreign keys (bottom-up), MOVING each
one into the audit trail (entire row as JSON, one `removal_group`) in the same transaction. Each level is locked
`FOR UPDATE` before its children are read, so a concurrently inserted child cannot slip out unrecorded. It refuses with
an `AuditTrailException` and removes nothing when: the row does not exist (404); a table on the way has no primary key,
is a partition (delete through its partitioned table) or has row-level security; rows would be reached through a cycle
(a self-referencing table with referencing rows); a referencing foreign key is `ON DELETE SET NULL / SET DEFAULT` and has
rows; more than `$maxRows` (default 1000, at most 10000) rows; a reason is missing. A deadlock with a concurrent delete
is a 409. Restore puts the group back parents-first in one transaction and refuses if any row exists again, a unique key
is taken, a column was dropped or changed type, or the group was already restored. Use it instead of any raw `DELETE`.

Primary keys are stored canonically with TEXT values (`{"id": "7"}`) for every action, so `['id' => 7]` and
`['id' => '7']` name the same record.

Triggers on your tables still fire; a trigger that deletes OTHER rows is outside the audit trail.

## Reading: owner only

```php
AuditTrailRoutes::register($router);                       // GET /audit/records (authenticated)
$rows = AuditTrail::current()->query(new AuditQuery(table: 'orders', rowPk: ['id' => 7]));
```

Filters: `scope` (`tenant` = the caller's tenant database, default; `main` = the main database, always filtered to the
caller's tenant), `table` + `pk`, `actor`, `action`, `from` / `to`, `before_id` (keyset pagination), `limit` (<= 200).
A record's history includes every request that only READ it.

ONLY the tenant's owner may read, hardcoded: no role, privilege, setting or admin override grants it, and token roles are
never consulted. The default check (`TenancyAuditOwnerVerifier`) asks the main database whether the verified identity
holds an ACTIVE membership with `is_tenant_owner` for the token's tenant (`generate tenancy`). A platform whose owner is
defined elsewhere implements `AuditOwnerVerifier` and registers it ONCE at boot with `AuditTrail::useOwnerVerifier(...)`
(a second, different registration throws; the registration is logged); implementations must fail closed. Everyone else
gets 403. Every read is itself recorded as a `retrieve` of the returned audit records, synchronously, before anything is
returned: if that record cannot be written the owner gets 503, never unaudited data.

## Storage and growth

One generic table with an `action` column (one shape is simpler to query across actions than one table per action; the
partial and GIN indexes keep the per-action columns cheap). Monthly RANGE partitions on `occurred_at` (UTC months) keep
writes and lookups fast for years:

- partitions live in the schema `framework_audit_partitions`, NOT `public`: the gateway's schema diff reads `public` only,
  so they are never reported as undeclared tables;
- `_framework_audit_ensure_partition()` makes sure the current month's partition exists and pre-creates the next month's
  (best effort, 2 s lock timeout, never fails the caller), so the first write of a month normally finds it ready. Every
  write checks existence first (microseconds). A partition is created as a plain table and ATTACHed, which takes only a
  SHARE UPDATE EXCLUSIVE lock: concurrent audit writes and reads are not blocked. Concurrent creators are serialised
  by an advisory lock and the creation is idempotent. The database role the gateway uses must own
  `framework_audit_records` and may create schemas (true for a standard gateway setup);
- indexes: by record `(table_name, row_pk, occurred_at)`, by actor `(actor_id, occurred_at)`, by time + action, by
  request, by `removal_group`, and a GIN index on read key lists.

Keep `PRIMARY KEY (id, occurred_at)` as the last element of the table declaration if you copy it: the gateway's parser
reads the trailing `PARTITION BY` clause as part of that element.

Measured (one flush = 1 retrieve + 1 update entry): 0.2-0.4 ms inside PostgreSQL 15/16/17; 3-6 ms per request through a
real gateway over HTTP, paid after the response was sent.

## Keeping the SQL current

The generator copies the SQL into your project. After a framework update, refresh the framework-owned function files
with `php stone generate audit-trail --update` (files you edited, recognisable by a missing framework header, are kept;
the table declaration is never rewritten), commit, and migrate main and every tenant database. A database without the
functions answers `AuditTrail` calls with 503 `framework_audit_unavailable`.

## Secret columns (16.1.1)

A secret is never stored in the audit trail. In the copy of a deleted row and in the old / new pair of an update, a
secret column is written as the text `"[blanked]"`; every other column (personal data included) is stored as it is.
The database function `_framework_audit_is_secret` is the only place that decides.

- Default name patterns (case-insensitive): `password`, `passwd`, `secret` (client_secret, totp_secret_enc,
  two_factor_secret, ...), `token` as a word (access_token, refresh_token, id_token, token_hash, card_token, ...),
  `api_key`, `private_key`, `key_hash`, `totp_*`, `backup_code*`, `refresh_*`, `auth_code` / `authorization_code` /
  `device_code` / `user_code` / `otp_code`, `code_hash`, `code_verifier`, and a column named exactly `pin` or `pwd`.
- Metadata of a secret stays readable: a name ending in `_at`, `_enabled`, `_step`, `_last4`, `_count`, `_id`, `_type`,
  `_scope`, `_version`, `_exp`, `_ttl`, `_name`, `_status`, `_used`, `_len`, `_length`, or starting with `has_` / `is_`
  (`token_expires_at`, `totp_enabled`, `rzp_secret_last4`, `client_id`). `pincode` and request / ip / image / commit
  hashes are not secrets.
- Per-platform override: edit `_framework_audit_secret_overrides()` (generated once, never refreshed by `--update`):
  `{"public.users": {"secret": ["recovery_phrase"], "keep": ["token_label"]}, "*": {"secret": ["pin_note"]}}`.
  `secret` always blanks, `keep` never blanks. Migrate main and every tenant after editing.
- Why a marker and not NULL: an auditor still sees that a value existed, and in an update that it was set, changed or
  cleared (`["[blanked]", "[blanked]"]`); NULL would look like "had no password". A column that already was NULL stays
  NULL (an OAuth-only account has no password, and that is worth keeping).
- Restore never writes the marker back. A blanked column is left out of the INSERT, so it comes back NULL (or its column
  default), and `AuditRemoval::$blankedColumns` (`{"public.users": ["password_hash"]}`) tells the caller which columns
  to have the user set again (for example a password reset). If a blanked column is `NOT NULL` without a default the
  whole restore is refused (`framework_audit_restore_secret_required`, nothing restored): give the column a default or
  restore by hand.
- Only text, bytes and arrays are blanked; numbers and booleans never are (`token_number`, `token_valid` are business
  data). Only top-level columns are checked: a secret nested inside a JSON column is NOT found.
- A secret in the primary key (a token hash, a backup-code hash) is blanked in `row_pk` / `row_pks` too. Such a row
  cannot be restored (its key was never kept): restore skips it, restores the rest of the group and reports the skipped
  rows in `AuditRemoval::$skippedRows`. Deleting through the audit trail a row that carries credentials is therefore
  one-way for those credential rows (the user logs in again / gets new codes).
- If you edited `framework_audit_delete.pgsql` or `framework_audit_append.pgsql` yourself, `--update` keeps your file
  and blanking is NOT active in it: port the `_framework_audit_blank_row(...)` calls by hand.
- Audit copies written by 16.1.0 (before this release) still hold the original values. Refresh the SQL
  (`php stone generate audit-trail --update`), migrate, then decide whether to scrub older records.

## Not covered

- Every value except a secret is stored as it is, personal data (emails, names, phones) included.
- Secret columns are never stored. See "Secret columns" below.
- A trigger on your tables that deletes OTHER rows is outside the audit trail.
- When a whole tenant database is removed by the gateway, its audit trail survives only in the gateway's dump archive.
