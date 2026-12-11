# Upgrading from 16.x to 17.0

17.0 is a MAJOR release with one rule: **the framework has exactly one database API,
`Database::fn('<postgres_function>', [params])`.** The logic lives in the SQL function. No framework class builds
SQL text in PHP or opens its own PostgreSQL connection any more. `tests/Unit/OneDatabaseApiGuardTest.php` fails the
build if one comes back.

The remaining transports are `gateway` (default) and `pgandroid` (on-device Android). Nothing changes for an
application that already reaches PostgreSQL only through `Database::fn()` and `DB_MODE=gateway`. Check your
application for the items below before you update.

```bash
grep -rnE "DB_MODE=direct|TenantQueryBuilder|TenantConnectionManager|DbConnectionPool|DirectTransport|tenant_db\(|db_connection\(|db_set_config|db_pool_stats|new TenantResolver\(|new AuthService\(|auth_load(_fn|_merge)?\(\\\$|UserLoader::|StoneScriptPHP\\\\Migrations" src/ public/ .env*
```

## 1. `DB_MODE=direct` is removed

An `.env` that still sets `DB_MODE=direct` now **fails at boot** with a message that names the replacement. It never
falls back to another transport. `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASSWORD` are no longer read, and
`Env` has no such properties. `DirectTransport` is gone.

Before:
```dotenv
DB_MODE=direct
DB_HOST=localhost
DB_NAME=myapp
DB_USER=postgres
DB_PASSWORD=...
```
After:
```dotenv
DB_MODE=gateway            # or leave it unset
DB_GATEWAY_URL=http://localhost:9000
DB_GATEWAY_PLATFORM=myapp
```
Run a StoneScriptDB gateway in front of the database and deploy your schema with `php stone gateway:migrate-main`.
Every `Database::fn()` call works unchanged. `DB_MODE=pgandroid` on Android is unchanged.

`DbTransportException::CONNECTION_FAILURE_SQLSTATES` replaces `DirectTransport::CONNECTION_FAILURE_SQLSTATES`.

## 2. `TenantQueryBuilder` is removed

Before:
```php
$builder = new TenantQueryBuilder($pdo, 'products');
$rows = $builder->where('active', true)->orderBy('name')->limit(20)->get();
```
After: write one PostgreSQL function per query and call it.
```sql
-- src/postgresql/functions/list_active_products.pgsql
CREATE OR REPLACE FUNCTION list_active_products(p_tenant_id UUID, p_limit INT)
RETURNS TABLE (o_id BIGINT, o_name TEXT) LANGUAGE plpgsql AS $$
BEGIN
    RETURN QUERY SELECT id, name FROM products
    WHERE tenant_id = p_tenant_id AND active ORDER BY name LIMIT p_limit;
END $$;
```
```php
$rows = Database::fn('list_active_products', [TenantContext::id(), 20]);
```
Pass the tenant id from `TenantContext` (set by `TenantMiddleware` from the verified token), never from request
input. On a database-per-tenant platform the gateway already routes the call to the tenant's database, so the
function needs no tenant filter.

## 3. `TenantConnectionManager`, `DbConnectionPool` and the connection helpers are removed

`tenant_db()`, `db_connection()`, `db_set_config()` and `db_pool_stats()` handed out raw PDO connections.
`tenant_db_name()` stays.

Before:
```php
$stmt = tenant_db()->prepare('SELECT * FROM orders WHERE id = ?');
$stmt->execute([$id]);
$order = $stmt->fetch();
```
After:
```php
$order = Database::fn('get_order', [$id])[0] ?? null;
```

## 4. `auth_load*()` and `UserLoader` no longer take a PDO

Before:
```php
$user = auth_load($pdo, fn ($u) => FnGetUser::run($u->user_id));
$user = auth_load_fn($pdo, FnGetUser::class);
$user = auth_load_merge($pdo, fn ($u) => FnGetUser::run($u->user_id));
UserLoader::load($authUser, $pdo, $loader);
```
After:
```php
$user = auth_load(fn ($u) => Database::fn('get_user', [$u->user_id])[0] ?? null);
$user = auth_load_fn(FnGetUser::class);
$user = auth_load_merge(fn ($u) => Database::fn('get_user', [$u->user_id])[0] ?? null);
UserLoader::load($authUser, $loader);
```
The loader is now called with the user only. A loader written as `fn ($u, $db) => ...` must drop `$db`.

## 5. `TenantResolver`: token only, no database

The constructor no longer takes a PDO or a tenant table. The tenant comes from the verified token (`jwt`) only.
The `header`, `subdomain`, `domain` and `route` strategies are removed because they let a request header, host or
route parameter choose the tenant. Naming one now fails at construction (`InvalidArgumentException`). It no longer
waits for the first request.

Before:
```php
new TenantMiddleware(new TenantResolver($authDb, ['jwt', 'header', 'subdomain'], 'tenants'));
```
After:
```php
new TenantMiddleware(new TenantResolver());          // same as new TenantResolver(['jwt'])
```
If you looked tenants up by host name (for example a public storefront with no login), do it in that route through
a function such as `Database::fn('find_tenant_by_host', [$host])` and pass the result to the public, read-only
functions of that route. Do not put it in `TenantContext` and do not route the gateway with it: `TenantContext` and
tenant database routing come only from a verified token, so a request can never choose a tenant for itself.

