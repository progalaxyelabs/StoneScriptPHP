# Upgrading from 16.0.x to 16.1.0

16.1.0 is additive: nothing changes for an application until it scaffolds the audit trail. The only behaviour change is
that an `X-Request-Id` header longer than 128 characters or with non-printable characters is no longer stored as the
`request_logs.request_id` (a UUID is generated instead).

## Adopting the audit trail (one platform at a time)

1. `composer update progalaxyelabs/stonescriptphp` (16.1.0).
2. `php stone generate audit-trail` (main + tenant when `src/postgresql/tenant` exists; `--no-tenant` for main only).
   It refuses (exit 2, nothing written for that database) if your project already declares a `framework_audit_records`
   table. Commit the generated files.
3. Deploy the main database: `php stone gateway:migrate-main`. The gateway deploys the functions first, then creates the
   partitioned table from its declaration. Re-running is a no-op.
4. Every EXISTING tenant database: `php stone gateway:migrate-tenant --database-id=<uuid>` (one tenant at a time; new
   tenant databases get the table at creation).
5. Replace raw deletes with `AuditTrail::current()->delete($table, $pk, $reason)`; record `created()`, `updated()` and
   `retrieved()` in your routes. Jobs and machine identities: `->actingAs(AuditActor::service('<name>'))`.
6. Optional: `AuditTrailRoutes::register($router)` for the owner-only read endpoint. If your tenant owner is NOT an active
   `tenant_memberships` row with `is_tenant_owner` (for example a platform still on its own membership table), implement
   `AuditOwnerVerifier` and register it ONCE at boot with `AuditTrail::useOwnerVerifier()`; without that, every read is
   refused (403), never allowed.
7. On every later framework update: `php stone generate audit-trail --update`, commit, migrate main and every tenant.

## Things to know before deleting through it

- It refuses (nothing removed) when a table on the way is a partition or has row-level security, when a referencing table
  has no primary key, when rows reference the row through a cycle
  (including a self-referencing table with child rows), and when a referencing foreign key is `ON DELETE SET NULL` /
  `SET DEFAULT` and has rows. Add a primary key, or delete the children first through the same API.
- At most 10000 rows per call (default 1000). A bigger removal must be split by the caller.
- Restore refuses when any row exists again (named in the server log), a unique key is taken or a column was dropped.
- Database roles and grants are unchanged: the audit trail is protected by the framework (no update / delete path, owner-
  only reads), not by Postgres privileges. Anyone with direct database access can read it.
