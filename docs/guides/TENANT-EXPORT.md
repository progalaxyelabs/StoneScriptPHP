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
   the tenant schema changes. It exits 1 when a name in a hook has no effect.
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
| `includedTables()` | session, token, code or settings tables that are the tenant's data after all (`class_sessions`, `queue_tokens`). **Including a key/value table exports every value in it, secrets included** |
| `includedColumns()` | `"table.column"`: columns dropped by name that are plain data (`orders.customer_pin` holding a postal code). No effect on a table that is left out or on a key/value settings table; `excludedColumns()` wins |
| `tablesFolder()` | where the per-table files go (default `all-data`) |
| `maxPerHour()`, `timeLimitSeconds()`, `filename()` | limits and name |

Never exported: tables named `framework_*` or `_*`, migration ledgers, `request_logs`, `webhook_quarantine` and the
credential stores (`api_keys`, `oauth_providers`, refresh, personal access, password reset and verification tokens,
`tenant_provision_requests`). Also left out, unless `includedTables()` names them: tables with `credential`, `secret` or
`token` in the name (not `secretaries`), API key, OTP and MFA, backup, recovery, verification, login, reset, magic, access, auth
and authorization code tables (`user_api_keys`, `otp_codes`, `magic_codes`, `access_codes`, `oauth_authorization_codes`),
SMS, email, phone, device and other sign-in code tables (`sms_codes`, `phone_verifications`, `one_time_codes`,
`device_codes`), PIN tables (`user_pins`), `*_sessions` tables, and settings tables (`settings`, `app_settings`,
`*_config`, ...) made of a key column and a value column.

Password tables (`password`, `user_passwords`, `password_history`, `password_hashes`) are never exported, and
`includedTables()` cannot bring them back. A bare `hash` or `digest` column on any other table is dropped too;
`includedColumns()` restores it (`files.digest`).

Columns dropped by name: passwords (`pwd`, `pw`, `*_pass`), secrets, credentials, security answers, encrypted values,
signing/access/encryption/master/license/API/SSH/session/auth keys, tokens, JWTs, `*_seed`, salts, HMACs, cookies, webhook
URLs, magic, reset and login links, one-time, verification, access, authorization, reset, MFA and backup codes, and login PINs (`pin`,
`mpin`, `upipin`, `pin_hash`, `login_pin`, `staff_pin`, `store_pin` and any other `*_pin`). Postal codes are kept: `pincode`,
`pin_code`, and `*_pin` after a word for an address or a party to a delivery (`from_pin`, `delivery_pin`,
`consignee_pin`). `store`, `shop`, `branch`, `office`, `site`, `company`, `business` and `home` before `_pin` also need
`address`, `postal`, `delivery`, `shipping`, `billing` or `pincode` in the name: `store_address_pin` is kept,
`from_store_pin` is not. Plain data under a dropped name comes back with `includedColumns()`: a postal code called
`customer_pin`, `branch_pin` or just `pin`, a card approval code (`payments.auth_code`), a medicine's `salt`, a product's
`product_master_key`, a ticket's `boarding_pass_code`, a count such as `backup_codes_remaining`. Name each as
`"table.column"`.

Check the preview for the opposite too: secrets the rules do not recognise are exported. A login PIN called
`staff_pin_code` or `pin_number` is one. The same goes for a table such as `invite_codes` or `activation_codes` with a
bare `code`: it is exported unless you name it in `excludedTables()`.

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