## 6. `AuthService` standalone mode uses its own functions

`new AuthService($pdo, $config)` becomes `new AuthService($config)`. The old call fails at boot with a `TypeError`.
Standalone mode no longer creates tables at runtime. Its schema ships with the framework:

```bash
composer update progalaxyelabs/stonescriptphp
php stone gateway:migrate-vendor-main --only=StandaloneAuth
```
This creates `auth_standalone_users`, `auth_standalone_refresh_tokens` and the `auth_sa_*` functions. Refresh tokens
are now stored as their SHA-256 hash.

The old tables were named `users` and `refresh_tokens`. 17.0 does not touch them. To keep existing accounts and
sessions, run [`sql/standalone-auth-copy-from-16.sql`](sql/standalone-auth-copy-from-16.sql) once by hand
(`psql -f`) on a backed-up database. It **must** run after the migrate step above and **before the app serves any
17.0 traffic**, with the **16.x app stopped** (no writes to `users` / `refresh_tokens`) from the copy until 17.0
takes over: an account 16.x creates after the copy is not copied, and its id goes to the next 17.0 sign-up. The new table numbers accounts from 1 and a JWT carries the account id, so an account registered on
17.0 before the copy would take an old account's id, and with it that account's data. Do not put it in a gateway
migration: it refuses on any database without the old tables.

The script copies accounts with their ids and the live refresh tokens (hashed, each only to the account it was issued
for), and leaves the old tables alone. While it runs it holds an exclusive lock on the new tables, so no sign-up can
slip in. It refuses and copies nothing when two old accounts differ only in email case (17.0 allows one account per
email, case-insensitive), or when the new table holds any account it did not copy itself (a 17.0 sign-up). In that
case restore the pre-upgrade backup and run it before serving traffic, or move the accounts by hand. A re-run
copies nothing new and never brings back a session logged out on 17.0. It refuses if an account it copied was
deleted since (it would restore it), and it must use the same `TimeZone` as the first run. Drop the old tables yourself
once you have checked the copy. `CentralizedAuth` is unchanged.

Before upgrading, look for old accounts whose emails differ only in case:
```sql
SELECT lower(email), count(*), string_agg(id::text, ', ') AS ids FROM users GROUP BY 1 HAVING count(*) > 1;
```
Pick the account each person keeps, move what belongs to the others onto it in your own tables, then delete the
others (or give them a distinct email). Only one account per email can exist after 17.0, and the copy refuses
until the list is empty.

## 7. `php stone tenant:*` is removed

`tenant:create`, `list`, `status`, `migrate`, `seed`, `suspend` and `activate` now exit 2, name the replacement and
change nothing (`tenant:delete` was already retired in 16.2).

| Old | Use instead |
|-----|-------------|
| `tenant:create` | the provision-tenant route (`php stone generate tenancy`, `TenantProvisioningSequence`) |
| `tenant:list` / `tenant:status` | `Database::fn('tenancy_list_tenants', ...)` / `Database::fn('tenancy_get_tenant_status', [$id])` |
| `tenant:suspend` / `tenant:activate` | `Database::fn('tenancy_set_tenant_status', ...)` |
| `tenant:migrate` | `php stone gateway:migrate-tenant --database-id=<id>` |
| `tenant:seed` | your provisioner's `seedData()` through `Database::fn()` |

## 8. `seed rbac` and `create:admin` go through the gateway

Before, both opened their own database connection. Now:
```bash
php stone seed rbac                 # stages migrations/005_create_rbac_tables.sql, 006_seed_rbac.sql and
                                    # functions/rbac_create_super_admin.pgsql (never overwrites)
php stone gateway:migrate-main      # applies them
php stone create:admin              # calls Database::fn('rbac_create_super_admin', ...)
```
`create:admin` needs the `users` table from `php stone generate auth:email-password`.

## 9. Email-password scaffold: regenerate the routes

Routes generated before 17.0 call `tenant_db()` / `db_connection()` and no longer run. Delete them
(`src/App/Routes/Auth/{Login,Register,VerifyEmail,ResendVerification,PasswordReset,PasswordResetConfirm}Route.php`)
and run `php stone generate auth:email-password`. It also writes six `auth_ep_*` functions; deploy them with
`php stone gateway:migrate-main`. The generator never overwrites, so customised routes must be merged by hand.

Before:
```php
$db = tenant_db();
$stmt = $db->prepare('SELECT * FROM users WHERE email = ?');
```
After:
```php
$user = Database::fn('auth_ep_find_login', [$email])[0] ?? null;
```
Verification and reset tokens are now stored hashed, so links mailed by the old routes stop working and users ask
for a new one. The reset route returns `reset_token` only when `APP_ENV=development` (it used to be returned to any
caller).

