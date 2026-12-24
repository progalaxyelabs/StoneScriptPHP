# "Download my data"

`GET /portal/tenant/{tenantId}/export` answers a ZIP of the tenant's own data:

- `all-data/<table>.csv`: every table of the tenant database, every column except secrets
- `manifest.json`: export time, tenant id and the row count of each file
- whatever the platform adds

## Set up

1. `php stone generate tenant-export`, then `php stone gateway:migrate-tenant --database-id=<uuid>` for every
   existing tenant database.
2. Add the route: `'/portal/tenant/{tenantId}/export' => ['handler' => TenantExportRoute::class, ...]`.
3. In the portal, mount the "Download My Data" card of `ngx-stonescriptphp-client` above the delete card.

## Who may download

The owner only, 5 times an hour, one at a time. The default owner check needs the audit trail
(`php stone generate audit-trail`); without it every request is refused. Override `isOwner()` if the platform defines
"owner" differently. Each download is a row in `framework_data_exports`.

## Platform hooks

Subclass `TenantExportRoute`:

| method | use |
|---|---|
| `extraFiles($archive)` | add readable reports (`$archive->csv()`) or rendered documents (`$archive->file()`) |
| `excludedTables()` | caches and indexes that are not the tenant's data |
| `tablesFolder()` | where the per-table files go (default `all-data`) |
| `maxPerHour()`, `timeLimitSeconds()`, `filename()` | limits and name |

Never exported: tables named `framework_*` or `_*`, migration ledgers, `request_logs`, `webhook_quarantine` and the
credential stores (`api_keys`, `oauth_providers`, refresh, reset and verification tokens, `tenant_provision_requests`).
Columns named like a password, secret, credential, encrypted value or signing/API key, access/refresh/device token, or
ending in `token`, `otp`, `pin` or `salt`, are dropped. Secrets inside a JSON column are not detected: name the column in `excludedColumns()` ("table.column").
`manifest.json` lists everything that was left out.

The URL's `{tenantId}`, the signed-in tenant and the database the gateway client is routed to must all be the same, or
the request is refused. An install with one workspace in one database overrides `routedTenant()`.

Independently of routing, the database itself is checked (`framework_export_foreign_data`): if any table has a
`tenant_id` of another tenant, or a tenant registry (`tenant_db_name`) lists more than one, nothing is exported.
A shared database keyed by some other column name cannot be detected: do not add the route there.

Temporary files are removed when the request ends. A process that is killed outright leaves them in the system temp
folder (`ssp_export_*`) until a later download removes files older than six hours.

## Limits

The pages are separate reads, not one snapshot: a row written during the download may or may not be in it, and in a
table without a primary key a row updated meanwhile can be missed or repeated. The ZIP is built before the first byte
is sent, so the proxy and FastCGI timeouts must allow for the largest tenant.
