# Tenant deprovisioning

`StoneScriptPHP\Tenancy\Provisioning\TenantDeprovisioningSequence` takes a provisioned tenant out of service. It is
`TenantProvisioningSequence` run backwards: every step that provisioning did has a matching undo, in reverse order, and
each undo ARCHIVES what it removes instead of deleting it.

| # | Deprovision step (journal name) | Undoes provisioning step |
|---|---------------------------------|--------------------------|
| 1 | `status_deprovisioning` (main status, plus `DeprovisionAuthority::markDeprovisioning`) | the final "provisioned" status |
| 2 | `memberships_archived` (every membership row of the tenant) | membership creation |
| 3 | `tenant_data_archived` (hook `unseed_tenant`) | `seed_tenant` |
| 4 | `database_removed` (gateway database remove: dump, test restore, compare, drop) | database creation |
| 5 | `main_rows_archived` (hook `archive_business_rows`) | `after_tenant_row` |
| 6 | `status_deprovisioned` (main status, plus `DeprovisionAuthority::markDeprovisioned`) | the "provisioning" status |

The tenant row itself is NEVER removed: it stays as a tombstone with status `deprovisioned` (other tables, such as
billing records a law requires to keep, point at it, and a retry must still find it). The `archive_business_rows` hook
archives the platform's OTHER rows about the tenant and must not archive the tenant row.

## Guarantees

- **Journal and idempotency.** One journal row per (tenant, request, step), in `framework_deprovision_journal` (ids,
  step names, statuses, counts; no personal data, no foreign key to the tenant row). A step already `done` or `skipped`
  is never run again; a failed run is resumed by sending the SAME request id again. A finished tenant is never touched
  again, whatever the request id (the original request id is returned). A different request id while another is
  unfinished is refused (`conflict`).
- **Archive, not delete.** Rows go through the framework audit trail (`framework_audit_records`, main database) with
  `removal_group` = request id, so `AuditTrail::restore($requestId, ...)` brings the whole removal back. Each archived
  row carries `erase_after`; `SELECT framework_audit_erase_expired(...)` destroys archives past that date (run it from
  a scheduled job). The request chooses the date, so the platform picks the retention (a legal retention period for
  accounting records, a shorter one for personal data).
- **Sole owner.** When the request names an identity, every other active member makes the removal refuse
  (`shared_shop`) before anything changes.
- **Hooks come first, database last.** `unseed_tenant` runs before the tenant database is dropped, so whatever lives
  outside it (files, search index) is archived while it still exists.
- **Failure messages never reach the journal** (only the step name and a code), so a message with personal data cannot
  be stored by accident.

## Wiring

```php
$sequence = new TenantDeprovisioningSequence(
    main: $store,                         // DatabaseMainTenantStore
    mainRows: $store,                     // same object: it also implements DeprovisionMainStore
    databases: new GatewayTenantDatabaseRemover('acme', $gatewayUrl, $adminToken),
    archiver: new AuditTrailRowArchiver($request),
    journal: new DatabaseDeprovisionJournal(),
    authority: $authority,                // optional: the shared sign-in service's two status calls
    hooks: [
        TenantDeprovisioningSequence::HOOK_UNSEED => fn (DeprovisionRequest $r, RowArchiver $a): array => [...],
        TenantDeprovisioningSequence::HOOK_BUSINESS_ROWS => fn (DeprovisionRequest $r, RowArchiver $a): array => [...],
    ],
);
$result = $sequence->deprovision($request);
```

Run `php stone generate tenancy` and `php stone generate audit-trail` (and migrate) to create the journal table, the
`framework_deprovision_*` and `tenancy_list_membership_ids` functions, and the `erase_after` column.

## The gateway credential

`GatewayTenantDatabaseRemover` calls `POST /admin/database/remove`, which needs the gateway ADMIN token and a gateway
started with remove enabled. Keep that token only on the node that runs deprovisioning, in a secret file. The tenant
remove of the gateway is not used on purpose: it also walks and removes the platform's own rows, which a platform may
be required to keep.

## `php stone tenant:delete` is retired

It called methods that no longer exist and would have skipped the dump, the archive and the journal. It now refuses
(exit 2) and changes nothing.