Emails are now one account per address, case-insensitive: register, login and `create:admin` compare
`lower(email)`. Accounts created before 17.0 could differ only in case, and login then picks one of them. Find
them before you upgrade:
```sql
SELECT lower(email), count(*), string_agg(user_id::text, ', ') AS user_ids
FROM users WHERE email IS NOT NULL GROUP BY 1 HAVING count(*) > 1;
```
Keep one account per person, move their data (roles, your own rows) onto it, and delete the others or give them a
distinct email. A newly generated `001_create_users_table.sql` adds a UNIQUE index on `lower(email)`. On a database
that still has case variants it creates a plain index and logs a WARNING instead. Once the list above is empty,
add the unique index:
`CREATE UNIQUE INDEX idx_users_email_lower_unique ON users (lower(email)) WHERE email IS NOT NULL;`
(drop `idx_users_email_lower` afterwards if it was created).

The unused `mobile-otp` templates (no generator ever wrote them) and the unused `Templates/Auth/email-password`
leftovers `email-password.php.template` and `users.pgsql.template` are removed.

## 10. `StoneScriptPHP\Migrations` is removed

The class ran migrations on its own `pg_connect()` connection. No `stone` command used it. Use
`php stone gateway:migrate-main` / `gateway:migrate-tenant`.

## 11. `PluginInterface::migrationPaths()` / `schemaPaths()` have no consumer

They stay in the interface so plugins keep compiling. Nothing reads them since `Migrations` is gone. Ship plugin SQL
as vendor schema (`src/<Feature>/Schema/{tables,functions}`, activated with `gateway:migrate-vendor-main`).

## 12. The data-export worker pages through `Database::fn()`

The worker written by `php stone generate data-export` no longer opens its own PDO connection or builds SQL from the
manifest. `WorkerDbConnection` and `CursorStreamer` are gone; `KeysetPager` reads each table through a **page
function** you write, one call per page (keyset pagination). The worker no longer reads `DB_HOST`/`DB_PORT`/
`DB_NAME`/`DB_USER`/`DB_PASSWORD`; it uses the app's normal `DB_MODE`/gateway settings.

Each manifest entry names its page function, the key it pages by, the column that is checked against the scope on
every row, and the exported columns. `resolve_tenant_database`, `cursor_statement_timeout_ms` and
`cursor_idle_in_transaction_timeout_ms` are gone: with `tenancy_mode = 'db_per_tenant'` the gateway routes the job's
page calls to the tenant's database by tenant id (this needs `DB_MODE=gateway` and `DB_GATEWAY_TENANT_SCHEMA_NAME`),
and each page is one short call, so nothing is held open between pages.

Before (`src/config/data-export.php`):
```php
'orders' => [
    'table'    => 'orders',
    'columns'  => ['id', 'tenant_id', 'total_amount', 'created_at'],
    'where'    => 'tenant_id = :tenant_id',
    'order_by' => 'id',
],
```
After:
```php
'orders' => [
    'function'     => 'export_page_orders',
    'key'          => 'id',
    'scope_column' => 'tenant_id',   // every returned row must carry the job's tenant id here
    'columns'      => ['id', 'total_amount', 'created_at'],
],
```
```sql
CREATE OR REPLACE FUNCTION export_page_orders(p_scope_value TEXT, p_after_key TEXT, p_limit INTEGER)
RETURNS TABLE (id BIGINT, tenant_id TEXT, total_amount NUMERIC, created_at TIMESTAMPTZ)
LANGUAGE plpgsql STABLE AS $$
BEGIN
    RETURN QUERY
    SELECT o.id, o.tenant_id, o.total_amount, o.created_at
      FROM orders o
     WHERE o.tenant_id = p_scope_value
       AND (p_after_key IS NULL OR o.id > p_after_key::BIGINT)
     ORDER BY o.id
     LIMIT p_limit;
END;
$$;
```
The worker fails the job (and deletes the partial file) when a row's `scope_column` does not match, when a page is
longer than `p_limit`, or when a page does not move past the previous key. `scope_column` may be `null` only for
`tenants` tables with `tenancy_mode = 'db_per_tenant'`.

To upgrade a generated worker: delete `src/App/Lib/DataExport/{CursorStreamer,WorkerDbConnection,CsvStreamExporter,
XlsxStreamExporter,ExportWorker,CellSanitizer}.php`, run `php stone generate data-export --skip-route` again (it only
writes missing files, so your config and routes stay), rewrite each manifest entry as above and add its page
function. Remove the worker's `DB_*` connection variables.

## 13. `Database::internal_query()` is removed

It only ever threw. Use `Database::fn()`.

## What still opens its own connection

- `cli/validate-schema-contract.php` (`php stone validate schema-contract`) is the only one. It is a deploy-time
  developer check, never part of a running app and not under `src/`: it reads only the system catalog (`pg_catalog`)
  of the database you name with explicit credentials, to compare your generated `Fn*` wrappers with the function
  signatures actually deployed there. That needs the real catalog of a target database, which no application
  function exposes. It is listed by name in the
  guard test; nothing under `src/` has an exception.
