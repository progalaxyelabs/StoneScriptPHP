# "Download my data"

`GET /portal/tenant/{tenantId}/export` answers a ZIP of the tenant's own data:

- `all-data/<table>.csv`: every table of the tenant database, every column except secrets
- `manifest.json`: export time, tenant id and the row count of each file
- whatever the platform adds

## Set up

1. `php stone generate tenant-export`, then `php stone gateway:migrate-tenant --database-id=<uuid>` for every
   existing tenant database.
2. Install the PHP extension `ext-zip` for PHP-FPM. Without it the route answers 500 and the log names the extension.
3. **Run the preview and review it**: `php stone tenant-export:preview --tenant=<uuid> [--route='App\Routes\ExportDataRoute']`
   prints every table and column that would be exported and everything left out, without reading a row. Secrets are
   recognised by name only, so read the whole exported list. Correct it with the hooks below, and run it again whenever
   the tenant schema changes. It exits 1 when a hook names something that does not exist.
4. Add the route: `'/portal/tenant/{tenantId}/export' => ['handler' => TenantExportRoute::class, ...]`.
5. In the portal, mount the "Download My Data" card of `ngx-stonescriptphp-client` above the delete card.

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
| `excludedColumns()` | `"table.column"`: secrets the name filter cannot see, including any JSON column holding one |
| `includedTables()` | session or settings tables that are the tenant's data after all (`class_sessions`) |
| `tablesFolder()` | where the per-table files go (default `all-data`) |
| `maxPerHour()`, `timeLimitSeconds()`, `filename()` | limits and name |

Never exported: tables named `framework_*` or `_*`, migration ledgers, `request_logs`, `webhook_quarantine` and the
credential stores (`api_keys`, `oauth_providers`, refresh, reset and verification tokens, `tenant_provision_requests`).
Also left out, unless `includedTables()` names them: `*_sessions` tables, and settings tables (`settings`, `app_settings`,
`*_config`, ...) made of a key column and a value column.

Columns dropped by name: passwords (`pwd`, `*_pass`), secrets, credentials, encrypted values, signing/API keys, tokens,
salts, HMACs, cookies, webhook URLs, one-time, verification, reset, MFA and backup codes, and login PINs (`mpin`,
`pin_hash`, `login_pin`, `user_pin`, `staff_pin` and any other `*_pin`). Postal codes are kept: `pin`, `pin_code`, and `*_pin`
after a word for a place or a party to a delivery (`from_pin`, `delivery_pin`, `branch_pin`, `consignee_pin`). A login PIN
stored in a column called just `pin` must be in `excludedColumns()`.
`manifest.json` lists everything that was left out.

The URL's `{tenantId}`, the signed-in tenant and the database the gateway client is routed to must all be the same, or
the request is refused. An install with one workspace in one database overrides `routedTenant()`.

Independently of routing, the database itself is checked (`framework_export_foreign_data`): if any table has a
`tenant_id` of another tenant, or a tenant registry (`tenant_db_name`) lists more than one, nothing is exported.
A shared database keyed by some other column name cannot be detected: do not add the route there.

Temporary files are removed when the request ends, also after a memory or time-limit error, which marks the download
`failed`. (After a memory error this needs a few spare MB: set `memory_limit` in php.ini, not with `php_admin_value`, so
that PHP may raise it for the cleanup.) A process that is killed outright, or runs out of time inside the final compression, leaves them in the system temp folder (`ssp_export_*`); the next request to
the route removes files older than six hours. To not depend on a next request, use the systemd rule in
`contrib/tmpfiles.d/`. Such a killed download counts as running, and blocks the next one, for twice
`timeLimitSeconds()` (10 minutes by default; six hours when the limit is 0).

## Limits

The pages are separate reads, not one snapshot: a row written during the download may or may not be in it, and in a
table without a primary key a row updated meanwhile can be missed or repeated. The ZIP is built before the first byte
is sent, so the proxy and FastCGI timeouts must allow for the largest tenant.
