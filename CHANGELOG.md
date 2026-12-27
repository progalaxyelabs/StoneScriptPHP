# Changelog

All notable changes to StoneScriptPHP will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [18.0.1] - 2026-12-27

Security fix. The Router read the request path with `parse_url`, so a raw `//x/api/y` was taken as host `x` plus path `/api/y`,
while a front proxy sees the path `/x/api/y`. A path rule at the proxy (an IP fence on `/api/...`) could be walked around.
- New `Router::requestPath($uri)` (no host parsing; only an absolute-form `http://host/path` loses its scheme and host). `dispatch()`
  and `RateLimitMiddleware` use it.
- A request path that starts with `//` is refused with 400 before any routing or sign-in check. Two readers of the same
  URI could otherwise disagree (`//items/health` as host `items` + `/health`, which a sign-in exclusion lets through,
  against the protected route `/items/{id}`).
- One source for the path: new `Router::pathOf($request)` returns the path the Router dispatched, else the canonical
  form of `REQUEST_URI`. `JwtAuthMiddleware`, `AuthMiddleware`, `RateLimitMiddleware`, `SubscriptionMiddleware`,
  `RequestLogger`, `AuditTrail` and the robots.txt answer use it; none runs `parse_url` on `REQUEST_URI` any more
  (a test fails if code in `src/` does).
- Refresh and exchange never mint from an old token on a kept copy of the turned-off identity list. New interface
  `FreshRevocationCheck` (implemented by `HybridApiTokenJwtHandler`): before a new token is minted, the list is read from
  auth for that call. Used by the cookie refresh (`RefreshRoute`), the persisted-session refresh
  (`RefreshTokenIssuer::refresh`, so also `BodyRefreshRoute`) and the tenant token exchange (`IdentityRevocationFeed::refusesFresh()`).
  A turned-off identity is refused (401 `invalid_grant`, nothing minted, no new cookie). If auth cannot be asked the
  answer is 503 `token_verifier_unavailable`, and the check runs before the token storage marks the old refresh token
  as used, so the person is not signed out by an outage.
- The original sign-in time is carried unchanged through every rotation as the claim `auth_time`; the list is compared
  against `auth_time` (a token without it: its own `iat`, which is then the sign-in). A token minted just before a
  turn-off therefore cannot outlive it, and its successors are refused. A person turned off, turned on and signed in
  again has a later sign-in time and is not refused.
- Cookie refresh (`RefreshRoute`, without a persisted-session issuer) kept only `user_id`, `sub` and `type` in the rotated
  refresh token, so the turned-off list could no longer find the person. The identity and tenant claims now travel with
  every rotation. With `HybridApiTokenJwtHandler`, a refresh token that has no `identity_id` (issued before this fix)
  is refused with `invalid_grant`; the person signs in again and gets one that is checked. A token that names nobody
  also makes `IdentityRevocationFeed::refusesFresh()` refuse.
- Cost: one request to auth per refresh and per exchange (not per API call).

## [18.0.0] - 2026-12-27

MAJOR. An application no longer holds the gateway admin token. Needs gateway 5.6.0 or newer for account closing.
- `GatewayTenantDatabaseRemover` and `TenantTeardownRoutes` use the platform's teardown-scope token
  (`DB_GATEWAY_TEARDOWN_TOKEN`, option `gateway_teardown_token`) and call `POST /teardown/database/remove`.
  The option `gateway_admin_token` and the admin route are gone. Issue the token with `POST /admin/platform-token`
  `{"platform":"<p>","scope":"teardown"}` and set it for the platform.
- `TenantProvisioner` no longer takes `$adminToken` (it was unused: the runtime token is the only credential it sends).
  Remove that argument from every subclass constructor and call; pass `platformToken: $env->DB_GATEWAY_PLATFORM_TOKEN`.
  A call that still passes it is refused at construction. `postToGateway()` now requires the bearer token.
- Remove `DB_GATEWAY_ADMIN_TOKEN` from the application's runtime `.env`; it stays a workstation/deploy-tool setting.

## [17.10.0] - 2026-12-27

MINOR. Redis can be used with one ACL user per service, so its `default` user can be turned off.
- New optional `REDIS_USERNAME` (with `REDIS_PASSWORD`) for the cache; `Cache` and `CacheManager::configure()` take a last
  `username` argument. Without it nothing changes: the password alone logs in as `default`. If your own `Env` class already
  declares `REDIS_USERNAME`, its type must be `?string`.
- `PlatformTokenService` logs in with the user name in its Redis URL (`redis://user:password@host:port`). It used to ignore
  the name and log in as `default`: remove a made-up name from the URL if you have one.
- Fixed: `PlatformTokenService::fromEnv()` never read `PLATFORM_REDIS_URL` / `REDIS_URL` and always used localhost, unless
  your own `Env` class declared them.
- The ACL user needs its own key prefix (`REDIS_PREFIX`) and the commands the cache uses.

## [17.9.0] - 2026-12-27

MINOR, security. A turned-off identity stops working on the API within about 15 seconds (up to 10 minutes while the auth
service cannot be reached), not at token expiry.
- Central auth (progalaxyelabs-auth) lists every identity it ever turned off, with a cut-off time, at
  `GET /api/auth/revocations`. New `IdentityRevocationFeed` reads it (a file copy shared by all workers, 15 s TTL).
- `TrustedIssuerVerifier` and `HybridApiTokenJwtHandler` (the default for external and hybrid mode) refuse any token,
  central or tenant, access or refresh, of a listed identity issued at or before the cut-off, and
  `TokenExchangeService::validateIdentityToken()` refuses it too, so a sign-in token cannot be exchanged for a new
  platform token. The feed is used for a JWKS URL that ends in `/api/auth/jwks` (or an issuer that sets
  `revocations_url`); other identity providers and builtin mode have no such list.
- An unreadable list is never taken as "nobody is revoked": the last good copy serves up to 10 minutes, after that tokens
  are refused. **Upgrade:** the API must reach the auth service's `/api/auth/revocations` (same host as the JWKS); the
  auth service must be upgraded first, to a version LATER than 2026.12.27.1 (that one has the list, but a token exchanged
  in the seconds after a turn-off could outlive it). An auth service that stays down for more than 10 minutes now stops
  signed-in users too.
- **Changed:** when a token cannot be checked (keys or list unreadable), protected routes, the token exchange and accepting
  an invitation answer 503 `token_verifier_unavailable` instead of 401, so clients keep the session and try again.
- One request at a time asks auth for the list; the others go on with the last good copy. After a failed read auth is
  asked again only after 5 seconds.
- **Security:** the cached signing keys (JWKS) and the turned-off list now live in a directory only the API's own OS user
  can read (`<temp>/ssp-auth-<uid>`, 0700). Before, the key cache had a predictable name in the shared temp dir (and in
  APCu, which PHP-FPM pools share), so another OS user on the same server could plant signing keys. A `cacheDir` you
  configure yourself is used as is: make sure only the API's user can write to it. Old `stonescriptphp_jwks_*` files in the
  temp dir are no longer read and can be deleted.

## [17.8.0] - 2026-12-26

MINOR. Subscriptions: `tenant_id` of `subscriptions`, `subscription_payments` and `subscription_orders` is UUID (was TEXT),
so a platform can put a real foreign key from it to its tenants table and the gateway's tenant removal takes the
subscription rows with the tenant (a TEXT column could not have the key; every removal left the row behind).
- The framework ships the upgrade: `Schema/migrations/20261226_090000_sub_tenant_id_uuid.pgsql` (staged by
  `sync-vendor-schema`). It retypes the three columns through `_stonescriptdb_gateway_change_column_type`
  (`lock_timeout` 5s, `USING tenant_id::uuid`), adds `tenant_id` indexes, and adds `<table>_tenant_fk` ->
  `tenants(uuid)` `ON DELETE NO ACTION NOT VALID` (never CASCADE). A table with orphans stays NOT VALID and the count is
  reported; it is validated when there are none. Re-runnable: an already-uuid column, an existing key and a missing
  `tenants` table are skipped. A value that is not a uuid stops the migration with the count and the query that finds
  the rows; nothing is rewritten or deleted. A table created by table sync is UUID from
  its declaration. `SubscriptionRoutes::getSchemaFiles()` now also lists `sub_tenant_uuid` and the migration: an app that
  copies those files by hand must copy both.
- The functions work on both the old TEXT and the new UUID column (`tenant_id::text` comparisons), so the functions-first
  deploy order leaves no window where a subscription check throws.
- New function `sub_tenant_uuid(text)`: uuid or NULL. `sub_get_status` of a non-uuid id finds nothing; `sub_activate` /
  `sub_record_order` raise `tenant_id % is not a uuid`; `POST /subscription/admin/activate` answers 400. Nothing stores
  a guess. Apps whose tenant ids are not uuids cannot take this release.
- **Upgrade:** an app whose own SQL compares these columns with a TEXT value (`tenant_id = p_tenant_id::text`) must
  change those comparisons first; on a uuid column they fail with `operator does not exist: uuid = text`.

## [17.7.1] - 2026-12-26

PATCH. Follow-ups to the 17.5.4 data download review. Integrators: run `php stone tenant-export:preview` again; the
export now leaves out more tables and columns.

### Changed
- Tables whose secret sits in a bare `code` column are left out whole: magic, access, auth, verify and authorization
  code tables (`magic_codes`, `access_codes`, `oauth_codes`, `oauth_authorization_codes`), phone, email and mobile
  verification tables, sign-in, one-time, sms and email code tables, `passcodes`, and `user_pins`.
  `includedTables()` brings one back.
- Password tables (`password`, `user_passwords`, `password_history`, `password_hashes`) are internal: left out whole,
  and `includedTables()` can never bring them back.
- A bare `hash` or `digest` column is dropped on every table (`users.hash`, `files.digest`);
  `includedColumns()` restores it.
- Guide: `product_master_key`, `boarding_pass_code` and `backup_codes_remaining` are dropped by name but are not secrets;
  `includedColumns()` restores them (now covered by a test).

## [17.7.0] - 2026-12-26

MINOR, security, **BREAKING**: third-party JWKS issuers whose tokens carry no `platform_code` claim are now refused
(401); list the codes you accept per issuer (see Upgrade). A token minted for another platform is now refused (401) on
EVERY route, not only on routes that carry their own platform gate. Central auth signs for all platforms with one key, and `TrustedIssuerVerifier` checked
signature, `iss` and `exp` only, so an other-platform token authenticated against another platform's API. (The
tenant claims were stripped, but the identity was accepted.)

- `TrustedIssuerVerifier` now requires the token's `platform_code` claim to be one of the platform codes the API
  accepts: the issuer entry's `platform_codes` list, default this API's `PLATFORM_CODE`.
  - issuer `kind: jwks` (tokens this API did not sign): claim missing, empty or not allowed => rejected. An API with
    no platform code accepts nothing from such an issuer.
  - issuer `kind: local` (this API's own key): a missing claim is still accepted; a claim naming another platform is
    rejected, also when the API has no platform code configured (no fail-open).
- `AccessTokenMiddleware` and `RefreshTokenMiddleware` answer 401 `Unauthorized: token was issued for another platform` (`TrustedIssuerVerifier::lastRejection()`).
- `ValidateJwtMiddleware` and `Routing\Middleware\JwtAuthMiddleware` now answer 401 for a token naming another platform
  (`TenantClaimPolicy::namesAnotherPlatform()`); they used to strip the tenant claims and still authenticate it.
- No setting admits a claim-less token from a JWKS issuer, and the generic middlewares refuse any named platform when
  the API has no platform code configured (they used to admit it).
- `JwtAuthMiddleware`/`ValidateJwtMiddleware` admit the codes any `TrustedIssuerVerifier` in the process was given
  (`platform_codes`) plus this API's own code, so a listed code is not refused before the typed middleware runs.
- `'typed_auth' => ['platform_codes' => [...]]` (Application::run) and the `platform_codes` option of
  `AuthMiddlewareRegistrar::forMode()` pass the allow-list to the central-auth issuer entry.
- **Upgrade:** an app that deliberately takes tokens of several platform codes (for example workspace codes minted by
  its own sign-in surfaces) must list them: `'platform_codes' => ['app', 'app-crm']` on the issuer entry in `typed-auth.php`.

## [17.6.1] - 2026-12-26

PATCH, security. `Router::dispatch()` now puts the route's declared `group` and `action` into `$request['route']`.
Before, they were registered but never handed to middleware, so any middleware that gates on `group` (for example an
app's "payroll" membership gate) never ran and its routes were open to every signed-in account. Update and redeploy
any app that gates on `$request['route']['group']`.

### Fixed
- `$request['route']['group']` and `['action']` are now set for matched routes.

Also in this release: `Router::dispatch()` canonicalises the path before matching. Paths containing an encoded slash
or backslash (`%2f`, `%5c`), a raw backslash, or a dot segment (raw or `%2e`) are refused with 400. Repeated slashes
are collapsed and percent-encoded unreserved characters are decoded (`/api/%70ayroll` is `/api/payroll`), so a path
can no longer reach a route, or skip its gate, differently from how a front proxy read it.

### Added
- `Router::canonicalPath()`; tests for ambiguous paths (`/x/1%2f..%2f..%2fhealth`, `//api//payroll/me`, `/api/%70ayroll/me`).
- Tests through the real Router: a group gate refuses a non-member (read and write) and lets a member through; every
  `$request['route'][...]` key read in `src/` must be one the Router passes.

## [17.6.0] - 2026-12-25

MINOR. Builtin Google sign-in keeps Login and Register apart. Needs `@progalaxyelabs/stonescriptphp-client-core` 4.7.0
or newer in the app, which sends the `intent`; without it every sign-in counts as a login.

### Added
- `GoogleOAuthAccountResolver` with `find()` (Login, never creates) and `create()` (Register, never signs in to an
  existing account). Login without an account answers `no_account_here`, Register with one `account_exists_here`: an
  `oauth_error` message with that `error`, a plain question as `message`, no token and nothing created.
- `no_account_here` carries `verified_profile` (e-mail and name) so the Register screen can be filled in.
- `AccountQuestion::resolve()` and `GoogleOAuthCallbackRoute::withIntent()` for apps with their own callback.

### Changed
- `GET /oauth/google` reads `intent` (`signin` or `signup`) and signs it into the state; the callback obeys it. Before,
  it was ignored. Anything but `signup` is a login.

### Deprecated
- `GoogleOAuthUserResolver`: its single `resolve()` cannot tell the two screens apart, so an upsert there creates an
  account on Login. It still works as before and raises a notice. Removed in the next major.

## [17.5.4] - 2026-12-25

PATCH. Follow-ups to the data download filter. Run `php stone tenant-export:preview` again and review the list.

Rolling back below 17.5.2 after deploying its SQL breaks downloads: the older code calls `framework_export_start` with
two parameters, the deployed function takes three. Put the older SQL back too.

### Added
- `TenantExportRoute::includedColumns()` brings back a column that only looks like a secret, such as a `customer_pin`
  holding a postal code. It has no effect on tables that are left out or on key/value settings tables.

### Changed
- **A column called just `pin` is now left out**, because it can hold a login PIN. If yours is a postal code, name it in
  `includedColumns()`.
- Now left out: `current_pin`, and `store_pin`, `shop_pin`, `branch_pin`, `office_pin`, `site_pin`, `company_pin`,
  `business_pin` and `home_pin` unless the name also has `address`, `postal`, `delivery`, `shipping`, `billing` or
  `pincode` (`store_address_pin`).
- More secrets are recognised: `pw`, `*_jwt`, `*_totp`, `*_seed`, `security_answer`, SSH, session and auth keys, magic, reset
  and login links, license, master and decryption keys, access and authorization codes (`payments.auth_code`
  too), plurals (`login_pins`, `code_hashes`), `upipin`, `loginpin`, and names written with spaces or hyphens (`Login PIN`).
- Tables with `credential`, `secret` or `token` in the name, and API key, OTP, MFA, backup, recovery, verification, login
  and reset code tables (`user_api_keys`, `otp_codes`) are left out whole. `includedTables()` brings back one that is
  the tenant's data (`queue_tokens`), but never refresh, personal access, password reset or verification tokens.

### Fixed
- `ExceptionHandler::register()` does nothing the second time. Registering twice answered a fatal error with two JSON
  bodies.

## [17.5.3] - 2026-12-24

PATCH. Client generator only.

### Fixed
- In a path with several placeholders, one named with an ECMAScript reserved word (`this`, `return`, `const`, `null`
  and so on), or `data` or `params` where the method has that argument, produced TypeScript that did not compile. Such
  a parameter now gets the `p_` prefix, as `default`, `delete`, `class` and a few others already did. `data`, `params`
  and `options` are prefixed on every verb.

## [17.5.2] - 2026-12-24

PATCH. Hardens the data download before the first use. If 17.5.0 already generated its SQL, run
`php stone generate tenant-export --update` and migrate: `framework_export_start` takes a third parameter.

### Added
- `php stone tenant-export:preview` lists the tables and columns a download would hold and those left out, without
  reading a row. Run it and review the list before adding the route.
- `TenantExportRoute::includedTables()` keeps a session or settings table that is the tenant's data.
- `contrib/tmpfiles.d/`: a systemd rule for files left by a killed PHP worker.

### Changed
- More secrets are recognised: `pwd`, `*_pass`, verification, reset, MFA and backup codes, `hmac*`, cookies, webhook URLs,
  `mpin` and login PINs, also in camelCase. `*_sessions` tables and key/value settings tables are left out whole.
- Without `ext-zip` (now in composer `suggest`) the log names the extension and no download is used up.
- A dead download blocks the next one for twice `timeLimitSeconds()`, no longer a fixed 10 minutes.

### Fixed
- **Cleanup after a PHP fatal error never ran.** The framework's fatal-error handler ended the process before the other
  shutdown functions, so the request log missed the request and the download left its files behind. They all run now,
  and a download that dies this way is recorded as `failed`.
- Postal PIN columns (`pin`, `from_pin`, `delivery_pin`) and names like `secretary_name` are exported again.
- Files older than six hours are removed whenever the route is called, not only when a download starts.

## [17.5.1] - 2026-12-24

PATCH. Fix.

### Fixed
- **`stone generate client`: nested routes get one parameter per path segment.** A route such as
  `/shop/{storeId}/{orderId}/line/{lineId}` was emitted with `${id}` in every slot and a single `id` argument, so
  the same value filled each segment. It now emits `(storeId, orderId, lineId)`. A route with a single placeholder is
  unchanged (`id`); repeated names get a numeric suffix. A nested GET also takes an optional trailing `params?: HttpParams`
  (query string), like list GETs do. After regenerating, update each call to a nested route: tsc flags every one.
  `/a/{id}/x/{id}` now takes `(id, id2)`.

## [17.5.0] - 2026-12-24

MINOR. Additive: nothing changes for a platform until it adds the route. New dependency:
`progalaxyelabs/stonescriptphp-export` (CSV rendering).

### Added
- **"Download my data" ships with the framework, next to delete.** `StoneScriptPHP\Tenancy\Export\TenantExportRoute`
  answers a ZIP with one CSV per tenant table (every column but secrets) and `manifest.json` (row counts, export time).
  A database that holds another tenant's data is refused. Numbers are written exactly as PostgreSQL gives them.
  Owner only, 5 downloads an hour and one at a time, each recorded in `framework_data_exports`. Built on disk page by
  page and sent in chunks. A platform subclasses it to add files or leave tables out. SQL:
  `php stone generate tenant-export`, then migrate every tenant database.
- `FileDownloadResponse`: a route can answer with a file from disk.

## [17.4.0] - 2026-12-23

MINOR. Additive: nothing changes for a platform until it registers the routes.

### Added
- **The endpoints that close an account now ship with the framework, next to provision-tenant.**
  `StoneScriptPHP\Tenancy\Teardown\TenantTeardownRoutes::register()` adds `POST /internal/tenant/deprovision` and
  `POST /internal/account/{revoke,unrevoke,detach}`. They check the shared secret, validate, answer with stable error codes
  and can be repeated safely. A platform supplies only its own steps by extending `TenantTeardownHooks` (billing, files, other rows,
  dump retention) and implementing `AccountTeardownHooks`. Contract: `docs/guides/TENANT-DEPROVISIONING.md`.
- `TenantDeprovisioningSequence::assertRemovable()`: would this request be accepted? Changes nothing.

### Fixed
- `TenantDeprovisioningSequence`: repeating a finished request returns the database removal id again. A caller that
  failed after the removal could never record when the dump may be destroyed.
- `framework_deprovision_record`: a finished step keeps its first result, so a late duplicate run no longer blanks the
  removal id. Regenerate it with `php stone generate tenancy`.

## [17.3.0] - 2026-12-18

MINOR. Additive: nothing changes for a platform until it sends the new events or sets the new option.

### Added
- Analytics: `visit_load` / `visit_boot` events on `POST {prefix}/track`. Their `data` goes through the new
  `StoneScriptPHP\Analytics\VisitReport::clean()` whitelist (device model, OS version, screen, display mode, storage
  persistence and quota, navigation type, sign-in state as a code, landed screen). Every other key is dropped; ranges and
  lengths are bounded; no field exists for names, e-mails, phones, tokens, text or location. No IP or referrer is stored
  for these events. Do-Not-Track and Global Privacy Control store nothing.
- Analytics option `browser_cookie` (+ `browser_cookie_domain`), off by default: a server-issued random first-party browser
  id (`StoneScriptPHP\Analytics\BrowserCookie`; HttpOnly, Secure, SameSite=Lax, 400 days, renewed on every visit) used as the
  session id of visit events, so visits hours or days apart link up. The response carries `new_browser`.
- `landed` / `path` in visit events are reduced by `VisitReport::route()` before storage: no query or fragment, at most three
  segments, and an id- or token-looking segment (over 16 characters, or containing a digit) becomes `:x`.
- `Analytics\TrackThrottle`: a per-client, per-minute counter shared by all PHP-FPM workers (one small file per client and
  minute in the system temp dir; fails open).

### Fixed
- `POST {prefix}/track` was not rate limited at all: it used `Security\RateLimiter`, whose history lives in the object, and
  the object is rebuilt on every request. It now uses `TrackThrottle`, so `rate_limit` (events per IP per minute) holds.
- Visit events: the stored `User-Agent` is cut to 300 characters; the cookie is `Secure` whenever the request came over
  https (also through a proxy that rewrote Host to localhost), and `[::1]` counts as local only over plain http.

## [17.2.0] - 2026-12-17

MINOR. provision-tenant needs only an identity and a platform. Contract and platform steps: `docs/upgrading/UPGRADING-17.2.md`.

### Changed
- Legacy implicit path: an identity with an active membership but none marked owner (creators predating `is_tenant_owner`) gets 409 `membership_exists`, never a build. Release rule: take 17.2 only after the auth with `is_tenant_owner` in the memberships list is live.
- `provision-tenant`: `tenant_name` is optional (empty = an unnamed tenant). `idempotency_key` stays required.
- One tenant per (identity, platform) is enforced in the route: the reservation key is derived from the platform and the identity, so a different client key resumes the same (possibly half-built) tenant and never starts a second database.

### Added
- `409 invitation_pending` when the platform's `pending_invitation` hook (or `hasPendingInvitation()`) reports a pending invitation; nothing is created.
- `409 provision_in_progress` (retryable, `Retry-After: 5`) when a build for the same identity is still running.
- `409 tenant_removed` when the identity's earlier tenant was removed (`allow_additional_tenant=true` creates a new one) instead of a 500.
- `409 idempotency_key_other_identity` (a key first used by another identity; built-in and external mode), `409 idempotency_key_reused`, `409 membership_inactive` (a removed or suspended owner membership is never replayed into a token).
- `503 tenant_lookup_failed` / `503 invitation_check_failed` (retryable, `Retry-After: 5`): the membership lookup and the invitation check FAIL CLOSED; nothing is created when they cannot be answered.
- Requires an external auth service that implements the 17.2 tenancy contract (empty name accepted, `auto_provision`). The default path sends `auto_provision=true`; `allow_additional_tenant=true` sends the explicit "add another business".
- `ProvisioningException::$reason` (auth's error code is carried), `MembershipAuthority::reserveTenant(..., bool $autoProvision = false)` (interface gained an optional trailing parameter; custom implementations must add it), `ProvisionRequest::$autoProvision`.

### Fixed
- `ExternalAuthConfig` silently dropped the `pending_invitation`, `after_tenant_row` and `seed_tenant` hooks; they now reach the route.
- Legacy flow: the existing-tenant guard fails closed. A memberships row without `is_tenant_owner` (auth older than #10949) or a failed lookup answers a retryable 503 `tenant_lookup_failed`; it never builds a new tenant and never replays as owner.
- Legacy flow (`LEGACY_TENANCY=true`): an existing membership is replayed only when it is the identity's OWN active owner membership (previously `memberships[0]`, so a staff member could be replayed as the owner of that tenant).
- The Google sign-up OAuth promote now runs under the per-identity lock, so a duplicate gets `provision_in_progress`, not `oauth_session_used`.
- `composer.lock` content-hash was stale against `composer.json`; the client-generator Node.js test skips visibly (fails with `SSP_REQUIRE_NODE=1`) where node is not installed.

## [17.1.0] - 2026-12-13

MINOR. Additive: new projects only; existing projects change nothing until they regenerate and migrate.

### Added
- `php stone generate tenant-governance`: the `_tenant_memberships_protect_creator()` template now lets the
  stonescriptdb-gateway 5.3.0+ test-data cleanup remove a whole test tenant. It honours the transaction-local setting
  `gateway.cleanup_removal` only when its value is exactly `<current database>:tenant_memberships:<deleted row's tenant id>`
  and the tenant is `deprovisioning`. Every other path still raises `tenant_creator_row_undeletable`. A platform opts in by
  listing `<db>:tenant_memberships:trg_protect_tenant_creator` in the gateway's `GATEWAY_CLEANUP_TRIGGER_TABLES`
  (upgrade the gateway to 5.3.0 + set the env, then migrate the function). Every other DELETE trigger on the table, such as `trg_audit_tenant_memberships`, must be listed too. The tenants lookup is evaluated only when the signal matches, so projects without tenancy-core are unaffected.

## [17.0.0] - 2026-12-11

MAJOR. One database API: `Database::fn()`. No framework class builds SQL in PHP or opens its own PostgreSQL
connection; the only direct connection left is the deploy-time `validate schema-contract` CLI. See
`docs/upgrading/UPGRADE-17.md` for every item with a before/after example.

### Removed
- `DB_MODE=direct` and `DirectTransport`; `DB_MODE=direct` now fails at boot naming the gateway. `Env` no longer reads
  `DB_HOST`/`DB_PORT`/`DB_NAME`/`DB_USER`/`DB_PASSWORD`.
- `TenantQueryBuilder`, `TenantConnectionManager`, `DbConnectionPool`, `StoneScriptPHP\Migrations`, and the helpers
  `tenant_db()`, `db_connection()`, `db_set_config()`, `db_pool_stats()`.
- `TenantResolver` strategies `header`, `subdomain`, `domain`, `route` (they let request input choose the tenant), and
  its PDO/table constructor arguments.
- `php stone tenant:create|list|status|migrate|seed|suspend|activate` (exit 2, name the replacement).
- Unused `mobile-otp` auth templates and stale email-password template leftovers.
- `Database::internal_query()` (it only ever threw).
- Data-export worker scaffold: `WorkerDbConnection` and `CursorStreamer`, and the manifest keys `table`, `where`,
  `order_by`, `resolve_tenant_database`, `cursor_statement_timeout_ms`, `cursor_idle_in_transaction_timeout_ms`.

### Changed
- `AuthService` standalone mode: `new AuthService($config)`; schema ships as vendor schema `StandaloneAuth`
  (`auth_standalone_*` tables, `auth_sa_*` functions); refresh tokens stored hashed. Copy script for old data in
  `docs/upgrading/sql/`.
- `auth_load()`, `auth_load_fn()`, `auth_load_merge()` and `UserLoader` take no PDO.
- `seed rbac` stages migration/function files; `create:admin` calls `rbac_create_super_admin` through `Database::fn()`.
- `generate auth:email-password` writes six `auth_ep_*` functions; the routes call only `Database::fn()` and store
  tokens hashed. The reset route returns the reset token only when `APP_ENV=development`.
- `generate data-export`: the worker reads each table through a page function you write, called through
  `Database::fn()` one page at a time (keyset pagination, `KeysetPager`). Every row is checked against the job's
  scope (`scope_column`); `db_per_tenant` exports are routed by the gateway by tenant id.
- `TenantResolver` keeps the 16.2.2 tenant-claim rule: it reads exactly the claims `TenantClaimPolicy` strips.

### Added
- `tests/Unit/OneDatabaseApiGuardTest`: fails the build when code outside `src/Db/` runs SQL itself.

### Security
- The StandaloneAuth copy script must run before the app serves any 17.0 traffic, with the 16.x app stopped. It
  locks the 17.0 tables and refuses when they hold any account it did not copy (17.0 numbers accounts from 1, so a
  17.0 sign-up could otherwise receive an old account's id, data or sessions). It copies refresh tokens only for
  accounts copied in the same run, so a re-run never revives a logged-out session or a deleted account.
- Emails are unique regardless of case: `auth_ep_register` and `rbac_create_super_admin` check `lower(email)` under
  an advisory lock, and the base users migration adds a unique `lower(email)` index (a plain index plus a warning
  where case-variant duplicates already exist; UPGRADE-17 shows how to find and merge them).

## [16.2.2] - 2026-12-11

### Security
- Auth / tenancy: a verified token now selects the request's tenant (and so its tenant database) only when this API
  vouches for it. A valid signature proves who issued a token, not that this API ever checked that the holder belongs
  to the tenant the token names. New `TenantClaimPolicy` removes the tenant claims from the verified claims in two
  cases:
  - the token's `platform_code` names another platform than this server's platform code (rule 1, every verifier and
    auth middleware);
  - the token was accepted through another issuer's JWKS, for example an identity token of the central auth service
    (rule 2: `HybridApiTokenJwtHandler`, `TrustedIssuerVerifier` jwks entries, `MultiAuthJwtValidator` /
    `MultiAuthJwtAdapter` for every token that this API's own signing key does not verify, `CentralizedAuth::validateJWT()`
    in `AuthService.php`). `MultiAuthJwtValidator` keeps a tenant only when this API's own local signing key verifies
    the token; an issuer STRING equal to this API's `JWT_ISSUER` is not enough (otherwise setting `JWT_ISSUER` to the
    auth service's issuer would let every auth-service token keep its tenant).

  "Tenant claims" are every claim `TenantResolver` can read: every `tenant_*` claim (`tenant_id`, `tenant_uuid`,
  `tenant_slug`, `tenant_db`, ...) and the aliases `tid`, `tuid`, `tdb`, `tslug`. Every other claim is kept: the
  identity, e-mail and non-tenant role claims (`role_id`, `roles`, ...) stay as they were; the token stays valid, it
  just carries no tenant. `GatewayTenantMiddleware` sets no tenant from it and the tenant guards
  (`RequireTenantMiddleware`, `RequireApiTokenMiddleware`, `TenantUrlMatchMiddleware`) refuse it. Whether the request
  then runs against the main database depends on what ELSE can select a tenant: see the `TenantResolver` upgrade note
  below. Applied in `JwtAuthMiddleware`,
  `AccessTokenMiddleware`, `ValidateJwtMiddleware`, `RefreshTokenMiddleware` (through `TrustedIssuerVerifier`) and the
  verifiers above.
- Auth: `POST {prefix}/provision-tenant` no longer falls back to the auth service's `access_token` when it cannot sign
  this API's token (no signing key, signing failure). That identity token carries no tenant on this API any more, so
  the client got a session that silently ran outside the tenant it had just created. It now answers
  `500 api_token_unavailable` (the tenant is provisioned; a retry is idempotent). The token it mints now carries
  `platform_code` (it was missing).
- Auth: accept-invite (`InvitationCompletionService::complete()`, legacy tenancy flow, the default) no longer falls
  back to the auth service's `access_token` when it cannot sign this API's token. It throws
  `InvitationException` `api_token_unavailable` (HTTP 500) instead, BEFORE the invitation is marked accepted, so the
  invitee can retry once signing works. A retry calls your `membership_writer` again, so it must be idempotent
  (an upsert, not a plain INSERT). The token it mints now carries
  `platform_code` (it was missing). The generated `config/invitations.php` template now reads the signing key and
  issuer from this API's signing identity (`Env`, so `.env` values count, not `getenv()`), and the platform code from
  the configured one (`auth.platform.code` over `PLATFORM_CODE`, trimmed).
- Auth: `TokenExchangeService::validateAndExchangeApiToken()` and the legacy `validateAndExchange()` copied
  `tenant_id` (and the other tenant claims) from the JWKS-verified auth token into a token signed with THIS API's
  key, with no membership check. They now drop the tenant claims first (`TenantClaimPolicy::forForeignIssuer()`), so
  the token they return carries no tenant. `validateAndExchangeApiToken()` is **deprecated**: validate with
  `validateIdentityToken()`, check membership in your own data, then mint with `exchangeApiToken()` (or use the
  exchange route).
- Auth: the configured platform code is normalised (surrounding whitespace removed) once, where it is loaded
  (`ExternalAuthConfig`, `Application::run`), so the tokens this API mints carry exactly the string they are later
  compared with. `ExchangeRoute` always mints with this platform's code.
- Tenancy: `TenantQueryBuilder` (shared-database strategy) dropped the `tenant_id` filter once `where()` or `find()`
  added a condition, so one tenant could read, update and delete another tenant's rows. The tenant condition is now
  added to every query and caller conditions are grouped in parentheses. Operators are limited to `=`, `!=`, `<>`,
  `<`, `<=`, `>`, `>=`, `LIKE`, `NOT LIKE`, `ILIKE`, `NOT ILIKE`; column names, `select()` items and `orderBy()` must
  be plain identifiers (expressions are rejected). `insert()`/`update()` always write the current tenant, `insert()`
  without a tenant context throws, and an empty tenant id fails closed. Reported by GitHub user kta1kri.
- Tenancy: `TenantQueryBuilder` is **deprecated** and will be removed in 17.0. Use tenant-scoped SQL functions called
  through `Database::fn()` (see the auth template READMEs).
- Subscriptions: the Razorpay webhook (`POST /subscription/webhook/razorpay`) no longer activates a subscription for
  any captured payment that carries a subscriber's e-mail. Before, any signature-valid `payment.captured` (any amount,
  any currency, any payment link of the same Razorpay account) activated the hard-coded `annual` plan for the
  subscription whose `owner_email` matched the payer e-mail, and refunds kept access.
  Now a payment grants access ONLY when its `order_id` names an order the server recorded when it created it (new
  table `subscription_orders`). Tenant, plan, price, currency and duration all come from that record; payment notes,
  checkout options and the payer e-mail are never read. The payment must be captured, in the order's currency, for
  the order's exact amount; one order buys one period (a second payment on a paid order grants nothing).
  `payment.captured` and `order.paid` are both handled, in either order. A payment with no server order record (an
  invoice, another product, a payment link) is ignored and logged, not quarantined.
  `refund.processed` / `payment.dispute.lost` now take away only the unused part of the period the reversed payment
  bought (later renewals stacked after it move back by the same amount); the subscription becomes
  `refunded`/`chargeback` only when no paid time is left. Partial refunds are recorded and leave access unchanged
  (refunds adding up to the full amount count as full). Reversals of payments that are not ours are ignored.
  Our own payments that cannot be applied automatically (amount/currency mismatch, duplicate payment on a paid order,
  a reversal of a payment recorded before this release) go to `WebhookQuarantine`.
  A payment with no status is treated as not captured (fail closed). A lost dispute is always a FULL reversal of the
  payment, also after an earlier partial refund.
  A refund or lost dispute that arrives BEFORE its capture was applied marks the payment's order reversed (new column
  `subscription_orders.reversed_payment_id`); the late `payment.captured` / `order.paid` is then refused
  (`order_reversed`) and quarantined, so a retried capture can never grant a period for money already returned.
  When a payment restarts a subscription from now (for example a suspended tenant that still had paid time), the
  earlier paid orders' periods are ended at that moment, so a later refund of an earlier payment no longer takes
  time from the new payment. Admin activation (`sub_activate`) follows the same rule when it restarts a subscription.
  A payment that is not for a recorded order but carries subscription-looking checkout notes (`tenant_id`,
  `plan_code`, or this platform's `platform_code`) raises an ALERT log for a human (typically an app whose checkout
  still creates orders without `SubscriptionCheckout`). Invoice collection payments (notes with `invoice_ref`) and
  payments whose notes name another platform never alert. The notes are used only to decide whether to alert;
  nothing is granted from them.
- Subscriptions: `sub_activate` (admin activation) records the plan's currency instead of the literal `INR`, and a
  payer e-mail only fills an empty `owner_email`, it no longer replaces it. `sub_find_by_email` is deprecated: the
  framework no longer uses it; never use it to decide who paid.

### Added
- `SubscriptionCheckout::createOrder($tenantId, $planCode)`: creates the gateway order at the plan's price through
  the injected `PaymentProvider` and records it server-side (`sub_record_order`). Opt-in route
  `POST {prefix}/order` (`'checkout' => true` in `SubscriptionRoutes::register`, needs `payment_provider`): body
  `{"plan_code": "..."}`, tenant from the JWT, returns `order_id`, `amount_cents`, `currency`, `key_id` for the hosted
  checkout. It is exempt from `SubscriptionMiddleware` in `block` mode so an expired tenant can renew.

### Upgrade notes (tenant claims in tokens)
- **What is dropped.** Tenant claims of a token that names another platform, and of every token accepted through
  another issuer's JWKS. The identity of those tokens is kept; only the tenant is ignored.
- **Who breaks.** Apps that routed business calls with the auth service's token (the identity token from sign-in)
  because it carried a `tenant_id`. Those calls now run without a tenant: tenant-scoped routes answer
  `tenant_context_required` (or read whatever database something else selects when nothing guards them, see
  `TenantResolver` below). **Fix:** exchange the identity
  token for this API's token (`POST {prefix}/exchange`, or the token returned by `provision-tenant` /
  `select-tenant`) and send that token on business calls. Apps that already use the exchange-minted API token are
  not affected.
- **Missing claim, unconfigured code: fail open.** A token with no (or an empty) `platform_code` claim keeps its
  tenant under rule 1, and so does every token when this server has no platform code. Reason: tokens minted before
  the claim existed, and local signers that never stamp it, must keep working; external-auth platforms cannot boot
  without a platform code anyway. Rule 2 still applies to such tokens. A `platform_code` claim that is present but not
  a non-empty string never matches.
- **Platform code precedence.** `auth.platform.code` in the auth config wins over the `PLATFORM_CODE` environment
  variable, everywhere (boot check, policy, exchange, provisioning, subscriptions). A value with surrounding
  whitespace is trimmed and logged as a warning at boot: remove the whitespace from your configuration.
- **Custom verifiers.** A `JwtHandlerInterface` / verifier of your own must call `TenantClaimPolicy::forPlatform()` on
  the claims of tokens it signs itself and `TenantClaimPolicy::forForeignIssuer()` on the claims of tokens it accepts
  through another issuer's keys. The framework's middlewares apply rule 1 again on whatever a verifier returns, but
  only the verifier knows which key accepted a token. `TenantClaimPolicy::isTenantClaim()` tells which claims count.
- **New log line.** `TenantClaimPolicy: tenant claims ignored (<reason>); the token carries no tenant on this API.`
  `platform_mismatch` is a WARNING (a token of another platform reached this API: investigate). `foreign_issuer` is
  DEBUG only: it is the normal case for every identity token of the auth service.
- **provision-tenant** needs a working API token signing key (`JWT_PRIVATE_KEY_PATH` / `JWT_ISSUER`, or the auth
  config's signing overrides); without one it now answers `500 api_token_unavailable` instead of returning the
  identity token.
- **accept-invite** (generated `PostAcceptInvitationRoute` + `config/invitations.php`, legacy tenancy flow with
  `'card' => true`, the default) needs the same working signing key; without one it now answers
  `500 api_token_unavailable` instead of returning the identity token, and the invitation stays pending. In an app
  generated before this release, edit `config/invitations.php`: replace the `getenv('JWT_PRIVATE_KEY_PATH')`,
  `getenv('JWT_PRIVATE_KEY_PASSPHRASE')` and `getenv('JWT_ISSUER')` values with
  `\StoneScriptPHP\Auth\LocalSigningIdentity::current()->privateKeyPath` / `->privateKeyPassphrase` / `->issuer`
  (`getenv()` does not see `.env` values, so `.env`-configured apps never minted a token and silently fell back), and
  `platform_code` with `\StoneScriptPHP\Auth\TenantClaimPolicy::platformCode()`. The other settings there
  (`PORTAL_BASE_URL`, `APP_NAME`, `AUTH_SERVICE_URL`, `AUTH_ISSUER`, `EXTERNAL_AUTH_CLIENT_SECRET`) have the same
  `getenv()` problem: read them through `\StoneScriptPHP\Env::get_instance()` too (the regenerated template shows
  how). Make `membership_writer` idempotent, since a retried accept calls it again. Map the new
  `api_token_unavailable` code in your route if it lists codes explicitly.
- **TenantResolver falls through to the `X-Tenant-ID` header.** `TenantResolver`'s default strategies are
  `['jwt', 'header', 'subdomain']` (also in the email-password / mobile-otp auth templates and the `TenantMiddleware`
  example). Once a token's tenant is removed, the `jwt` strategy finds nothing and the resolver takes the
  CLIENT-CHOSEN `X-Tenant-ID` / `X-Tenant-UUID` / `X-Tenant-Slug` header instead. A stripped token therefore does NOT
  always reach the main database. **Remove `'header'` (and `'subdomain'`) from the strategies unless a membership
  check of the resolved tenant follows.**
- **Non-tenant role claims are kept.** `role_id`, `roles` and other claims that are not tenant claims stay in a
  stripped token. Do not authorise tenant-scoped actions from those claims without a tenant from a token this API
  signed.
- **`TokenExchangeService::validateAndExchangeApiToken()` / `validateAndExchange()`** now return a token without
  tenant claims (see Security). Callers that relied on the copied `tenant_id` must check membership and mint with
  `exchangeApiToken()` instead.
- **Breaking: `TenantQueryBuilder` operator and identifier limits.** `where()` accepts only `=`, `!=`, `<>`, `<`,
  `<=`, `>`, `>=`, `LIKE`, `NOT LIKE`, `ILIKE`, `NOT ILIKE` (anything else, e.g. `IN`, `IS NULL`, `BETWEEN`, now
  throws), and column names, `select()` items and `orderBy()` must be plain identifiers (expressions throw).
  `insert()` without a tenant context throws. Move such queries to tenant-scoped SQL functions.

### Upgrade notes (apps using the Razorpay subscription webhook)
- **Activation now requires the server-side order record.** After upgrading, a payment whose order was not created
  through `SubscriptionCheckout` (or `POST {prefix}/order`) never activates anything. Change your purchase flow to
  create the order through one of them, with the tenant from the authenticated session, and open the checkout with
  the returned `order_id`. Orders created before the upgrade are not in the ledger: activate those payments by hand
  (admin activation) if any are still pending.
- Deploy the new table `sub_013_subscription_orders.pgsql` and the functions `sub_record_order`,
  `sub_apply_order_payment`, `sub_reverse_order_payment` and the updated `sub_activate` (see
  `SubscriptionRoutes::getSchemaFiles()`). All new functions are plpgsql, so the gateway's functions-before-tables
  order is safe; nothing existing is altered or dropped. **Every app that uses `sub_activate` (admin activation)
  must deploy `sub_013_subscription_orders.pgsql` too, even without the webhook:** the updated `sub_activate` reads
  that table when it restarts a subscription.
- Subscribe the webhook to `payment.captured` and/or `order.paid`, plus `refund.processed`, `payment.dispute.lost`
  (and optionally `payment.dispute.created`, which only alerts).
- Refunds/disputes of payments recorded before the upgrade have no period ledger: they are quarantined for a human
  instead of changing access.
- `sub_reverse_order_payment` takes a fifth argument, the payment's order id (`payment.order_id`); the route passes
  it. Webhook ALERT logs now also cover reversals before capture and payments with subscription-looking notes that
  are not ours: route them to whoever handles payment support.
- `WebhookQuarantine` now persists in direct/pgandroid DB modes too (it needed a gateway client before).

## [16.2.1]

PATCH. `composer.lock` is tracked again for reproducible installs and CI (it had been untracked and gitignored since
16.1.2). A release check was added (`CONTRIBUTING.md` release checklist and `tests/Unit/RepoHygieneTest.php`).
No runtime code changes.

## [16.2.0]

MINOR. New tenant deprovisioning sequence and an erase-after date on the audit trail (see
`docs/guides/TENANT-DEPROVISIONING.md`).

UPGRADE ORDER for an app that calls `AuditTrail::delete()`: `AuditTrail::delete()` now always passes 13 arguments, so
run `php stone generate audit-trail --update`, deploy the functions (the gateway replaces the 11-argument
`framework_audit_delete` with the 13-argument one) and run the migration on the main database AND on every tenant
database that holds an audit table, BEFORE or together with the new package. An app that never calls
`AuditTrail::delete()` is unaffected. Rolling the package back after the functions were deployed breaks deletes.

### Added
- `TenantDeprovisioningSequence`: `TenantProvisioningSequence` run backwards. Journaled per (tenant, request), resumable,
  idempotent; memberships, tenant data (hook `unseed_tenant`) and business rows (hook `archive_business_rows`) are
  archived through the audit trail, and the tenant database is removed through the gateway database remove API
  (gateway 4.15+) with a dump kept. Refuses a tenant with other active members.
- Adapters `GatewayTenantDatabaseRemover`, `AuditTrailRowArchiver`, `DatabaseDeprovisionJournal`; `DatabaseMainTenantStore`
  gained `listMembershipIds()` and `listActiveMemberIdentities()`.
- `php stone generate tenancy` also writes `framework_deprovision_journal` and the `framework_deprovision_*` /
  `tenancy_list_membership_ids` functions.
- Audit trail: `framework_audit_records.erase_after`, `AuditTrail::delete()` takes `$removalGroup` and `$eraseAfter`, new
  SQL function `framework_audit_erase_expired`, and a forward-only idempotent migration written by
  `php stone generate audit-trail` (it replaces the 11-argument `framework_audit_delete`).

### Changed
- `TenantProvisioningSequence` refuses a tenant that is `deprovisioning` / `deprovisioned` (a replayed signup request can
  no longer bring a removed tenant back).
- `TenantDatabaseRemover::remove()` takes the tenant row's recorded database name; a name that is not the derived one
  stops the removal, and only the gateway's own `not_found` counts as "already removed".
- `php stone tenant:delete` is retired: it called methods that no longer exist; it now refuses with exit 2 and changes nothing.

## [16.1.2]

PATCH. Repository layout, docs and test-suite only. No behaviour change and nothing to do in an app.

### Changed
- Docs moved: upgrade guides to `docs/upgrading/`, feature guides to `docs/guides/`, design documents (`HLD.md`,
  `TESTABILITY-SPEC.md`, `GENERATE-API-CLIENT-SPEC.md`) to `docs/design/`, the logo to `docs/assets/`; new index
  `docs/README.md`. Every reference was updated, including the paths named in the PHP-version boot errors
  (`docs/upgrading/UPGRADING-14.0.md`, `docs/guides/DISTRO-PATCHED-PHP.md`). `SPEC.md` stays at the root.
- PHPStan configs (`phpstan.neon`, `phpstan-baseline.neon`, `phpstan-binding.neon`) moved to `tools/phpstan/`; new
  `composer analyse`, `analyse:framework` and `analyse:binding` scripts. `rules.neon` stays at the root: apps include it
  by path.
- `composer.lock` is no longer tracked (a library does not commit its lockfile); the internal `project-info.yaml` is
  removed. `HLD.md` and `SPEC.md` now say which release they were last reviewed against.

### Added
- `CONTRIBUTING.md`, `SECURITY.md`, `CODE_OF_CONDUCT.md` and GitHub issue / pull request templates.
- The new StoneScript logo at the top of the README (`docs/assets/logo.svg`).

### Fixed
- The real-gateway E2E suite (`tests/E2E`) failed 81 of 84 tests: it predated the deploy token (14.3.0) and gateway
  4.10 token scopes and error fields. It now issues a deploy token on the first `gateway-register-main` run, gets a
  runtime token from `gateway-provision-token`, expects SQLSTATE `P0001` for `RAISE` failures and the gateway's
  `correlation_id`, and calls `/admin/database/create` and `/v2/migrate` with the deploy token (a runtime token gets
  403). Verified against a real PostgreSQL 15 and gateway: 84 tests, 7013 assertions, none skipped.

## [16.1.1]

PATCH. Run `php stone generate audit-trail --update`, commit, then migrate main and every tenant database.

### Changed
- The audit trail no longer stores secrets. Password hashes, tokens (access, refresh, id, reset, device), OAuth client
  secrets, authorization codes, PKCE verifiers, API keys and TOTP secrets are written as `"[blanked]"` in deleted-row
  copies and in update old/new pairs (default name patterns + the platform's `framework_audit_secret_overrides()`);
  every other value is kept. `restore()` puts a blanked column back as NULL (or its default) and returns it in the new
  `AuditRemoval::$blankedColumns`; a blanked `NOT NULL` column without a default refuses the restore.
- `framework_audit_restore` returns two more columns, `o_blanked` and `o_skipped` (the gateway redeploys the function on
  the changed signature). A row whose primary key is itself a secret (token hash) is skipped on restore
  (`AuditRemoval::$skippedRows`); `row_pk` / `row_pks` blank such keys too. Numbers and booleans are never blanked.

### Added
- SQL functions `framework_audit_is_secret`, `framework_audit_blank_row`, and the platform-owned
  `framework_audit_secret_overrides` (created once, never refreshed). See `docs/guides/AUDIT-TRAIL.md`.

## [16.1.0]

MINOR, additive. See `docs/upgrading/UPGRADING-16.1.md` and `docs/guides/AUDIT-TRAIL.md`.

### Added
- Framework audit trail: one generic, append-only `framework_audit_records` table per database (main and every tenant
  database), kept forever, monthly partitions created on demand in the schema `framework_audit_partitions`.
  `create` / `retrieve` / `update` store keys and changed columns only; `delete` stores the entire row as JSON.
  Scaffold it with `php stone generate audit-trail [--no-tenant]` (no migration needed).
- `StoneScriptPHP\AuditTrail\AuditTrail`: `created()`, `updated()` (changed columns only), `retrieved()` (one record per
  table per request), buffered and written in one gateway call after the response; `delete()` (THE way to delete: moves
  the row and every row referencing it into the audit trail in one transaction, fail-closed on cycles, tables without a
  primary key, `ON DELETE SET NULL` children and a row bound) and `restore()` (refuses on any conflict);
  `query()` and the `GET {prefix}/records` endpoint (`AuditTrailRoutes::register()`), readable ONLY by the tenant's owner
  (hardcoded; `AuditOwnerVerifier`, default `TenancyAuditOwnerVerifier`), every read itself audited.
- SQL functions `framework_audit_append`, `framework_audit_delete`, `framework_audit_restore`, `framework_audit_query`,
  `framework_audit_ensure_partition`, `framework_audit_pk_columns` and (main) `framework_audit_is_tenant_owner`.
- `RequestLogger::requestId()`: one id per request, shared by the `request_logs` row and every audit record.
- `php stone generate audit-trail --update` refreshes the framework-owned audit-trail function files (never the table,
  never a file the project edited).

### Changed
- The `request_logs.request_id` taken from an `X-Request-Id` header is used only when it is 1..128 printable ASCII
  characters; anything else gets a generated UUID (it was stored verbatim).

## [16.0.1]

### Fixed
- `DatabaseMainTenantStore`'s default caller now always reaches the platform MAIN database (new `MainDbScope`, the counterpart of
  `TenantDbScope`): it clears the gateway's tenant routing for the call and restores it afterwards, also on an exception. Before,
  `TenantStaffInvite` run from a request routed to a tenant database (an invitation accepted in the inviting tenant's context) wrote
  `tenancy_create_membership` into that tenant database, and the accept failed with `invite_membership_failed` after the authority
  membership and the tenant-DB role were already written. Platforms that wrapped the store themselves can drop the wrapper.

## [16.0.0]

MAJOR, rename-only. See `docs/upgrading/UPGRADING-16.0.md` for every old -> new name. No behaviour changes except one: the tenancy flag
is now `LEGACY_TENANCY` and its default is `true` (the legacy 14.x flow); `false` selects the new flow, so every check
that read the old flag is inverted. Also renamed: the platform credential variables (`PLATFORM_CLIENT_ID` /
`PLATFORM_CLIENT_SECRET`), the auth client class (`AuthTenancyClient`), the auth routes it calls (now under
`/api/internal/...`), the route and service methods and the invitation config key that carried the old flag name, the
generated main-database migration (`tenancy_core`), the migration error prefix (`tenancy:`), and the test classes.

## [15.0.0]

MAJOR. See `docs/upgrading/UPGRADING-15.0.md`. Tenancy: a platform, its tenants and their memberships have one source of
truth for ids, roles live only in the tenant database, and provisioning has one order that can be retried.
A platform that upgrades keeps the 14.x provisioning flow until it sets `LEGACY_TENANCY=false` (names in this section
are the 16.0.0 names).

### Added
- `php stone platform:register --name "<name>" --slug <slug>`: registers the platform with the auth service. The
  operator token is read only from `~/.stone/operator.env` (or `--operator-env=<file>`), or from the
  `STONE_OPERATOR_TOKEN` variable of that one command; never from the application `.env`; https only (http for
  localhost). The client credential is written to `PLATFORM_CLIENT_ID` / `PLATFORM_CLIENT_SECRET` in the runtime secrets
  file (default `<project>/.env`; never `EXTERNAL_AUTH_CLIENT_SECRET`, the legacy 14.x secret) before the `platform` row is
  updated, so an interrupted run can be repeated. Only `platform_id` and the slug are printed. Idempotent.
- `php stone platform:rotate-credential`: adds a `next` credential, written to `PLATFORM_CLIENT_ID_NEXT` / `PLATFORM_CLIENT_SECRET_NEXT`.
- Platform-wide privilege seed (`config/tenant-privileges.php`, stub written by `generate tenancy`) written into every tenant
  database at provisioning; provisioning fails when the owner role has no privileges. `tenant_seed_privileges` tenant function.
- `MembershipAuthority::setMembershipStatus()` (auth `PUT /memberships/{id}/status`; local equivalent keeps the
  last-active-owner rule). A re-invite of a suspended or removed member is refused with its status.
- Existing-tenant guard on provision-tenant in the new flow (same-name replay, 409, `allow_additional_tenant`); Google sign-up promotes the
  OAuth connection first and continues with the promoted token. `exchange` in the new flow uses the authority and the tenant database.
- `generate tenancy` parses `CREATE TABLE` names (not file names) and refuses to write a duplicate table; a forward-only
  `users_expand_identity` tenant migration for an existing `users` table.
- `php stone tenancy:seed-privileges [--tenant=<uuid>] [--dry-run]` (applies `config/tenant-privileges.php` to every provisioned
  tenant database, idempotent, per-tenant report) and `php stone tenancy:preflight` (mandatory before `LEGACY_TENANCY=false`: fails
  if a provisioned tenant has a role with users and zero privileges).
- `tenancy:preflight` also fails when an active membership has no active tenant user with a privileged role, and reports mirror
  drift (`tenancy_mirror_drift`); the external status mirror applies no local last-owner rule and never fails the call.
- accept-invite in the new flow falls back to the routed tenant when the invitation has none, and refuses an invitation without an
  inviter (422 `invite_missing_inviter`).
- accept-invite in the new flow adds the member through `TenantStaffInvite` with the invitation's role; an unknown role refuses
  the invite before anything is written (`invite_invalid_role`).
- `generate tenancy` exits 2 when it refused an existing table. The platform code for the boot check may come from
  `auth.platform.code` or `PLATFORM_CODE`. `tenant_user_upsert` works on a users table whose id is the identity.
- The promoted Google access token is verified with the JWKS validator; `oauth_state` is refused on a builtin platform.
- `TenantRoleResolver::strictAccess()` / `strictRolesFor()` / `strictPrivilegesFor()`: a store error throws (502), never "no role".
- `php stone generate tenancy [--builtin]`: main-database `platform` (one row), `tenants` core columns,
  `tenant_memberships` (no role column, tenant FK `ON DELETE NO ACTION`), the `tenancy_*` / `platform_*` functions
  and one forward-only, idempotent migration (data checks raise before any constraint is added); tenant-database
  `users`, `user_roles`, `user_role_privileges` and their functions. `--builtin` adds local `identities` and the
  idempotency ledger. Existing files are never overwritten.
- `tenant_provisioning_status` vocabulary: `provisioning`, `provisioned`, `provisioning_failed`,
  `deprovisioning`, `deprovisioned`. It changes only through provisioning and removal.
- `StoneScriptPHP\Tenancy\Provisioning\MembershipAuthority` with `ExternalMembershipAuthority` (auth tenancy endpoints,
  all HTTP in `AuthTenancyClient`) and `BuiltinMembershipAuthority` (local main database), chosen by `AUTH_MODE`
  (`external`/`hybrid` or `builtin`).
- `TenantProvisioningSequence`: auth tenant and owner membership first, then the main `tenants` row, the gateway
  database (its returned `database_name` must equal the reserved `tenant_db_name`), the owner `users` and
  `user_roles` rows, the main `tenant_memberships` row, then `provisioned`. A failure marks the tenant
  `provisioning_failed`; a retry with the same idempotency key resumes the same tenant. Platforms override only
  business columns and seed data, through the `after_tenant_row` and `seed_tenant` hooks.
- `TenantStaffInvite`: authority membership, then tenant-DB user and role, then the main membership row.
- `TenantRoleResolver` / `TenantRoleStore`: roles and privileges read from the tenant database. An unknown role
  grants nothing and there is no fallback role.
- With `LEGACY_TENANCY=false`, `GET {prefix}/memberships` and `POST {prefix}/select-tenant` use the authority's list and
  verify (auth), and select-tenant reads roles from the tenant database and mints a token carrying ALL the user's
  known roles (`roles[]`, no `role_id`). New: `TokenExchangeService::exchangeApiTokenWithRoles()`,
  `AuthenticatedUser::$roles` / `hasRole()`; `RequireRoleMiddleware` accepts any held role from `roles[]`.
- Platform slugs are at most 19 characters (enforced by `platform:register`, `generate tenancy` and the `platform` table).
- Env: `LEGACY_TENANCY` (default true), `PLATFORM_CLIENT_ID`, `PLATFORM_CLIENT_SECRET`, `PLATFORM_UUID`.

### Changed
- BREAKING: `PlatformCodeGuard` fails CLOSED. A server with no `PLATFORM_CODE` configured now refuses every token
  (403 `platform_not_configured`; `InvitationCompletionService` throws a config error) instead of admitting it with
  a warning, and a missing or blank `PLATFORM_CODE` with `AUTH_MODE=external|hybrid` is a hard boot error
  (`Application::run()` and `php stone env:check`). Set `PLATFORM_CODE` (== the registered slug == `DB_GATEWAY_PLATFORM`)
  before upgrading.
- `AuthenticatedUser::$roles` is filled only from a current-flow token (`token_type` `card`, no `role_id`); legacy tokens unchanged.
- The generated invitations config reads `PLATFORM_CODE` through `Env` (it used `getenv()`).
- Gateway database creation also reads a database name given as `database`.

### Removed
- BREAKING: calls to endpoints the auth service does not have: `ExternalAuthServiceClient::checkTenantSlug()` and
  `acceptInvite()`, `MembershipClient::updateMembership()` / `suspendMembership()` / `reactivateMembership()`,
  `TenantProvisioner::syncBusinessDetails()`, the `GET {prefix}/check-tenant-slug/{slug}` route
  (`CheckTenantSlugRoute`, the `check_slug` feature) and the `PUT {prefix}/memberships/{id}` route
  (`UpdateMembershipRoute`).

## [14.4.2]

### Fixed
- The built-in Google sign-in popup page no longer calls `window.close()` right after posting the result to the
  opener. The opener polls `popup.closed`, and a browser does not order that against the dispatch of the posted
  message, so a successful sign-in could be reported as "Login cancelled" (#10568). The opener closes the popup on
  receipt; the page now only closes itself as a 1.5 s fallback. Pair with `@progalaxyelabs/stonescriptphp-client-core`
  >= 4.5.2, which also waits a short grace after seeing the popup closed.

## [14.4.1]

### Fixed
- The built-in Google sign-in redirect sends `prompt=select_account` only. Google rejected the request when `approval_prompt` was also present ("Conflict params"); a test now checks the authorize URL.
- `stone deps:check` / `post-install` constraint matching follows Composer for a bare two-part version: `1.2` means exactly `1.2.0.0`, not the range `1.2.*` (use `1.2.*` for a range). A fourth version segment is now compared instead of being dropped, including for `>=`, `<` and `~`.

## [14.4.0]

See `docs/upgrading/UPGRADING-14.4.md`.

### Added
- `stone post-install`: the one framework-owned command an app's Composer hooks run. It verifies the installed framework against the shipped `framework-manifest.txt` (and the installed.json version) and refuses with a clear message if any file differs; refreshes the project's `stone`; stages vendor schema only from the app's `stone-packages.json` `schema_allowlist` (package + version constraint), noticing every package that ships SQL but is not listed; prunes its own staging directory only. Idempotent.
- `stone deps:check`: fails on an unapproved package, a known vulnerability (`composer audit`), an unreviewed autoload `files` package, an unapproved Composer plugin, or a foreign command in the post-install hooks. `--no-audit`, `--dev`, `--json`.
- Vendor schema staging reads a package's top-level `postgresql/main/<bucket>/` tree. The old `src/**/Schema/` layout remains as a temporary, warned fallback; a package with both uses `postgresql/` only.
- `scripts/build-framework-manifest.php` writes the release manifest (run as the last release step; a test fails if it is stale).

- `.gitattributes`: `tests/`, `integration-tests/`, `.github/` and local test output are left out of the GitHub archive. `docs/` is kept because the upgrade guides and the READMEs link to it.

### Changed
- `stone deps:check` is dispatched before the Composer autoloader is loaded, so no installed package's autoload `files` run while the packages are being vetted (the same as `stone post-install`). `composer audit` is run with `--no-plugins --no-scripts`.
- `deps:check` accepts `"allow-plugins": false` (the recommended value; it never prompts) and reports an empty `{}` map as a warning because an interactive Composer run asks about plugins.
- `deps:check` recognises the framework command by exact match (`@php vendor/progalaxyelabs/stonescriptphp/stone post-install`, `@php stone post-install`, or the `php` forms) rather than by substring, and applies it to every install-time hook: `pre-/post-install-cmd`, `pre-/post-update-cmd`, `pre-/post-autoload-dump`, `pre-/post-package-install|update|uninstall`, `pre-command-run` and `command`. Dev packages stay opt-in with `--dev`: a production install (`--no-dev`) does not contain them, and a development tree legitimately holds many unlisted test tools.
- Constraint matching follows Composer for pre-release versions (`2.0.0-beta` is below `2.0.0`; `^2.0` and `>=2.0` still include it). A review entry for `2.0.0` therefore no longer covers `2.0.0-beta`.
- `SubscriptionMiddleware` now FAILS CLOSED when the subscription lookup errors: reads and the write allow-list continue, other writes get HTTP 503 `SUBSCRIPTION_LOOKUP_UNAVAILABLE` (in `block` mode every non-exempt request does), the failure is logged with an ALERT tag and recorded in request logs. `lookup_failure => 'allow'` restores fail-open and is accepted only when `APP_ENV` is a development value.

## [14.3.0]

See `docs/upgrading/UPGRADING-14.3.md`. Requires gateway 4.10+ and gateway-client ^4.2.0. Upgrading from 14.1.x.

### Added
- Gateway requests carry the platform token: `DB_GATEWAY_PLATFORM_TOKEN` is passed to the gateway client for all calls (database transport, request log writer, audit recorder). No application code change beyond the version bump and the variable being present.
- `php stone env:check` warns when `DB_GATEWAY_PLATFORM_TOKEN` is missing in gateway mode.
- `gateway:register-main --issue-deploy-token=<file>` (and `--rotate-deploy-token`): the only command that issues a deploy token. Run it from the workstation; the token is written to a new mode-600 file (directory mode 700, no symlinks) and is never printed.

### Changed
- Deploy commands (`gateway:register-main`, `migrate-*`, `register-tenant`, listings) use a deploy-scope token from the process environment (`DB_GATEWAY_DEPLOY_TOKEN` or `DB_GATEWAY_DEPLOY_TOKEN_FILE`), never from `.env`. When it is missing the command stops with guidance; it never issues one.
- Deploy order and credentials: register (admin token) -> deploy token -> upload / create / migrate (deploy token). `--force` and `--allow-*` also send the admin token in `X-Gateway-Admin-Token`. `gateway:list-schemas` and `gateway:list-databases` send the deploy token.
- An existing token is never replaced implicitly. `gateway:provision-token --rotate` replaces a runtime token on request.
- `gateway:provision-token` issues runtime tokens only; `--quiet` prints only the token.
- The CLI sends no credentials on redirects (redirects are not followed).
- `TenantProvisioner` no longer mints a runtime token with the admin token when `DB_GATEWAY_PLATFORM_TOKEN` is missing; it raises a clear error. The application must not hold the admin token for this.
- Requires `progalaxyelabs/stonescriptdb-gateway-client` `^4.2.0`.

## [14.1.1]

### Fixed
- `composer.lock` pinned `progalaxyelabs/stonescriptdb-gateway-client` at 4.0.0 although `composer.json` has required `^4.0.1` since 14.0.1, so `composer install` failed ("lock file ... does not satisfy your constraint") and a checkout using the old vendor tree failed `EnvBrokenEnvFileTest` (3 tests): 4.0.0 emits a `curl_close()` `E_DEPRECATED` on PHP 8.5 into the otherwise-JSON boot output. Lock refreshed to 4.0.1 (and its platform floor to `>=8.5`, matching `composer.json`).
- Result: the full `Unit` suite is green in a clean `php:8.5.12-cli` container after `composer install` (1695 tests, 0 errors, 0 failures; 41 tests skip with explicit reasons — they need a live PostgreSQL/gateway or `tsc`, and belong to the E2E/integration runs).

## [14.1.0]

### Added
- Boot guard accepts **distro-patched PHP** safely (`docs/guides/DISTRO-PATCHED-PHP.md`): (a) installed package version (dpkg) >= a per-distro minimum-patched table (`PhpRuntimeFloor::DISTRO_PATCHED`; Ubuntu 26.04 `php8.5-common >= 8.5.4-0ubuntu1.5`), unknown distro/package = refuse; one log line says why it accepted. (b) `STONESCRIPT_DISTRO_PATCH_ACK="CVE-...,CVE-...;<pkg>=<version>"` operator attestation bound to the exact package version and all CVE ids, all SAPIs, logged loudly at every boot.

### Changed
- `composer.json` `php`: `>=8.5` (was `>=8.5.12`) so composer admits distro builds; the runtime guard remains the authority and the upstream floor (8.5.12) is unchanged.
- Refusal text says "not provably patched" instead of "is exposed" and points to the distro options.

## [14.0.1]

### Fixed
- `composer.json` now requires `progalaxyelabs/stonescriptdb-gateway-client` `^4.0.1` (4.0.0 still called `curl_close()` and raised `E_DEPRECATED` on PHP 8.5).
- Removed a stale `curl_close` ignore from `phpstan-baseline.neon`.
- `cli/helpers/gateway-common.php`: an unreachable gateway now prints a clear error to STDERR and exits 1 instead of reporting HTTP code 0 with an empty body (the job-poll loop opts out and keeps its transport-retry behaviour).

### Notes
- `Cache` still uses plain `unserialize()`: it legitimately stores arbitrary application values including objects, so `allowed_classes => false` would silently turn them into `__PHP_Incomplete_Class`. The Redis store is a trusted, server-side-only boundary; keep it unexposed and authenticated.

## [14.0.0]

**BREAKING (only the PHP floor): requires PHP `>=8.5.12`.** PHP 8.2, 8.3 and 8.4 are no longer supported. No other intentional API
or behaviour change. See `docs/upgrading/UPGRADING-14.0.md`. Verified on PHP 8.5.12 (`php:8.5.12-cli-bookworm`, digest-pinned): 1692 unit/feature
tests, 83 real-gateway E2E and 23 gateway-client E2E all green with `error_reporting=-1` and no `E_DEPRECATED`.

### Changed
- `composer.json` `php`: `>=8.5.12` (was `~8.2.35 || ~8.3.36 || ~8.4.27 || >=8.5.12`); `config.platform.php` 8.5.12.
- `PhpRuntimeFloor` enforces one floor (8.5.12); 8.2 - 8.4 are refused at boot with a pointer to the upgrade guide.

### Fixed (PHP 8.5 deprecations)
- Removed `curl_close()` (deprecated 8.5) from the auth client, ZeptoMail mailer, store-access middleware, tenant provisioner and `stone upgrade`.
- `cli/helpers/gateway-common.php`: `$http_response_header` (deprecated 8.5) -> `http_get_last_response_headers()`.
- Test-suite: removed `setAccessible()` calls; E2E fixture creates its `migrations/` directory (git does not track empty directories).
- Requires `progalaxyelabs/stonescriptdb-gateway-client` 4.0.1 (also drops `curl_close()`) to be fully deprecation-free; `^4.0` already allows it.

## [13.2.1]

Security release: the framework (and therefore every app built on it) refuses to install or boot on a PHP release that is
vulnerable to PHP2Shell. **No code changes are needed in an app on a patched PHP; an app on an unpatched PHP will now stop
instead of running.** See `docs/upgrading/UPGRADING-13.2.1.md`.

### Security

- **Minimum PHP is now the patched release of each supported line**: `~8.2.35 || ~8.3.36 || ~8.4.27 || >=8.5.12`
  (was `^8.2`). Earlier releases are exposed to the unauthenticated PHP remote code execution CVE-2026-109618 and
  CVE-2026-109619 ("PHP2Shell"), exploited in the wild. `composer install/update` refuses an older PHP.
- **Boot-time guard** (`StoneScriptPHP\Support\PhpRuntimeFloor`, loaded first by `autoload.files`). Composer's generated
  `platform_check.php` enforces only the lowest bound of the `php` constraint (here `>= 8.2.35`), so on its own it would let
  8.3.6 or 8.5.4 boot. The guard enforces the floor of each minor line on every start (php-fpm, `php stone`, workers):
  web requests get a generic JSON `503` (`service_unavailable`, `Retry-After`) with the version/CVE detail in the server error log
  only; the CLI prints the reason and exits 1. A distro build that backports the fix but keeps an old version number
  (for example Debian/Ubuntu `8.3.6`) is refused by design: use upstream (sury / ondrej) packages.
  CLI-only escape hatch for developer workstations and CI images, `STONESCRIPT_ALLOW_UNPATCHED_PHP=1`; it is ignored under every web SAPI.
- Development `config.platform.php` pin raised from 8.3.33 to 8.3.36.

## [13.2.0]

`request_logs` is now bounded: it has retention, a bounded write, and no probe noise. Safe by default, no opt-in.
**Platforms must (1) get the new SQL function into their main schema and (2) install the retention timer.**
(1) `composer update` stages `rl_purge_request_logs.pgsql` into `src/postgresql/vendor/`; activate it with
`php stone gateway:migrate-vendor-main`. A platform that only runs `gateway:migrate-main` must instead copy
`vendor/progalaxyelabs/stonescriptphp/src/RequestLogging/Schema/functions/rl_purge_request_logs.pgsql` into its own main
schema `functions/` directory. Without it `php stone request-logs:purge` exits 1. (2) Install the systemd timer from
`vendor/progalaxyelabs/stonescriptphp/contrib/systemd/` (steps are in the template headers; also see `docs/upgrading/UPGRADING-13.2.md` in the repository; the unit templates also ship in the package under `contrib/systemd/`).

### Added

- **Retention.** `rl_purge_request_logs(p_older_than_days, p_batch)` (framework main-schema function: batched
  `DELETE ... SKIP LOCKED`, refuses a window < 1 day, no DDL), `php stone request-logs:purge`
  (`--days` / `REQUEST_LOG_RETENTION_DAYS`, default 30; `--batch`, `--max-batches`, `--sleep-ms`), and systemd timer/service
  templates in `contrib/systemd/`. The `occurred_at` index is declared (additive).
- `docs/guides/REQUEST-LOGGING.md`: exactly which personal-data fields a row holds, retention, timeouts, probe skipping.

### Security

- **Secret-looking path segments are masked in `request_logs.path`, the referer path and every logged request path**
  (invitation, booking-cancel and reset tokens carried in URL paths). New `RequestLogging\PathScrubber`, applied inside
  `FailureText::path()` (used by RequestLogger, Logger, LoggingMiddleware, the request line). A segment becomes
  `{redacted}` when it is 20+ chars of `[A-Za-z0-9_-]`, not purely digits, not a UUID and not a readable kebab/snake word
  list; hex runs of 32+ chars are replaced wherever they sit. Short ids, numeric ids, UUIDs and route words are kept. Apps add
  patterns with `PathScrubber::addPattern('~/promo/[^/]+~')` or `request_logging.path_scrub_patterns`. Existing rows
  written before 13.2 still contain raw tokens: purge them (retention does this within the window) or delete them by hand.

### Changed

- **The request-log write can no longer pin a php-fpm worker.** It uses a 1 s connect / 2 s total timeout (was the gateway
  client defaults, 10 s / 30 s); configurable (`request_logging.connect_timeout_seconds`, `write_timeout_seconds`).
  After 3 consecutive failed writes the worker skips SUCCESS-row writes for 30 s (`failure_cooldown_seconds`); failure
  rows (status >= 400 / recorded error) are still attempted, one probe per 5 s, so a transient timeout never loses an
  error row. ONE summarized error line per minute per worker instead of one per request.
- **Probes are not logged.** Successful `HEAD` requests and successful requests to `request_logging.skip_paths`
  (default `/health`, `/healthz`; `REQUEST_LOG_SKIP_PATHS`) write no row. Failures, including failed probes, are always recorded.

## [13.1.0]

Server-side error tracking fix. Every API failure is now recorded in `request_logs` (class + safe message) and in the
file log at error level, and nothing that failed ships as HTTP 2xx. No opt-in. No schema change.

### Fixed

- **`request_logs.error_class` / `error_message` were NULL for every handler failure.** `Router::executeHandler()` caught
  the exception and logged it with `log_debug` (a no-op in production), so `RequestContext` (filled only by the global
  uncaught-exception handler) never saw it. The Router now records every exception it turns into an error response
  (`RequestContext::captureException`) and logs it at error level with a correlation id. `\Error` (TypeError, ...) is
  now caught inside the pipeline too, so that 500 passes back through the middleware (CORS headers, platform guards).
- **Unknown routes answered 500 behind platform guards that read the response object.** The router's 404/405/500
  responses set only the process status (`http_response_code`) and left `ApiResponse::$httpStatusCode` null.
  `Router::error404()` and every router-built error now carry their status on the object, and `MiddlewarePipeline`
  copies a process status >= 400 onto a response object that has none, so every layer sees the truth.
- **Failures shipped as HTTP 200.** New `Http\ResponseFinalizer` (applied to every response in `Router::dispatch()`,
  always on): an `error` body with no HTTP status becomes 500, a `not ok` body 400; a middleware that returns nothing is a
  recorded 500 (was an error body with no status). **Behaviour change:** this rule used to apply only under
  `PERSISTENCE_CONTRACT=enforced`; it now applies in every mode. A handler that deliberately returns an error body with an
  explicit 2xx status is untouched.
- **A route whose handler class is missing / does not implement `IRouteHandler` / returns a non-`ApiResponse`** is a
  server misconfiguration: 500 (logged and recorded), no longer a client-looking 404 or a bare error body.
- **"JWT signature invalid" noise.** `HybridApiTokenJwtHandler` now routes by the token's (unverified) `iss`: a token naming
  another issuer goes straight to the JWKS verifier instead of first failing against the local key and writing an error.
  Routine rejections are `warning` (bad signature/issuer/format) or `debug` (expired), not `error`; a token that fails every
  key is still rejected (401) and logged once.
- **Swallowed failures are visible.** New `RequestContext::noteHandled($source, $e)`: a request that recovered from a failure
  (the subscription fail-open lookup uses it) is recorded with `error_class` + `[handled:source] message` even though its status is 2xx.
  A 4xx/5xx for which nothing recorded a cause is written as `UnrecordedError` rather than NULL.
- **Router/Subscription/ExternalAuth `Registration complete` lines were INFO on every request**: now debug.

- **Review hardening (same release).** `request_logs` text columns are always valid UTF-8 (the 300-char cut is
  character-safe and invalid input bytes are repaired instead of voiding the message; PostgreSQL would otherwise reject
  the very row that records the failure); a non-empty message is never recorded as empty (`[message withheld]`). The
  scrubber now also removes long hex (32+) and base64url (40+) runs, vendor secret keys (`sk_live_`, `rzp_test_`, ...),
  Indian GSTIN and PAN, and path-only query strings; UUIDs, ISO dates and `correlation_id` are kept. No logged value can
  carry a newline (a token's `iss` could previously forge a log line), and `res_error()`, `log_request()`, the
  request-end line and `LoggingMiddleware` log the path without the query string; `request_logs.referer` loses its query
  string. A 4xx/5xx carrying only a handled-failure note keeps that class instead of `UnrecordedError`.
- **Every status-less error body now has an explicit status** (previously the process status was set but the object
  carried none): RequireAuth/RequireRole/RequireIssuer/ValidateJwt/AttributeAuth/Permission/Role/Auth/JwtAuth middleware
  (401/403), RateLimit (429), JsonBodyParser (415/400), Logout/Refresh CSRF (403), Refresh `refused()` (401, 503 when the
  verifier is unavailable), and the Google sign-in route template (500 / 401 / 500).

### Security / privacy

- `RequestContext` stores class + a scrubbed message (`RequestLogging\FailureText`): quoted literals, e-mails, phone-like
  numbers, JWT/bearer tokens, `key=value` pairs naming personal data, DB `Key (..)=(..)`/DETAIL tails are removed; 300
  chars max (was the raw message, 1000 chars).
- `Logger` redacts personal-data context keys (`email`, `phone`, `store_name`, `tenant_name`, `address`, ...) and masks
  e-mails/phones/tokens in message text. `TenantProvisioner` no longer logs the tenant slug.

## [13.0.0]

MAJOR release: database error messages are now identifier-only. Requires `progalaxyelabs/stonescriptdb-gateway-client`
`^4.0`. **Nothing changes for an application until it upgrades to 13.x / client 4.x.**

PostgreSQL error text (message, `DETAIL`, `HINT`, `CONTEXT`, custom `RAISE EXCEPTION` text and the values it echoes)
and query parameters no longer reach stdout, stderr, logs, exception messages, `previous` chains, `__toString()`,
`print_r` / `var_dump` / `var_export`, `(array)` casts or uncaught-exception output.

### Security

- **FIXED: `[public:code:status]` marker injection (also present in 12.x and older).** `DbErrorMapper` searched the WHOLE
  raw cause for the marker, DETAIL / HINT / CONTEXT included. A user could submit `[public:x:404] hi` as a field value;
  a constraint failure echoes it in `DETAIL: Failing row contains (...)`, and the mapper returned that text, plus the
  other columns of the row the user never supplied, to the API client with a status the attacker chose. The marker is
  now accepted only when nothing user-influenced can sit in front of it: a known SQLSTATE must be P0001; driver prefixes
  (`SQLSTATE[xxxxx]: `, `<Class>: <n> ERROR:  `, `ERROR:  `, `pg_query(): Query failed: `) are stripped ONLY at the very start
  (never a search for `ERROR:`, which a user value could contain); the primary line ends at the first newline, ` | ` or
  inline DETAIL/HINT/CONTEXT; the line must START with the marker, or with an exact literal prefix the platform registered
  with `DbErrorMapper::allowPublicPrefix('Failed to create order: ')` (no arbitrary prefix text; it throws for a prefix
  shorter than 8 characters, containing `%`, or whitespace-only, and a registered prefix must be used only by wrappers that
  ALWAYS wrap a `[public...]` message, never by a RAISE that interpolates after it); the text ends at the end
  of that line or at ` (SQLSTATE`. A user value that is marker-shaped and echoed anywhere else (`RAISE 'Phone % is already
  registered to %'`) therefore cannot become a public response. The pgandroid bridge form
  `SQLSTATE[P0001]: [public:gone:410] msg` is supported. The whole rule is one self-contained function,
  `DbErrorMapper::publicMarker()`, so it can be ported to older lines unchanged.
  **AUTHORING RULES: a RAISE must never start with an interpolated value (`RAISE '% is taken', v` is indistinguishable
  from a developer marker at runtime), and a `[public...]` RAISE must never interpolate at all.**
  A message-text marker is inherently spoofable; the long-term fix is a structured "public" signal from the gateway
  (task #10086), after which the marker can be retired.
  `Persistence\PublicRaiseLint` enforces both rules (plain, E'', dollar-quoted and `format()` / `||` forms of `RAISE` and
  `USING MESSAGE = ...`) and **runs by default in `php stone validate sqlintegrity`**, as an error.
  A file can opt out with `-- stonescript-lint: ignore-file`; `validate sqlintegrity` prints every opted-out file as a
  WARNING, and `--strict` fails on any opt-out outside the project's allow-list
  (`src/config/sqlintegrity.php`: `return ['lint_ignore_allowed' => ['tests/fixtures/*']];`, fnmatch patterns relative to the project root).
  **`[public:...]` text is published to the API client VERBATIM: never interpolate values into it (no `%`).**

- **Allow-list, not scrubbing.** Diagnostics are rebuilt from identifier-shaped fields only (SQLSTATE, schema, table,
  column, constraint, function, database, application error code, correlation id) by `Persistence\SafeDbContext`,
  which reads ONLY the PostgreSQL primary message line (never DETAIL/HINT/CONTEXT) and takes table/column/constraint
  only from PostgreSQL's own fixed phrasings. `LogSanitizer` is a last-resort backstop (it also masks international
  phone numbers), not the barrier.
- **Gateway mode:** `Database::fn()` chains a value-free `GatewayException` (client 4.0). The raw cause is not stored on
  the exception object; `GatewayException::getRawCauseForDebug()` is the only way to read it (debug only).
- **Direct / pgandroid transports:** `DbTransportException::fromDriverFailure()` never copies driver text into the
  message (a connection failure gets a fixed sentence plus SQLSTATE/reason; a query failure gets identifiers), does not
  chain the `PDOException`, and keeps the raw text off the object (`getRawCauseForDebug()`). pgandroid classifies by
  the bridge's error TYPE (`Db\EngineUnavailableException`, new) or its SQLSTATE; an untyped bridge Throwable with no
  SQLSTATE is still a connection failure (pinned contract), with no driver text in the message.
  `DbTransportException::__unserialize()` now restores `isConnectionFailure`.
- **Uncaught exceptions:** `ExceptionHandler::register()` sets `zend.exception_ignore_args=1`; `handleException()`
  cannot throw (a failure inside it falls back to a fixed, value-free line); a fatal "Uncaught ..." message is logged as
  a fixed string; `Logger::log_php_exception()` logs `LogSanitizer::describe()` and an argument-free trace.
- **Parameters:** `#[\SensitiveParameter]` on `Database::fn()/fnTyped()` and every transport's `callFunction()`.
- **CLI:** gateway response bodies go through an allow-list renderer (`gw_safe_body()`); per-database migration failures
  show identifiers plus the failing file/function; `pg_query()` E_WARNINGs (full PostgreSQL text) are suppressed at the
  user-SQL call sites (`Migrations`, `seed`, `create:admin`, `validate-schema-contract`) and every DB-touching CLI script
  installs `cli/helpers/cli-guard.php`, which turns any `pg_*` warning and any uncaught exception into a value-free
  line even when the framework bootstrap is not loaded.
- `PostgresRefreshTokenStore::ensureSchema()` decides "schema missing" from the SQLSTATE (42883 / 42P01 / 42703) or
  `DbErrorMapper::causeContains()`, no longer by regex on the exception message.

### Added

- **Application error code contract.** Signal business errors with `RAISE EXCEPTION '<code>'` or
  `'<code>: <free text>'`. The code is a token at the very start of the primary message
  (followed by `:` or end of line) or a bracketed tag (`[ER102]`, `[public:code:status]`).
  Exposed as `GatewayException::getAppErrorCode()` / `DbTransportException::getAppErrorCode()` and `code=<token>` in the
  message. Only the code is surfaced; free text is debug-only. Sentence-style RAISEs ("Insufficient stock ...") yield no
  code and must be migrated to codes.
- `Persistence\SafeDbContext`, `Db\EngineUnavailableException`, `DbErrorMapper::sqlStateOf()`, `cli/helpers/cli-guard.php`.

### Verified against a real gateway

`tests/E2E` drives client 4.0 and framework 13.0 through a REAL StoneScriptDB gateway 4.8.2 in front of a REAL
PostgreSQL 15 (`tests/E2E/run-e2e.sh`; `tests/E2E/gateway-stack.sh` brings the containers up). It covers unique / FK /
not-null / check / bad-uuid / bad-int / missing function / missing table failures, `RAISE EXCEPTION` code-shaped,
bracketed, sentence-shaped, value-interpolating, detail-only and smuggling shapes, uncaught child processes, and seed
and migration failures through the real CLI. Without the stack the suite SKIPS LOUDLY (STDERR banner); with
`STONESCRIPT_E2E_REQUIRE=1` a missing stack is a failure. Real-format findings fixed: migrations and seeders join the
error with ` - ` (not ` | `); the gateway's trailing `SCHEMA/TABLE/COLUMN` segments carry the table for PostgreSQL-raised
errors; the CLI now shows `sqlstate=`, `constraint=` and the failing migration file from a failed response body.

### UPGRADE from 12.x

1. `composer require progalaxyelabs/stonescriptphp:^13.0` (pulls client `^4.0`).
2. Replace message-text matching (`str_contains($e->getMessage(), 'duplicate key')`, `'not found'`, ...) with
   `getAppErrorCode()`, `getSqlState()`, `getConstraint()`, `DbErrorMapper::causeContains()` (in-process) or
   `getRawCauseForDebug()` (debug only, never log).
3. A code must be snake_case with at least one underscore (`not_found`, `user_cap`, `tenant_already_exists`), UPPER_SNAKE
   (`RATE_LIMITED`, `CODE_NOT_FOUND`) or two letters plus 3-4 digits (`PY050`), optionally followed by `:`. Single words
   (`locked`), dotted or dashed names, UUIDs and e-mails are never codes. Audit every `RAISE EXCEPTION` and every
   `str_contains($e->getMessage(), ...)` in your platform against that shape: each platform's migration list (your
   release checklist; the BUILD notes for this release carry the per-platform inventory) names the RAISEs that are
   sentences or non-conforming and must move to codes before you upgrade. Never `RAISE EXCEPTION '%', value`. If a wrapper puts text before a `[public:...]` marker, register that exact literal with
   `DbErrorMapper::allowPublicPrefix()`; run `php stone validate sqlintegrity` (it now lints the RAISE rules above).
   Change sentence-style `RAISE EXCEPTION 'Insufficient stock for %', x` to `RAISE EXCEPTION 'insufficient_stock: item %', x`
   and branch on the code. `DbErrorMapper` and `[public:code:status]` markers keep working unchanged.
4. CLI: a migration/seed failure now prints `error [table=.. column=..]`; run the statement in `psql` for the full text.
5. `GatewayException::getCause()` is deprecated (still returns raw text). `DbTransportException` no longer has the
   `PDOException` as `previous`; `LogSanitizer::describe()` no longer appends `[gateway cause: ...]`.
6. Gateway servers do not yet send structured `sqlstate` / `app_code` / `constraint` / `correlation_id`; until they do
   (tracked separately) the client parses the anchored primary line only, and generates a `client_ref=` id (not a
   gateway id) when none is sent.

## [12.2.0]

Minor release: the opt-in tenant URL guard now honours a route's declared access, and the CLI works on a new project
out of the box. No breaking change for a correctly configured application; the two behaviour changes below only
remove refusals/failures that were never intended.

### Changed

- **`tenant_url_match` / `TenantUrlMatchMiddleware` honours `access`.** A route declared `access => public` (or the legacy
  `is_public => true`) has no tenant claim to match and now passes the guard whether or not a token is attached, so a
  public flow under `/tenant/{tenantId}/` (for example an invitation preview/accept authorised by its own unguessable
  token) works with the guard enabled. A public route must authorise by its own credential and never treat the URL
  tenant id as identity. Every `authentication` / `authorization` route is enforced exactly as before and fails closed
  (`tenant_context_required` / `tenant_mismatch`, before the handler runs); route metadata without any access
  information is treated as non-public. Where `access` and a stale `is_public` disagree, `access` wins.
- **`StoreAccessMiddleware` honours `access` too.** With `store_access` enabled, a public tenant-path route (for example
  an invitation preview/accept) is no longer refused with 401; every other tenant-path route is still membership-checked
  and fails closed. Route metadata without access information is treated as non-public.
- **Gateway CLI commands read configuration through `Env`**, the way the application does. `.env` is loaded without
  `putenv`, so `gateway:*` commands (which read only `getenv()`) never saw values that lived in `.env`. They now accept the
  application's names: `DB_GATEWAY_PLATFORM` (platform), `DB_GATEWAY_SCHEMA_NAME` (main schema),
  `DB_GATEWAY_TENANT_SCHEMA_NAME` (tenant schema), `DB_GATEWAY_ADMIN_TOKEN`, `DB_GATEWAY_PLATFORM_TOKEN`. The legacy names
  (`PLATFORM_ID`, `MAIN_SCHEMA_NAME`, `TENANT_SCHEMA_NAME`, `ADMIN_TOKEN`) keep working. If a legacy name and its
  application-name counterpart are both set to DIFFERENT values, the command stops with exit 1 naming both keys (never
  the values); equal values, or only one set, resolve normally. `gateway:register-tenant` resolves the tenant schema as
  `--schema-name`, then `TENANT_SCHEMA_NAME` / `DB_GATEWAY_TENANT_SCHEMA_NAME`, then `SCHEMA_NAME`, never the main
  schema's name, and fails with exit 1 if none is set. Main and tenant schema names that resolve to the same value stop
  every gateway command with exit 1. Unknown `--options` (and a schema-name option the command ignores) are rejected with
  exit 2 instead of being silently dropped; `.env.example` now documents the `DB_GATEWAY_*` names. The same lookup serves `tenants:check-ids` (no `SCHEMA_NAME`
  fallback for the tenant schema) and `validate schema-contract` (`DATABASE_*`). The cross-DB-link opt-in
  (`GATEWAY_CROSS_DB_LINK_*`) is still read from the process environment only, never from `.env` or secret files.
- **`generate invitations`, `generate auth:*`** write SQL where the gateway commands read it,
  `src/postgresql/main/postgresql/{functions,migrations}`, instead of the flat `src/postgresql/functions` and
  `ROOT/migrations` that no gateway command packs. A project that already uses the flat layout keeps it. The audit,
  soft-delete, tenant-governance and data-export generators use the same detection, so a fresh project gets the nested layout.
  "Next steps" messages point at `gateway:migrate-main` (there is no `migrate up`).

### Security

- **Audit public handlers under a tenant URL.** With `tenant_url_match` (or `store_access`) enabled, public routes whose
  pattern contains `{tenantId}` are exempt from the tenant check. A public handler must authorise by its own credential
  (for example the invitation token) and must never treat the URL tenant id as identity. `Application::run()` logs a
  warning at boot (once per worker process) listing every such route when `tenant_url_match` or `store_access` is on, and
  `php stone env:check` lists them too; review each one when upgrading. Under `store_access` a public tenant-path route
  now runs anonymously against the main database: no membership check and no URL-tenant database.

### Fixed

- `php stone generate model` searches the nested main directory before the flat one, so a stale flat copy cannot
  shadow the deployed function in a mixed layout.
- `php stone generate auth:<provider>` always failed with "Invalid number of arguments" when run through `stone`; the provider
  token is now passed through.
- `php stone migrate` with no argument tried to load a removed script and printed a misleading "run composer install". It
  now prints help and exits 2 (as does an unknown subcommand; `migrate help` exits 0); `migrate register` is refused (exit 1) with a pointer to `gateway:register-main` / `gateway:migrate-main`.
- `stone` always exited 0. A command that fails now exits non-zero: `php stone test` returns PHPUnit's status, and a
  script that reports failure without exiting sets `$stoneExitCode`, which `stone` returns.
- Removed an internal narrative comment from `stone`.

## [12.1.0]

Minor release: new public API (mode-aware typed-auth wiring, `Env::resetForTesting()`, `gateway:migrate-vendor-main
--only`, `php stone env:check`) plus the fixes below. Platforms and the scaffold no longer need local plumbing for
auth wiring, required-setting checks or test resets.

### Added

- **`AuthMiddlewareRegistrar::forMode($mode, Env $env, array $options = [])`** builds the access-token middleware for
  the configured `AUTH_MODE` from the environment. external/hybrid trust BOTH the auth service (JWKS,
  `AUTH_SERVICE_URL`/`AUTH_ISSUER`) and this API (`JWT_ISSUER` + local public key, which `ExchangeRoute` signs with),
  keeping the strict purpose gate (an identity token cannot reach an authorization route and vice versa; a token
  claiming the auth issuer but signed by the local key is rejected). builtin uses `SingleTokenMiddleware`. Empty
  `AUTH_SERVICE_URL`, `AUTH_ISSUER`, `JWT_ISSUER`, a missing key, or `JWT_ISSUER == AUTH_ISSUER` throws at boot naming the
  variable. Relative key paths resolve against `ROOT_PATH` (and fail loudly if it is undefined), never the working directory.
  **One signing identity.** New `Auth\LocalSigningIdentity` is the single description of this API as a token issuer (issuer, signing key,
  passphrase, verifying public key). `Application::run()` sets it from the `ExternalAuthConfig` that `ExchangeRoute` signs with in
  external/hybrid mode (so `signing_issuer` / `signing_private_key_path` / `signing_private_key_passphrase` set as top-level `auth` keys or in `auth.features` apply, `features` winning if both are set) and from the
  environment otherwise. `RsaJwtHandler` (login, refresh, `JwtAuthMiddleware`), `HybridApiTokenJwtHandler` and the typed middleware all read it, so
  the signer and every verifier move together: an overridden signing key/issuer now works end to end (exchange -> protected route), tested with the
  real `ExchangeRoute`. Default config is unchanged (identity == environment). `RsaJwtHandler` / `HybridApiTokenJwtHandler` accept an optional
  identity argument; `Env::resetForTesting()` also clears the process identity. A log
  warning is written when an `AccessTokenMiddleware` is already in `middleware` (double wiring). `forMode()` reads the identity `Application::run()` established, so call it from `run()` (the `typed_auth` option does) or later; called before `run()` it captures the environment's identity. Opt in without writing
  any wiring with `Application::run(['typed_auth' => true, ...])`. Refresh-token routes still need
  `RefreshTokenMiddleware` + a store (`AuthMiddlewareRegistrar::create()`).
- **`Env::resetForTesting()`** (`@internal`): drop the singleton so a test suite that sets its own environment after
  composer's autoload already built it from a developer's `.env` need not reflect into a private.
- **`php stone gateway:migrate-vendor-main --only=<Feature>[,<Feature>]`** and **`--list`**: apply only the named staged
  vendor features (names from `--list`, e.g. `RefreshTokens`) instead of everything staged. Enabling the refresh-token
  store no longer also creates the Subscriptions tables, which turn tenants read-only (HTTP 423) when a subscription
  lapses. Without `--only` behaviour is unchanged (everything staged is applied). The command now rejects, with exit 1 and nothing applied,
  a bare `--only`, an empty `--only=`, the space form (`--only RefreshTokens`), positional arguments and unknown options, so a malformed
  selection can never fall back to "everything". Unselected features' earlier objects are
  not in the upload; the gateway never drops tables without an explicit `--allow-drop-table`. Staging now also writes
  `src/postgresql/vendor/manifest.json` (never uploaded). Refresh-token error messages and docs point at `--only=RefreshTokens`.
- **`php stone env:check`**: performs the same environment load as the running app and exits 1 with the reason when
  the app would refuse to boot for any reason that needs no application config (unreadable/unparseable `.env`, missing required gateway
  settings including `DB_GATEWAY_SCHEMA_NAME`, invalid `DB_MODE`). It uses the same function (`Support\BootCheck::environment()`) as
  `Application::run()`. Checks that depend on `Application::run()`'s config (tenant schema when tenancy is configured; `typed_auth` issuer/key)
  cannot be decided from the CLI, so they are printed as `WARN:` lines and do not change the exit code. File
  permissions are part of what it checks, so run it as the PHP-FPM user: `sudo -u <fpm-user> php stone env:check`.
- **Tenancy fails at boot.** If tenancy is declared in configuration (`require_api_token`, `store_access`, `tenant_url_match`, or a strategy
  implementing the new `Tenancy\DeclaresTenantRouting` and returning true; a custom no-op strategy does NOT count and keeps booting) in gateway mode without `DB_GATEWAY_TENANT_SCHEMA_NAME`, boot
  stops naming the variable instead of every tenant request failing at its first query. A tenant id that only appears in a
  token at request time (no declared tenancy) is answered by `GatewayTenantMiddleware` with a clear 500 naming the variable,
  before any database work. Boot cannot know about the latter, hence two checks.
- `Application::run()` refuses to serve when `DB_GATEWAY_SCHEMA_NAME` is empty in gateway mode (it cannot join Env's
  construction-time list: CLI tools that never touch the database construct Env without it). Together with the item below,
  empty `DB_GATEWAY_URL` / `DB_GATEWAY_PLATFORM` / `DB_GATEWAY_SCHEMA_NAME` can no longer boot, so a platform needs no check of
  its own in `public/index.php`.

- **Machine-readable refresh refusals.** `ApiResponse` has an optional `errorCode`, emitted as top-level `error_code` in the JSON body (absent
  when null, so every other response is unchanged). Every refusal of a refresh token by `RefreshRoute`, `BodyRefreshRoute` and
  `RefreshTokenMiddleware` is HTTP 401 with `"error_code": "invalid_grant"` (RFC 6749 section 5.2 style) and the same human `message` as before: missing,
  malformed, invalid, expired, revoked, replayed, wrong-type or unusable-payload tokens. `BodyRefreshRoute`'s 501 "Refresh token persistence is not
  configured." carries `"error_code": "refresh_store_not_configured"`: a hard configuration error, not a refused token.
  A missing refresh token is `"error_code": "invalid_request"` (RFC 6749). **A server that cannot VERIFY tokens is not a refusal:** if the verifying
  key is unreadable or invalid, or a trusted issuer's JWKS cannot be fetched (and nothing usable is cached), the refresh endpoints answer **503** with
  `"error_code": "token_verifier_unavailable"` and log the cause, never `invalid_grant`, so a key-mount or JWKS outage cannot sign every user out.
  New `Auth\TokenVerifierUnavailableException`, optional `Auth\StrictTokenVerifier` (`verifyTokenStrict()`), `TrustedIssuerVerifier::verifyStrict()` and
  `MultiAuthJwtValidator::validateJWTStrict()` expose the distinction; the existing `verify*()` methods keep returning "not verified" for every failure. A CSRF failure on the cookie
  route (403) is not a grant refusal and has no code. Clients should key on `error_code`, not on `message`. See `docs/guides/REFRESH-TOKENS.md`.

### Behaviour changes (read before upgrading)

- **Fail-closed environment checks in `Application::run()`.** Previously `bootstrap.php` swallowed Env construction errors
  and `run()` carried on with whatever instance existed. Now `run()` answers `500 env_configuration_invalid` (generic body;
  detail only in the server error log) when: `.env` exists but is unreadable or not valid dotenv syntax; a required
  setting is missing or empty (`DB_GATEWAY_URL`, `DB_GATEWAY_PLATFORM`, and in gateway mode `DB_GATEWAY_SCHEMA_NAME`); or
  `DB_MODE` is not one of gateway|direct|pgandroid.
  **Who is newly affected, honestly:** (a) a broken `.env` was already running on class defaults only (the real
  settings were ignored), so those apps were not working; (b) a gateway-mode app with no `DB_GATEWAY_*` that never
  touched the database used to serve its non-database routes and now returns 500 on every request; (c) a typo'd `DB_MODE`
  used to boot and fail at the first database call. All three are configurations the framework itself declared invalid; serving
  them was unsafe (default builtin auth, empty issuer) or silently degraded. It is treated as a fail-closed security fix, which
  is why it is not hidden behind a flag. To keep a no-database service running, set the three `DB_GATEWAY_*` values to placeholders or
  use `DB_MODE=direct`/`pgandroid`.
  A missing `.env` is still fine (env-only deployments). A `.env` that is a **directory** (typically a Docker bind-mount of a
  host file that did not exist) is treated as missing, with a warning in the error log.
  **Pre-flight before deploying:** `sudo -u <fpm-user> php stone env:check` (exit 0 = boots).
- `php stone env` / `php stone generate env` **never loses a setting**. On an existing `.env` it keeps the file
  byte-for-byte (comments, `export` lines, quoting, keys the Env schema does not know such as `GOOGLE_CLIENT_ID`) and only
  appends missing schema settings as comments. `--force` resets the schema's own settings to their defaults, keeps every other
  key, and first writes a backup `.env.bak.<timestamp>` created 0600 from the first byte (it holds the secrets: `php stone new` now
  git-ignores `.env.*`; keep `.env.*` out of images too). A symlinked `.env` is updated through the link. If the owner cannot be preserved
  (not root, file owned by someone else) or the group cannot be kept, it refuses and changes nothing. An invalid existing file is refused and left untouched.
  Parsing uses phpdotenv; writes are atomic (temp file + rename) and keep the file's mode (and owner when run as root). New files are
  created 0640. Values with `\`, `$`, quotes, `#` or newlines are now escaped so the file always re-parses to the same value.
  `php stone setup --quiet` also creates `.env` 0640 (it can contain secrets copied from the process environment).

### Fixed

- Unreadable/unparseable `.env`: previously `Env` published itself as the singleton, threw part-way through, and every later
  `Env::get_instance()` returned that defaults-only instance (`AUTH_MODE=builtin`, empty issuer, none of the real environment
  variables). It now throws `ConfigurationException` every time (the reason is mapped from the exception class; phpdotenv's own text,
  which quotes the offending line, is never forwarded), and `Env::bootFailure()` remembers validation failures for CLI tools that
  keep a loaded instance.
- **`php stone generate auth:google`** generated a route that required a `google-oauth.php` the generator never created and
  lived in `App\Routes` while the generator wrote to and printed `App\Routes\Auth`. The route is now in `App\Routes\Auth`, reads
  `GOOGLE_CLIENT_ID` through `Env::secret()` (`.env`, environment or `GOOGLE_CLIENT_ID_FILE`) and answers a clear 500 when unset.
  `auth:linkedin` / `auth:apple` have no template; they now stop before creating anything.
- **`auth.legacy_compat`** was dropped by `Application::buildAuthRouteOptions()`; the key is now forwarded (absent still defaults to true).
- **`php stone setup`** wrote an obsolete `.env` (`DATABASE_*`, `JWT_ISSUER=example.com`). It now derives the file from the Env schema
  through the same generator as `php stone env`, asks for the gateway settings, defaults `JWT_ISSUER` to the local API URL, reads an existing
  `.env` with phpdotenv, never overwrites an existing `.env`, and resolves the project root in vendor mode.
- `php stone env` wrote `;` comments, which phpdotenv rejects, and could not find `vendor/autoload.php` when the framework is installed as a
  dependency (it now resolves the project root from `ROOT_PATH` / the vendor layout).
- `cli/tenants-check-ids.php` called `setAccessible()` (deprecated in PHP 8.5, no-op since 8.1).
- The typed-auth boot error always rendered the 7.0.0 "old routing schema" guide. It now names the middleware actually missing and up to
  three routes it would leave unauthenticated.

### Tests

- New: `EnvBrokenEnvFileTest`, `GenerateEnvPreservationTest`, `RefreshErrorCodeTest`, `SetupCommandEnvTest`, `GenerateAuthGoogleRouteTest`, `GenerateEnvVendorModeTest`,
  `ApplicationLegacyCompatOptionTest`, `NoDeprecatedReflectionCallsTest`, `TypedAuthForModeRoundTripTest` (real `ExchangeRoute` + `RsaJwtHandler`
  tokens: wrong issuer, forged signature, expiry, refresh type, wrong purpose, local key claiming the auth issuer),
  `TypedAuthApplicationOptInTest`, `VendorSchemaOnlyTest`. `GoogleOAuthBuiltinTest` captures its expected deprecation instead of leaking it.

## [12.0.1]

### Fixed

- The `stone` CLI defined `CONFIG_PATH` as `src/App/Config/`, while the runtime (`src/bootstrap.php`), the skeleton and
  every platform keep config in `src/config/`. Any command that read `CONFIG_PATH` therefore looked in the wrong
  directory. Visible symptom: `php stone auth:check-origins` could report `ALLOWED_ORIGINS` empty (exit 1) while the
  running app had origins configured in `src/config/allowed-origins.php`. `stone` and the fallback definitions in
  `cli/generate-common.php`, `cli/generate-auth.php` and `cli/generate-invitations.php` now all use `src/config/`.
- Every `stone` command now loads `src/config/allowed-origins.php` exactly as the runtime does. If that file is not a
  plain `return [...]` of string literals (for example it merges `getenv()`), the CLI now prints the same warning the
  runtime already logs, and both fall back to the `ALLOWED_ORIGINS` environment variable. Convert the file to a literal
  list to silence it.

### Changed

- `composer.json` carries an explicit `version` field (without the `v` prefix), bumped in the same commit as each
  release tag.

## [12.0.0]

Major release. It bundles seven changes. Four of them change behaviour on every platform without a flag (the OAuth
opener lock, the tenant-id rule, the generated client's `setTenant` validation, and `405` instead of `404`), and each of
those has an availability failure mode if its pre-flight is skipped. Under SemVer that is a major version. The
persistence, hydration and refresh-token features are opt-in (defaults keep 11.0 behaviour). Nothing from 11.x was ever
adopted by a platform: go from 11.0.0 straight to 12.0.0.

### Breaking changes

Each item states what breaks, who is affected, and the BLOCKING pre-flight (do not deploy 12.0.0 until it passes).

1. **Builtin Google OAuth popup: the sign-in result is delivered only to allowed origins (was `postMessage(data, '*')`).**
   Before, any page that opened the initiate URL in a popup could receive the victim's access and refresh tokens. Now
   tokens go only to origins in `ALLOWED_ORIGINS` (or the `allowed_origins` route option; wildcards are ignored) plus the
   request's own origin (a same-origin deployment needs no configuration). The initiate route binds the OAuth state to the
   opener origin (from `Referer`) and refuses an unlisted opener with a clear configuration-error page; the callback never
   puts tokens in a page that has nowhere safe to send them and shows a visible message instead. `GoogleOAuthRoutes::register`
   logs an error at boot when no origin is configured.
   **Affected:** every platform whose sign-in page is on a different origin than the API (an Angular app on its own host).
   **BLOCKING pre-flight:** `php stone auth:check-origins` (lists the configured origins, exits 1 if empty) and confirm
   every sign-in page origin is listed. Without it, sign-in silently stops working for that site. Client libraries should
   time out the popup with an honest message; the server side can no longer signal a blocked opener.
2. **Tenant-id rule enforced before provisioning (`TenantIdRule`), no opt-out.** Lower-case letters/digits in groups
   separated by single hyphens (canonical UUIDs pass); `_`, upper case, spaces, edge/double hyphens and a trailing newline
   are rejected, and `{platform}_{schema}_{id}` must fit 63 bytes. It stays mandatory: ids that sanitise onto one database
   name would merge tenants.
   **Affected:** platforms with stored tenant ids that fail the rule, or an id generator that can emit one.
   **BLOCKING pre-flight, both parts:**
   `psql -At -c "select tenant_id from tenants" | php stone tenants:check-ids --platform=<code> --schema=<tenant schema>`
   (stored ids; exits 1 on any refused id or collision group) AND
   `php stone tenants:check-ids --platform=<code> --schema=<tenant schema> --sample-generator[=N] [--generator-class=<FQCN>]`
   (generates N ids with the platform's real `ProvisionTenantRoute::generateUuid()` and validates them plus the 63-byte
   database name; exits 1 if the generator can emit a refused id). A tenant whose stored id fails can no longer be
   PROVISIONED; already provisioned tenants are unaffected. Platforms overriding `createDatabase()` should delete the override.
3. **`TenantProvisioner` acts on the gateway's create-database error code (gateway 4.7.0 contract).** 409
   `database_already_exists` = success; 409 `database_exists_legacy` / a plain 409 from an older gateway = success with a
   warning; 422/409 `database_name_collision`, any unknown 409 code, and 500 `database_incomplete_unmarked` = failure
   (fail closed). Requires gateway >= 4.7.0 to get identity verification.
   **BLOCKING pre-flight:** `curl -s <gateway>/health` reports version >= 4.7.0.
4. **Refresh-token subject is tenant-qualified; `identity_id` is never fabricated.** `LoginUser::toArray()` no longer
   emits `identity_id` unless a real global identity exists (it used to fall back to `user_id`). The stored session subject
   is `identity_id` when real, otherwise `{tenant_id}#{user_id}`; the same builder (`RefreshTokenIssuer::subjectOf()`) is
   used when issuing and by every revoke path (`revokeAllForUser`, `revokeAllForClaims`, `LogoutRoute`, the password-reset
   template). Revoke functions return counts and a revoke-all that affects 0 rows where sessions were expected logs a warning.
   **Affected:** platforms that read the `identity_id` claim of Google-login tokens expecting the local user id (read
   `user_id`), and platforms with their own issuing code.
   **Pre-flight:** `grep -rn "identity_id" <your src>` for consumers of that claim; no stored sessions exist before 12.0.0
   unless you built your own store.
5. **Raw database/exception text no longer reaches a client or a log line.** What the code guarantees, exactly:
   (a) `Logger` itself passes the message text and every context string through `LogSanitizer` (database
   `Key (col)=(value)`, `DETAIL:`/`CONTEXT:`, quoted literals) and masks email addresses (`a***@domain`), so no call site
   can leak them; (b) `Database::fn()` exception messages, `TenantProvisioner` logs (status and code only, never the
   response body), the OAuth callback and logout routes use the sanitiser, and every framework `error_log()` that could
   carry exception or database text (cache, JWT validators, request logger, subscription routes and middleware, tenant
   provisioning) now goes through the Logger; tenant and payment ids in subscription logs are short `ref:xxxxxxxx` hashes;
   quoted literals are masked only in database-shaped text, so JSON debug lines and prose keep their structure;
   (c) NO response contains raw exception text, in any mode (`ExceptionHandler`, the router's handler and typed-handler
   paths, fatal errors): a response carries only a `PublicError` message, the message of an exception deliberately marked
   public (`StoneScriptPHP\Exceptions\PublicMessage`; every `FrameworkException` is, and is shown unmodified), or a
   generic sentence for the status plus a `correlation_id` that is also in the log line. **A coded `\RuntimeException`
   (e.g. `new \RuntimeException('Not found', 404)`) keeps its status but now answers the generic sentence; make it
   implement `PublicMessage` to show its text.** Auth-service errors proxied by the external-auth routes are public only when
   the auth service's error body carries a structured `public_message` string (cleaned, 300 characters at most; it becomes an
   `AuthServicePublicException`); any other upstream text answers the generic sentence for the status plus a `correlation_id`
   (**the auth service must send `public_message` for user-facing errors such as an invalid OTP**). `TokenExchangeException`
   and `InvitationException` are marked public and no longer embed upstream or library text in their messages (it is in
   `getPrevious()`); the hCaptcha middleware no longer returns the verifier's error text. `DEBUG_MODE` adds the exception class, code, location, trace and
   correlation id only; (d) a `{success:false, message}` function envelope without `public_message` is now a generic 400
   (text kept in `getPrevious()`). The guarantee covers framework code paths; application code that writes with
   `error_log()` or builds its own responses is not covered.
   **Affected:** apps/tests asserting raw exception text in a response, or grepping logs for emails/quoted values.
   **Pre-flight:** `grep -rn "getMessage()" <your src>/App/Routes` for handlers echoing exception text, and `grep -rnE "RuntimeException\(.*, *4[0-9][0-9]\)" <your src>` for coded exceptions whose text clients rely on (implement `PublicMessage` on them).
6. **HEAD and wrong-method requests.** `HEAD` is answered wherever `GET` is routed; a known path requested with a method
   that has no route answers `405` + `Allow` (was `404`). Existence of a path was already visible through `401` on protected
   routes, so `405` adds no new enumeration signal beyond public routes. **Audit your own GET handlers with side effects**
   (email verification, unsubscribe, magic links, one-time links): flag them `head: 'probe'`, or set `HEAD_EXECUTES_GET=false`.
   **Affected:** clients that depended on `404` for a wrong method; monitors now seeing 200 for HEAD.
   **Pre-flight:** `grep -rn "'GET'" <your src>/config/routes.php` and review each side-effecting GET.
7. **Generated T3 client:** `setTenant('')`, whitespace, `NaN`, `null`, `undefined` now throw; use the new `clearTenant()`
   on logout/tenant removal. Regenerate clients to pick it up (`php stone generate client --tenancy=T3`); apps calling
   `setTenant(null)` break at runtime until changed. **Pre-flight:** `grep -rn "setTenant(" <your frontend src>`.
8. **`composer.json` has no `version` field** (the git tag is the version). A `path`-type repository can no longer infer a
   version: consumers require a released tag or set `COMPOSER_ROOT_VERSION` / a branch alias.
9. **Deprecation notices.** The lenient modes below emit one `E_USER_DEPRECATED` per kind (rate-limited to once an hour
   across requests, stamps kept in a private per-uid 0700 directory, never able to throw out of a request; APCu is
   preferred). PHPUnit suites using `failOnDeprecation` will flag them: that is the migration worklist. A raw PHP array
   passed to `Database::fn()` now uses the same rate-limited notice instead of a bare `trigger_error`.

### Opt-in features (defaults keep 11.0 behaviour; each becomes the default in the next major)

10. `REFRESH_TOKEN_STORE=postgres` (default `none`): persist Google OAuth / login refresh tokens. Run
    `php stone gateway:migrate-vendor-main` first (`php stone auth:check-refresh-store` verifies; enabling it earlier
    fails loudly). `REFRESH_TOKEN_ROTATE` (default off) turns on rotation: the stock body-mode client does not read a
    rotated refresh token. Schedule `php stone auth:purge-refresh-tokens`. A platform can delete its own store,
    SQL, Fn wrappers, callback override, JwtHandler decorator and logout route (use `BodyLogoutRoute`).
11. `PERSISTENCE_CONTRACT=enforced` (default `lenient`): error-shaped bodies get a real 4xx/5xx, a 2xx after an
    unacknowledged failed `Database::mutate()` becomes 500. Adding `mutate()` calls is itself the opt-in for the write
    boundary. A function that wants a user-facing message uses the public convention in `docs/guides/PERSISTENCE-CONTRACT.md`.
12. `DB_HYDRATION_MODE=strict` (default `legacy`): SQL NULL stays NULL; NULL for a non-nullable property throws. Fix the
    notices (`?type` / `-- @out`), then delete local NULL/`''` guards. For a `-- @mutation` function the row is mapped
    inside `Mutation::hydrateCommitted()`: if strict hydration refuses a row AFTER the write committed, the response is a
    500 with `data.persisted: true` and a `correlation_id` (detail logged, sanitised) and a "do not repeat the action"
    message, so clients do not retry a write that already happened.
13. `HEAD_EXECUTES_GET=false` (default `true`): probe every HEAD without running handlers unless the route opts in.
14. `php stone generate model` lints annotations: a `-- @mutation` / `-- @out` line that does not parse (a typo such as
    `@mutate`, `allow_empty`) is warned about instead of silently producing a plain read wrapper; `--strict` makes it fail.

### Details

#### Refresh-token persistence, rotation with reuse detection, revocation and purge; OAuth popup origin lock

`BuiltinOAuth`'s Google callback minted a refresh token and never persisted it; only `InMemoryRefreshTokenStore`
shipped, so every platform hand-wrote a Postgres store, SQL and a callback override or JWT-handler decorator.

- Vendor schema `src/Auth/RefreshTokens/Schema` (table `auth_refresh_tokens`, functions `auth_rt_*`; tokens hashed,
  session families, tombstones for replay detection, expiry index). Idempotent. Activate with
  `php stone gateway:migrate-vendor-main`. SQL behaviour test against real PostgreSQL:
  `tests/Integration/sql/run-refresh-tokens-test.sh`.
- `Auth\RefreshTokens\PostgresRefreshTokenStore` (+ `RotatingRefreshTokenStore` interface extending `RefreshTokenStore`;
  `InMemoryRefreshTokenStore` now implements it): `inspect`, atomic `rotate`, `revokeSession`, `revokeFamily`,
  `purgeExpired`; main-DB routing; hash-only API.
- `Auth\RefreshTokens\RefreshTokenIssuer`: `issueSession()` (fails closed), `refresh()` (optional rotation, `claims_provider`),
  `revokeSession()`, `revokeAll()`; built by `Application::run()` from `auth.refresh_tokens` / `REFRESH_TOKEN_STORE`,
  `RefreshTokenIssuer::configured()`. Refresh tokens get a unique `jti`.
- `GoogleOAuthCallbackRoute`/`GoogleOAuthRoutes` persist through the issuer (option `refresh_token_issuer`, default the
  configured one); a persistence failure bridges `oauth_error`, never a token. Generated email-password / mobile-otp
  login routes issue a persisted session when configured (response gains `refresh_token`).
- `RefreshTokenMiddleware` revokes the whole session family when a spent token is replayed (rotating stores).
- **Tenant isolation:** the stored subject is tenant-qualified (`{tenant}#{user}`) whenever claims carry a `tenant_id` and no
  real global `identity_id` (see Breaking change 4); `revokeAllForUser($userId, $tenantId)`. The generated templates pass the
  qualified subject; the password-reset template revokes all of the user's sessions.
- Grace window bounded to ONE extra exchange per spent token; absolute, never-sliding session cap (`REFRESH_TOKEN_SESSION_MAX_SECONDS`,
  default 180 days); `FOR UPDATE SKIP LOCKED` on reap/purge; stored client address truncated to a network prefix.
- Cookie-mode `RefreshRoute` / `LogoutRoute` go through the issuer when configured (rotation + replay detection; logout revokes the session).
  Also fixes the legacy `LogoutRoute` calling a non-existent `AuthContext::user()`.
- `php stone auth:check-refresh-store` and a once-per-process schema probe: enabling `REFRESH_TOKEN_STORE=postgres` before
  `gateway:migrate-vendor-main` fails loudly with the fix, not with an opaque database error.
- **SECURITY: the builtin Google OAuth popup no longer posts tokens with `postMessage(data, '*')`.** (See Breaking change 1.) Any page that
  opened the initiate URL in a popup could receive a victim's access and refresh tokens. The result now goes only to allowed origins
  (`ALLOWED_ORIGINS` / `allowed_origins` option; wildcards ignored); the initiate route binds the OAuth state to the opener origin (Referer) and
  refuses unlisted openers; no allowed origin = nothing posted (fail closed, logged). Make sure `ALLOWED_ORIGINS` lists every origin hosting your
  sign-in page (it must already for CORS). Applies regardless of `REFRESH_TOKEN_STORE`.
- Deprecation notices go through `Support\DeprecationNotice`: never throw out of a request, rate-limited to once an hour across requests under FPM.
- `Routes\BodyRefreshRoute`, `Routes\BodyLogoutRoute` (body-mode, no cookie/CSRF), `php stone auth:purge-refresh-tokens`.

**Semver / default:** `REFRESH_TOKEN_STORE=none` is the **11.x default** (behaviour unchanged; the OAuth callback emits
a deprecation notice (rate-limited, never throwing) saying its refresh token is not persisted). Rotation is a separate flag
(`REFRESH_TOKEN_ROTATE`, default off) because the stock body-mode client does not read a rotated refresh token.
Persistence becomes the default in the next major. Minor release. See `docs/guides/REFRESH-TOKENS.md`.

#### Persistence contract: a failed write is never a 2xx (`Database::mutate`, `DbErrorMapper`, `PERSISTENCE_CONTRACT`)

Applications often hand-build a write boundary because `Database::fn()` treats zero rows as success and nothing
stopped a handler answering 2xx after a failed or swallowed write. Now in the framework (`StoneScriptPHP\Persistence`):

- `Database::mutate()` / `mutateTyped()` / `Persistence\Mutation::run()`: call a writing function and throw a typed
  `PersistenceException` (HTTP status in `getCode()`) on an `{error}` envelope, a `{success:false}` envelope, no
  row where one was expected, a wrong row count (`exactRows`), or a database refusal. `allowEmpty`,
  `notFoundMessage`, `noun` options. Handles `o_`-prefixed envelopes.
- **Privacy (see Breaking change 5 for the exact guarantee):** a response carries a
  classified generic sentence or an explicitly PUBLIC business message; the raw text lives only in `getPrevious()`.
  `LogSanitizer` strips `Key (col)=(value)`, `DETAIL:` and quoted literals from log lines.
- **Business-error convention** (documented in `docs/guides/PERSISTENCE-CONTRACT.md`): a function returns an envelope with
  `public_message` (+ `error_code`, `status` 4xx, `fields`, `errors`) or RAISEs `'[public:code:status] message'`; the framework
  surfaces message/status/fields/errors as-is. `DbErrorMapper::extend()` classifiers get `(lowerCause, noun, rawCause, throwable)`
  and may return `[status, message]` or a full `PublicError`; `DbErrorMapper::publicResponse()` / `causeContains()` for route
  catch blocks. A `{success:false, message}` envelope WITHOUT `public_message` is now a generic 400 (its text stays in the cause).
  A coded `\RuntimeException` (4xx/5xx) passes through and a default-400 "not found" becomes 404.
- A direct/pgandroid transport connection failure maps to 503 (retryable); the ledger is bounded (50) and reset after dispatch.
- `Persistence\DbErrorMapper`: SQLSTATE/cause-text classification to a status and a message that never leaks schema
  names (unique 409, FK 400/409, check 422, malformed value 400, deadlock/serialization 503, else 500);
  `extend()` for a platform's own business-rule vocabulary.
- `Persistence\ResponseGuard` (applied by `Router::dispatch()`) + `PersistenceLedger`: an error-shaped body with no
  HTTP status stops shipping as 200; a 2xx after an unacknowledged failed `mutate()` (the handler swallowed it)
  becomes a 500. `PersistenceLedger::handled($e)` is the explicit opt-out for deliberate recovery.
- `PersistenceException` thrown out of a handler is always mapped to its own status/message (new class, no
  existing behaviour affected).
- `php stone generate model`: `-- @mutation` / `-- @mutation allow-empty` in the SQL file's leading comment block
  generates `Database::mutateTyped()/mutate()` wrappers.

**Semver / default:** the response-changing behaviours are behind `PERSISTENCE_CONTRACT` (env, or
`persistence.contract` in the `Application::run()` config): `lenient` is the **11.x default** (responses unchanged,
one `E_USER_DEPRECATED` per kind saying what `enforced` would do, rate-limited to once an hour across requests under FPM and never able to throw out of a request; PHPUnit suites using `failOnDeprecation` will flag them); `enforced` becomes the default in
the next major. Adding `mutate()` calls is itself the opt-in for the write boundary. Minor release.

#### TenantProvisioner reads the gateway's create-database error code; tenant-id rule

`createDatabase()` treated ANY gateway 409 as success without reading the body, so a database that belongs to a
DIFFERENT tenant (tenant ids that sanitise to the same database name) was reported as provisioned and the tenant
marked active. It now acts on the `error` code: `database_already_exists` = success; `database_exists_legacy` / a plain or older-gateway 409 (no machine code) = success with a warning (identity not
verifiable); `database_name_collision` (409 or 422) = hard failure; any other 409 code = failure (fail closed);
other non-2xx (incl. 500) = failure. The log only claims "identity verified" when `GET /health` reports gateway >= 4.7.0.

New tenant-id rule (`Tenancy\TenantIdRule`), enforced BEFORE the gateway is called: lower-case letters/digits in groups
separated by single hyphens (canonical UUIDs pass); `_`, upper case, spaces, edge/double hyphens and a trailing newline
are rejected (so `a-b` and `a_b` can no longer both pass and collide); the resulting database name
`{platform}_{schema}_{id}` must fit 63 bytes (PostgreSQL truncates identifiers there, merging tenants).

Gateway 4.7.0 contract handled: 409 `database_already_exists` (success), 409 `database_exists_legacy` (success + warning), 422/409 `database_name_collision` (failure), 500 `database_incomplete_unmarked` (failure). Any other 409 code, including one never released, fails closed. See upgrade note 4 for the required `tenants:check-ids` pre-flight.

#### HEAD is answered wherever GET is routed (RFC 9110 9.3.2); correct 405/OPTIONS

A `HEAD` request used to find no route (404) unless the platform registered a `HEAD` route by hand, and an
uncaught exception on any request still echoed a JSON body. Monitors, link checkers and crawlers that probe with
`HEAD` therefore saw errors while `GET` returned 200.

- `Router::dispatch()` matches `HEAD` against an explicit `HEAD` route first, otherwise against the `GET` route.
  Per-route middleware registered on the GET route runs for HEAD. `$request['method']` stays `'HEAD'` so every
  middleware sees the real, safe method: CSRF / hCaptcha / proof-of-work / audit / read-only subscription gating
  already treat only POST/PUT/PATCH/DELETE as writes and therefore never block or gate a HEAD (now covered by tests).
  Auth is unchanged: a protected GET route still requires authentication for HEAD.
- **HEAD is safe by construction (probe mode).** A route can declare `head: 'probe'` (routes.php key, or `head:` on
  `Router::get()`): HEAD then answers 200 with the route's headers and no body WITHOUT running the handler;
  `head: 'execute'` runs the GET handler and drops the body. Global default `HEAD_EXECUTES_GET` (env, or
  `head_executes_get` in the `Application::run()` config; default `true`): set it to `false` to probe every HEAD unless
  a route opts back in. A probe sends no `Content-Length` (the length is unknown).
  Always probed regardless of config: routes flagged `streaming: true`, and handlers implementing the new
  `IStreamingRouteHandler` marker (`streaming: true` is REQUIRED for SSE/long-poll GET routes; without it or the marker a
  monitor's HEAD would pin a PHP worker on a stream that never ends). Stream probes answer `text/event-stream`.
  Framework GET routes audited: the builtin Google OAuth initiate (mints state) and callback (resolves the user,
  mints and returns tokens) are `head: 'probe'`; `check-tenant-slug`, `memberships`, `me`, `onboarding/status`, the
  auth `health` route and the subscription `status` / `plans` routes are read-only and run normally.
  **Platforms must audit their own GET handlers with side effects** (email verification, unsubscribe, magic links,
  one-time links) and flag them `head: 'probe'`, or set `HEAD_EXECUTES_GET=false`.
- New `StoneScriptPHP\Http\ResponseEmitter` (pure `render()` + `emit()`) now writes every response from
  `Application::run()`: HEAD gets the same status and headers as GET (including `Content-Length`) and no body;
  `204`/`304` never carry a body. `ExceptionHandler` and the boot-config error path also drop the body on HEAD.
  `/robots.txt` answers HEAD.
- New `ApiResponse::$headers` (name => value) for response-level headers.
- A known path requested with a method that has no route now answers **405 Method Not Allowed** with an `Allow`
  header (was 404). Unknown paths stay 404. `OPTIONS` on a known path that reaches the router answers `204` +
  `Allow`; `CorsMiddleware` preflight responses carry `Allow` for known paths (status/body unchanged).
  `HEAD` is advertised whenever `GET` is.
- `$request['allowed_methods']`, `$request['route']['streaming']` and `$request['route']['head']` are new request-context keys.
- Compiled route regexes are cached per pattern, so 404/405 traffic stays cheap.

#### Opt-in strict row hydration: SQL NULL stays NULL (`DB_HYDRATION_MODE`)

`Database::result_as_*()` / `array_to_class_object()` turned a SQL NULL for a non-nullable model property into
`''` / `0` / `false` (and a numeric `float` property into a `TypeError`), so platforms carried NULL/`''` guards and
numeric-coercion shims. Mapping now lives in `StoneScriptPHP\Database\RowHydrator` with two modes:

- `legacy` (**default in 11.x, behaviour unchanged**): same coercion as before, plus an `E_USER_DEPRECATED` per
  class::property naming exactly what to fix (rate-limited to once per hour across requests under FPM, once per
  process on CLI; a notice can never throw out of a request, see `Support\DeprecationNotice`). PHPUnit suites using
  `failOnDeprecation` will flag every legacy NULL hit - that is the migration worklist.
- `strict`: NULL stays null; NULL for a non-nullable property throws `HydrationException` (function + property +
  fix hint); wire values are converted explicitly (int/float/string/bool/DateTime/enum/JSON array) and a value that
  does not fit throws. A JSON float arriving for a `string` property throws (money must not drift silently) and
  zone-less `timestamp` values are read as UTC. **`strict` becomes the default in the next major version.**

Select with `DB_HYDRATION_MODE=legacy|strict`, `db.hydration_mode` in the `Application::run()` config, or
`RowHydrator::setMode()`. New `HydrationException`. Untyped/union property types now throw `HydrationException`
instead of a fatal `Error` (a `throw` of a string).

`php stone generate model`: `-- @out <column> <type>` lines in the SQL file's leading comment block pin an output
column's PHP type (`?string` for a nullable column, `string` for an exact-decimal NUMERIC) so it survives
regeneration. See `docs/guides/DB-HYDRATION-AND-NULL-FIDELITY.md` (migration steps and the money-exactness story).

**Money exactness is a data-layer property:** a `string` property is exact ONLY when the gateway delivers NUMERIC as text (`numeric_format=string`, gateway 4.7.x); with plain JSON numbers the value has already been through a float, which is why strict mode refuses a float for a `string` property.

#### Generated T3 client: `clearTenant()`; `setTenant('')` rejected

The generated tenant-scoped (T3 url-tenant) `ApiClient` had `setTenant(id)` but no way to unset the tenant, and
`setTenant('')` was accepted, producing `/portal/tenant//...` paths. Now: `clearTenant(): this` truly resets the
in-memory tenant (the optional `IApiClient.clearTenant?()` contract of client-core 4.3.0 / ngx 7.5.0), after which
every tenant-scoped call throws `[ApiClient] Tenant context not set`; `setTenant()` throws on `''`, whitespace,
`NaN`, `null`, `undefined` (numeric `0` stays valid) and the tenant getter also refuses `''`. Admin and T2 clients
are unchanged (no tenant methods). Verified by compiling the generated client with `tsc --strict` and running it.
Apps call `clearTenant()` on logout / tenant removal instead of `setTenant(null)`; regenerate clients to pick it up.


#### Removed the `version` field from composer.json

Composer warns against `version` for packages on Packagist, and on a mismatch with the git tag Packagist silently skips the tag. The git tag is the version; nothing in the framework reads this field (`cli/upgrade.php` reads the consuming project's own file).

## [11.0.0]

### BREAKING (security default) - `client_ip()` is spoof-safe and trusted-proxy aware

> **UPGRADE FIRST STEP: set `TRUSTED_PROXIES` before deploying 11.x if anything sits between the internet
> and PHP (container behind a host proxy, load balancer, CDN, Traefik).** A proxied platform that upgrades
> without it sees the proxy address for every visitor; all visitors share one rate-limit bucket and the whole
> site starts answering **HTTP 429**. That is an availability outage. Platforms with nginx/fastcgi directly on
> the internet need no `TRUSTED_PROXIES`, **but the edge nginx must still blank the forwarding headers while
> any app behind it is pre-11**. See `docs/guides/CLIENT-IP-AND-NGINX-STANDARD.md`.

`client_ip()` used to return the **leftmost** `X-Forwarded-For` entry (then `X-Real-IP`), both fully
client-controlled, so every IP-keyed protection (RateLimiter, RateLimitMiddleware, CsrfTokenHandler,
HCaptchaVerifier/Middleware, ProofOfWorkMiddleware, RefreshRoute, analytics, Logger) could be bypassed
with a forged header. Now:

- New `StoneScriptPHP\Http\ClientIp` (`current()`, `resolve($server, $proxies)`, `rateKey()`, `networkPrefix()`,
  `canonical()`, `isInternal()`, `configure()`, `trustedProxies()`). `client_ip()` delegates to it.
- Default = `REMOTE_ADDR` only. `X-Forwarded-For` is read **only** when the peer is in the trusted-proxy list,
  walked right to left, first untrusted hop wins; malformed hop => peer. `X-Real-IP` is never read.
  Hops may be `ip`, `ipv4:port`, `[ipv6]`, `[ipv6]:port`. Output is canonical (lowercase compressed IPv6;
  IPv4-mapped IPv6 as IPv4).
- Config: `TRUSTED_PROXIES` (read through `Env::secret()`: `.env`, env, `_FILE`, `/run/secrets`; resolved lazily
  after `.env` is loaded; immune to php-fpm `clear_env` except for raw env, see the doc) or `trusted_proxies` in the
  `Application::run()` config. Precedence: config > `TRUSTED_PROXIES` > legacy `trust_proxy`.
- Trust entries: `*`, `/0` and prefixes shorter than public IPv4 /12 (Cloudflare's widest published range is /13 and AWS CloudFront's is /14, verified 2026-10-10; we know of no wider CDN range; /12 leaves one bit of margin) or IPv6 /32 are
  rejected (private-space blocks such as `10.0.0.0/8` and `fc00::/7` are exempt); IPv4-mapped IPv6 entries are normalised
  to IPv4. The list is memoised per PHP process (also fine for Swoole/RoadRunner/FrankenPHP workers; changes need a restart).
  An unreadable `Env` is logged (throttled) and trusts no proxy.
- nginx: edge vhosts must blank/overwrite `HTTP_X_FORWARDED_FOR`/`HTTP_X_REAL_IP` for fastcgi and overwrite
  `X-Forwarded-For` for proxy_pass while any app is pre-11 (see the doc).
- **`private` keyword is unsafe when the backend port is reachable by anything but the proxy** (published docker
  ports, userland-proxy, shared docker bridges). Use an explicit CIDR of your proxy instead.
- `RateLimiter` / `RateLimitMiddleware` bucket on `ClientIp::rateKey()` (IPv6 -> /64). Blacklisting an IP covers its
  /64; whitelisting an IP matches only that exact canonical address. `RateLimitMiddleware` previously had its own
  leftmost-XFF logic.
- `CsrfTokenHandler` fingerprint uses `ClientIp::networkPrefix()` (IPv4 /24 as before, IPv6 /64, `unknown`).
- Requests with no usable `REMOTE_ADDR` resolve to `unknown` and deliberately share ONE rate-limit bucket (fail closed).
- `RequestLogger` now logs the same IP the limiters see. `trust_proxy` / `TRUST_PROXY` is deprecated and mapped to
  `TRUSTED_PROXIES=private` (with a notice) only when no explicit `TRUSTED_PROXIES` exists; `X-Real-IP` is no longer
  honoured. `RequestLogger::resolveClientIp()` is kept as a shim.
- A throttled log hint appears when a private peer sends `X-Forwarded-For` and no proxies are configured.
- Docs: `docs/guides/CLIENT-IP-AND-NGINX-STANDARD.md` (upgrade checklist, nginx edge/inner/CDN rules).

**Why major:** behaviour change of a default with an availability failure mode for proxied deployments.
Platforms that read `HTTP_X_FORWARDED_FOR` / `HTTP_X_REAL_IP` themselves must switch to `client_ip()`.
Platform-local copies of a trusted-proxy `ClientIp` helper can be deleted (same algorithm, same `rateKey`).

## [10.0.0]

### BREAKING (behaviour change, default) — expired subscriptions are READ-ONLY, not locked out

`SubscriptionMiddleware` no longer answers **HTTP 402** to every request of a tenant whose
subscription/trial has expired. The new default (`expired_mode => 'read_only'`):

- **GET / HEAD / OPTIONS pass** — customers can always view and export their own data.
- **Every other method is refused with HTTP 423** (`status: "error"`), with a stable
  machine-readable payload in `data`: `error_code` (`READ_ONLY_TRIAL_EXPIRED`,
  `READ_ONLY_PLAN_ENDED` or `READ_ONLY_NO_SUBSCRIPTION`), `subscription_state`, `reason`,
  `status`, `is_trial`, `ended_at` (ISO-8601 UTC).
- **Write allow-list** (writable while read-only): `/health`, `/auth`, `/subscription` and `/export`,
  `/internal`, `/account/subscription` (all methods, whole prefix), plus METHOD-SCOPED, EXACT account
  entries: `DELETE /account`, `POST /account/delete`, `POST /account/cancel-deletion`, `POST /account/password`,
  `POST /account/password-reset/` (data-erasure rights + account recovery). Any other `/account/*` write is
  refused. **Every prefix entry in the defaults is unprotected for all methods** — a platform's own deletion
  and renewal/payment routes MUST be on the list. Add entries with `write_allow_list` (extras only; the
  defaults cannot be removed). Entry forms: `/p` (exact or sub-path), `/p/` (prefix), `METHOD /p` (that
  method, exact path), and `{param}` segments matching exactly one non-empty segment
  (`'POST /portal/tenant/{tenantId}/account/delete'`). A leading `/api` path segment is ignored.
- **Advance warning / state header**: every authenticated, non-exempt response carries
  `X-Subscription-State`: `ok` | `trial_ending; ends_at=<iso>; days=<n>` |
  `plan_ending; ends_at=<iso>; days=<n>` | `read_only; ended_at=<iso>; reason=<reason>`
  (`blocked; ...` instead of `read_only` in `expired_mode => 'block'`, where reads are refused too).
  The warning window is `warning_days` (default 7). `CorsMiddleware` now sends
  `Access-Control-Expose-Headers: X-Subscription-State` by default (new 6th constructor arg
  `$exposedHeaders`).
- **Cancel-at-period-end**: a `cancelled` subscription with a future `expires_at` stays ACTIVE until that
  date (`sub_get_status` and `sub_activate` now agree: `is_active = expires_at > NOW()`); `ended_at` is
  never in the future. **Rule:** `trial` / `active` / `cancelled` follow `expires_at`; `suspended`, `refunded`
  and `chargeback` are NEVER active (SQL and `SubscriptionState` agree). `sub_activate` renewal before expiry
  now STACKS onto the remaining paid time for `active` and `cancelled` subscriptions.
  **Re-apply the functions on already-installed schemas** (`CREATE OR REPLACE`, the framework does not do it
  for you): `php stone gateway:migrate-vendor-main` after the composer update has
  staged the new SQL (`php vendor/progalaxyelabs/stonescriptphp/cli/sync-vendor-schema.php` stages it into
  `src/postgresql/vendor/`; review, then run the migrate command). Allow-list matching also fails closed for
  paths with `.`/`..` segments or `%2e` / `%2f` / `%5c`.
- The middleware reads the path from the dispatched request (like the Router), not only `REQUEST_URI`;
  the fail-open log line is rate-limited to once per 60s per process.
- **No subscription row** is treated like an expired subscription (read-only) instead of 402;
  `missing_subscription => 'allow'` opts out. DB/gateway errors still **fail open**.

**Restore the old behaviour** with `'subscription' => ['expired_mode' => 'block']`
(402 `SUBSCRIPTION_EXPIRED`, legacy exempt paths). In block mode the 402 body is now produced
through the normal `ApiResponse` envelope, so `error_code` sits in `data.error_code`
(previously top-level `error_code`).

`SubscriptionMiddleware`'s constructor changed (named args: `expiredMode`, `exemptPaths`,
`writeAllowList`, `warningDays`, `missingSubscription`, plus `statusProvider`/`clock` test seams)
and `Application::run()` now builds it from the `subscription` config
(`SubscriptionMiddleware::fromConfig()`); previously config was ignored. `exempt_paths` default
is now mode-dependent. New: `SubscriptionState` value object. Apps that registered
`new SubscriptionMiddleware([...paths])` positionally must switch to `exemptPaths:`.

**Why a major version:** the change is more permissive on the wire, but a documented default
response (402 on every call) changes to different statuses (200/423) and a new header, and
clients that key off 402 will change behaviour. Apps on `^9` must not receive that silently
through `composer update`; adopting 10.x is an explicit decision, and `expired_mode => 'block'`
is the one-line escape hatch.

### Added — `php stone generate client` emits HTTP 423 / read-only handling

Regenerated clients (`src/errors.ts`, `src/http.ts`, `src/client.ts`, `src/index.ts`) now:
- throw a typed **`ReadOnlyError`** (`errorCode`, `endedAt`, `reason`, `isTrial`; `httpStatus` 423) for
  `423` + `data.error_code` `READ_ONLY_*`, via `isReadOnlyError(e)` or a per-call `e423` handler;
  never a token refresh, never the default toast, never counted by the error ladder;
- parse the `X-Subscription-State` header on every response and publish a `SubscriptionNotice`
  to `ApiClient.setSubscriptionNoticeListener(fn)` (ngx-stonescriptphp-client wires this for you).
Regenerate every platform client after upgrading (`php stone generate client --tenancy=...`).

## [9.19.0]

### Changed
- **Billing contracts now require tenant identity.** `Billing\Contracts\InvoiceSource::resolvePayableIntent()` and `RecordPaymentRequest` now carry `tenantId` + `platformCode`, and `CollectionOrchestrator` requires tenant identity on collection initiate and webhook settlement (fails loud if a payment driver omits it). Consumers implementing these contracts must supply tenant identity sourced from the authenticated principal, never from request input. This closes a cross-tenant gap on the payment path.

### Fixed
- **`sub_activate` idempotency + admin-activation regression.** Subscription activation is now race-safe (`FOR UPDATE` + `ON CONFLICT`); a replayed or concurrent activation no longer double-applies, and admin activation with a null payment reference is handled correctly.

## [9.18.0]

Consolidated public release. Republishes the work previously carried by tags
`9.15.0`–`9.17.2` (those tags were retracted before Packagist ingestion and
replaced by this single clean release). The change detail for that work is
recorded in the `9.15.0`–`9.17.2` sections below; no code changes beyond the
version bump relative to the retracted `9.17.2`.

## [9.17.2]

### Fixed — dependency-inversion: framework no longer depends on `stonescriptphp-pay`

- **Backwards dependency removed.** `Billing\Contracts\PaymentContract`
  previously `extends \StoneScriptPay\Contracts\PaymentProvider` — the
  core framework reaching across a package boundary into a downstream
  payment package for its own contract shape. `Billing\Contracts\PaymentProvider`
  is now a fully self-contained, framework-owned port (own DTOs under
  `Billing\Dto\*`, own exceptions under `Billing\Exceptions\*`).
  `PaymentContract` is kept only as a BC alias of `PaymentProvider`.
- **`CollectionOrchestrator`** now type-hints only the framework's own
  `PaymentProvider` port and DTOs — zero `StoneScriptPay\*` references.
- **`PostRazorpayWebhookRoute`** no longer `new`s
  `\StoneScriptPay\Drivers\RazorpayDriver` directly. It now requires an
  injected `Billing\Contracts\PaymentProvider` — pass one via
  `SubscriptionRoutes::register($router, ['payment_provider' => $driver,
  ...])` (flows through `SubscriptionConfig::$paymentProvider`); throws at
  registration time if `razorpay_webhook` is enabled without one.
- **`stonescriptphp-pay` stays a standalone, framework-free library** — it
  does NOT implement `Billing\Contracts\PaymentProvider` directly (its own
  `StoneScriptPay\Contracts\PaymentProvider` is a separate, structurally
  identical contract) and has no dependency on this framework. Bridging a
  `pay` driver into this framework's port is a small app-side adapter —
  see `src/Billing/README.md`'s "Bridging `stonescriptphp-pay` into this
  port" section for the shape.
- `composer.json`: removed the `repositories` path entry and the
  `stonescriptphp-pay` `require-dev`; `stonescriptphp-pay` remains a
  `suggest` only.
- Framework tests (`CollectionOrchestratorTest`,
  `BillingBusinessLogicAuditTest`, `PostRazorpayWebhookRouteViaPayTest`)
  now use fakes implementing the framework's own `PaymentProvider` port —
  no `StoneScriptPay\*` imports.

## [9.17.1]

### Fixed — post-review hardening of the 9.17.0 Billing seam

- **`CollectionOrchestrator::__construct()`**: `$gatewayCode` is now a
  **required** constructor argument (no default; validated against
  `GatewayCode::isKnown()`, throws `\InvalidArgumentException` otherwise)
  and moved before the optional `$invoices` parameter. Previously defaulted
  to `GatewayCode::RAZORPAY`, which meant a non-Razorpay integrator using
  the natural constructor call would silently record every payment tagged
  with the wrong gateway code. **BC break for `Billing\`-seam adopters
  only** (nobody has adopted it outside this framework's own tests yet,
  landing the same day as 9.17.0) — update positional constructor calls
  from `new CollectionOrchestrator($payment, $invoices, $gatewayCode)` to
  `new CollectionOrchestrator($payment, $gatewayCode, $invoices)`, or use
  named arguments.
- **`CollectionOrchestrator::settleFromWebhook()`** no longer treats
  `subscription.charged` as a settlement event — no shipped driver
  populates its normalised fields, so routing it here always hit the
  null-guard and threw (an infinite webhook-retry loop, never settling).
  Only `payment.captured` is a settlement event until a driver actually
  normalises `subscription.charged`.
- **`CollectionOrchestrator::settleFromWebhook()`** no longer defaults a
  missing `capturedAt` to `new \DateTimeImmutable()` — it now fails loud
  (same guard as the other normalised fields) instead of silently
  substituting "now" for what becomes `inv_invoices.paid_at`, a
  business-meaningful timestamp. Both shipped drivers already populate it
  for `payment.captured`, so this only bites a broken/incomplete driver.
- **BC (razorpay_webhook feature only):** `PostRazorpayWebhookRoute` now
  fails loud with an actionable 503 ("install stonescriptphp-pay to use
  the razorpay_webhook feature") if `progalaxyelabs/stonescriptphp-pay` is
  not installed, instead of a raw "Class not found" fatal — `pay` stays
  `suggest`/`require-dev` only, never a hard framework `require`. An
  existing `razorpay_webhook` consumer upgrading to 9.17.0+ that hasn't yet
  run `composer require progalaxyelabs/stonescriptphp-pay` will see this
  guard the first time a webhook arrives; run that composer command to
  resolve it.
- `tests/Unit/GatewayCodeTest.php`'s docblock previously oversold a
  self-referential literal assertion (`assertSame(['razorpay','paypal'],
  GatewayCode::all())`) as if it were a live cross-package drift check
  against `stonescriptphp-invoice`'s SQL seed data. Docblock corrected, and
  a genuine (skip-if-absent) cross-check against a sibling
  `stonescriptphp-invoice` checkout was added alongside it.

## [9.16.0] - 2026-09-14

### Added — canonical login-user chokepoint for builtin Google OAuth

Closes a real defect class: `GoogleOAuthUserResolver::resolve()` returned an
arbitrary array that was used verbatim as both the minted JWT claims and the
client `user` payload — a resolver returning the display name under a
legacy/misnamed key (e.g. `name` instead of `display_name`) silently shipped
a broken contract to the client, with no error anywhere in the chain.

- **`StoneScriptPHP\Auth\BuiltinOAuth\LoginUser`** — new immutable value
  object + factory (`LoginUser::create()`) that is now the ONLY way to build
  a login-user payload. Throws `\RuntimeException` when `email` or
  `display_name` is empty; emits exactly `user_id, identity_id, email,
  display_name, is_email_verified, photo_url` plus a `name` alias mirror
  (set by the serializer, never the resolver, for legacy consumers still
  reading `name`) plus any extra claims. `LoginUser::fromResolverArray()`
  converts a resolver's plain-array return value through this factory.
- **`GoogleOAuthUserResolver`** contract updated (see its docblock): a
  resolver returns `user_id`/`email`/`display_name` (required) plus optional
  `identity_id`/`is_email_verified`/`photo_url`/`extra_claims` — it can no
  longer freely shape the JWT/client payload.
- **`GoogleOAuthCallbackRoute`** now builds tokens + the `user` payload only
  from `LoginUser::toArray()`, via a newly-extracted, independently
  unit-testable `resolveAndMintTokens()` method. A resolver that omits or
  misnames `display_name` now fails loud (`oauth_error` bridged, no token
  minted) instead of shipping a malformed login user.
- **`ssp_oauth_resolve_profile(...)`** — new pure SQL function
  (`src/Auth/BuiltinOAuth/Schema/functions/`, staged via the existing
  vendor-schema-sync mechanism) implementing a shared provider-name/picture
  refresh algorithm: picture is provider-owned and refreshed every login
  (never nulled on omission); display name refreshes from the provider
  unless the platform has recorded it as user-set, and a brand-new identity
  with no provider name seeds a real default (email local-part) rather than
  a blank/null value. Platforms adopt this one function so every
  `upsert_google_user`-style upsert gets identical refresh semantics instead
  of re-implementing (and drifting on) the rule per platform.

### Breaking

`GoogleOAuthUserResolver::resolve()` implementations that only ever returned
`email`/`user_id` will now fail login (LoginUser throws on missing
`display_name`) — supply `display_name` explicitly. Existing consumers
pinned to an older exact version are unaffected until they upgrade.

## [9.14.0] - 2026-09-07

### Added — codegen + deploy-gate defenses against DTO/DB nullability drift

A real production failure (a `create-invoice`-style function whose PHP DTO
was generated by an old, pre-`{Class}Params`-object codegen path and never
regenerated after the SQL function grew 17 optional/DEFAULT'd parameters)
made every call with a legitimately-null optional field throw a PHP
`TypeError` before the database was ever reached — invisible to per-endpoint
unit tests, because they exercise the DTO through its own (wrong) type
contract. Two hardenings close this gap:

**`cli/generate-model.php` (codegen self-defense, 3 layers):**
- Fails loud (exit 1, names the function) on an inline `--` comment INSIDE a
  `CREATE FUNCTION(...)` parameter list — a real, previously-discovered
  footgun (confirmed live in a platform's own SQL, which had to move
  an explanatory comment outside the parens specifically to avoid this) that
  can silently corrupt parameter names/types/nullability.
- Rejects any parsed parameter name that isn't a plain identifier.
- Cross-checks its own nullable/DEFAULT detection with a second, independently
  written regex pass; disagreement fails loud instead of guessing.
- Verifies its own emitted `{Class}Params` property lines against the
  computed spec before writing the file (emission-step self-check).
- **Fixed a genuine, previously-undetected bug found via this work:** a
  DEFAULT'd `json`/`jsonb` parameter (e.g. an items/metadata payload — a
  common pattern) emitted `public ?mixed $x = null;`, which is a PHP fatal
  error (`mixed` is already nullable and cannot be marked `?mixed`). Every
  such function's generated file was completely unusable. Now emits
  `public mixed $x = null;`.

**`php stone validate schema-contract` (new deploy-gate command,
`cli/validate-schema-contract.php`):** connects to a REAL, migrated
PostgreSQL and compares every committed `Fn*.php` DTO's `{Class}Params`
(via reflection) against the function's TRUE live signature read straight
from `pg_proc`/`pg_type` (param count, order, and — using the fact that
Postgres DEFAULT parameters are always trailing among a function's input
args — nullability), independent of what the .pgsql source text says or
whether it's even been migrated. Catches drift introduced AFTER a correct
codegen run (SQL changed, DTO never regenerated) — the class of bug the
codegen-side guards above cannot see, because codegen only runs once. Also
flags legacy pre-`{Class}Params`-object wrappers (no way to express
optionality at all) with an actionable message. `--strict` additionally
checks PHP/SQL type-family agreement. Proven against a real production
function (verified: 17 of 19 real optional parameters correctly flagged) —
FAILs on the stale legacy wrapper, PASSes once regenerated with the fixed
codegen above.

## [9.13.0] - 2026-09-07

### Added — env-configurable platform API token (apiaccesstoken) TTL

- New `API_ACCESS_TOKEN_EXPIRY` env var (`Env.php`) controls the TTL (seconds)
  of the platform API token ("apiaccesstoken", historically the "card" token)
  minted by `POST {prefix}/exchange` and `/provision-tenant` in ExternalAuth
  mode (`ExternalAuthConfig::$exchangeTtl`). Previously this TTL was hardcoded
  to a literal `3600` with no env override.
- **Backward compatible:** unset env ⇒ default remains exactly `3600`,
  identical to prior behavior. Precedence: explicit `exchange_ttl` option
  passed to `ExternalAuthRoutes::register()` > `API_ACCESS_TOKEN_EXPIRY` env >
  `3600` default.
- Documented in `.env.example`. No other TTL (auth access/refresh, invitation
  `ttl` config) is touched by this change — scoped only to the ExternalAuth
  exchange-route apiaccesstoken TTL gap.

## [9.12.0] - 2026-09-05

### Changed — generated client HTTP error handling + auth recovery redesign

`generate-client.php`'s emitted `MinimalHttp` (client-side `http.ts`) is redesigned
per the client HTTP error-handling + auth-recovery spec:

- `request<T>()` is now strictly non-recursive — one frame per call, a linear
  hard-capped `for (attempt = 0..1)` loop replaces the prior self-call on the
  401 retry path.
- The envelope remains the sole success/failure discriminator: `status==='ok'`
  (and 2xx) resolves `data` including `null`/`[]`; anything else rejects a
  classified `ApiError` — no silent `?? []`/`?? 0` coercion.
- New `ErrorHandlers<T>` — per-call, per-status opt-in handlers threaded through
  `get/post/put/patch/delete`, plus a central `onError` catch-all. `401` is
  never dispatched here — it stays the dedicated self-heal path.
- `RefreshHandler` resolves on a successful heal or rejects with a classified
  `ApiError` on failure — no separate outcome enum. The SAME central status
  mapping that handles every other error decides what happens next purely
  from the rejected error's `httpStatus`: a heal-side 5xx/network failure
  keeps the session (never clears tokens) and feeds the error ladder; only a
  `401` (the auth refresh token itself is dead) triggers the injectable
  `ReauthRequiredHandler` (a non-destructive terminal signal, never an
  automatic logout+redirect).
- New injectable `Notifier` port + a central, counter-driven error ladder for
  5xx/network failures — never a re-call-driven retry.
- Self-heal across concurrent 401s is single-flight (one shared in-flight
  promise) rather than each call independently retrying.

## [9.11.0] - 2026-08-27

### Added — audit trail, SIMPLE separate-DB design (`StoneScriptPHP\Audit`)

A simpler alternative to the gated tamper-proof role-split shipped in 9.10.0's
`generate audit`/gateway `audit_provision` work (that module stays in the
codebase, dormant/unused by convention — do not extend it: transferring
ownership of application tables to a locked role silently breaks every future
structural migration — ADD/DROP COLUMN, new foreign keys — against any table
it claims, with no self-service way to undo it). This is the recommended
design going forward: a completely separate `{platform}_audit` database per
platform (provisioned gateway-side via `POST /admin/audit/provision` /
`php stone gateway:provision-audit`, owned by a dedicated non-superuser
`gateway_audit_user` role), with tamper-resistance coming from the gateway's
`/call` API surface (only `audit_append` and `audit_read` are ever exposed on
that schema — no update/delete function exists) rather than in-DB
role/ownership juggling. Application tables in the main database keep their
normal ownership unchanged — nothing about this feature touches any existing
table's grants.

- `Env::$AUDIT_TRAIL_ENABLED` (bool, default `false`) — opt-in per platform.
- `StoneScriptPHP\Audit\HasAuditBag` — an optional trait a route handler can
  `use` to enrich its audit record (`entity_type`, `entity_id`, `old_values`,
  `new_values`, `summary`, `action`) via `$this->auditRecord(...)`. Duck-typed
  by the router (`method_exists($handler, 'auditBag')`), NOT a new interface
  method — adding one to `IRouteHandler` would break every existing route
  handler in every consuming project immediately (PHP interfaces have no
  default method bodies).
- `StoneScriptPHP\Audit\AuditRecorder` — called by
  `Router::executeHandler()` after a mutating (POST/PUT/PATCH/DELETE)
  request's `process()`/`execute()` completes successfully. Always writes an
  operation-level base record (actor, tenant, platform, route, http method,
  result status) as the coverage floor; enriches it when the handler used
  `HasAuditBag`. Failure rule (verbatim from the design doc): "the audit DB
  is separate (not one txn with the change) → if the audit write fails, log
  loudly, never silently drop" — every failure mode (a down/misconfigured
  gateway, or even `Env` itself failing to reconstruct) is caught and only
  logged; audit recording can never fail the real request it describes.

## [9.10.0] - 2026-08-27

### Added — `generate android-server` can now ship a reduced route + handler surface

Previously `php stone generate android-server` copied `src/App/Routes/`
wholesale into the offline bundle regardless of which routes the offline
app actually served — every admin/subscription/invitations/auth handler
file shipped byte-for-byte even though the runtime route table already
excluded most of them. A clone of the offline app got the entire server
codebase, not just the offline-reachable slice of it. Two new, fully
opt-in and backward-compatible capabilities close this:

- **Trimmed route table.** If the source project ships
  `src/config/routes-android-server.php` (same array shape as
  `routes.php` — a hand-maintained subset of only the routes the offline
  app needs), the generator uses it as the effective route table instead
  of the full `routes.php`. Absent that file, behavior is unchanged: the
  full `routes.php` plus the existing admin/auth exclusion policy, which
  now also runs as a defense-in-depth safety net on top of a trimmed
  table too. The effective source is still preserved byte-identically as
  `routes.original.php` (audit trail) — and when trimming is active, the
  full untrimmed `routes.php` is no longer shipped alongside it, so
  excluded routes' paths/handler names don't leak into the artifact
  either.
- **Handler pruning.** After the effective route table is resolved, any
  `App\Routes\*` handler `.php` file that is not the target of a kept
  route is deleted from the generated tree. Pruning is conservative by
  design: it never touches anything outside `src/App/Routes/` (DTOs,
  Lib, Database wrappers, framework code always ship in full), it keeps
  a file if any KEPT handler's own source still textually references
  its class name (cross-reference safety net against the "handlers are
  leaves" assumption being wrong for some platform), and it skips
  pruning entirely — falling back to shipping everything — if any kept
  route's handler can't be resolved to a concrete file (e.g. a legacy
  bare-classname handler string). `GENERATED-README.md` and the CLI
  summary now report kept/pruned handler counts and the effective route
  source for auditability.

Verified with a new fixture (`tests/Unit/AndroidServerGeneratorTest.php`)
exercising both a full and a trimmed route table against a generic
`App\Routes\*` tree: the trimmed run ships strictly fewer routes (2 vs 4)
and fewer handler files (3 vs 4) than the full run, the pruned set
exactly matches each route table's reachable handlers, and every kept
handler is proven bootable — a PSR-4 autoloader is registered directly
against the GENERATED output tree and each kept handler class is
instantiated and its `process()` invoked, asserting a real `ApiResponse`
comes back. The original three pre-existing generator tests (no
`routes-android-server.php`, no `src/App/Routes/` directory at all) still
pass unmodified, confirming byte-for-byte backward compatibility for any
project that doesn't opt in.

### Fixed — soft-deleted tenants could never be purged (`generate soft-delete` × `generate tenant-governance`)

`purge_expired_deletions()`'s tenants block relies on `tenants(uuid) ON
DELETE CASCADE` to clean up a purged tenant's `tenant_memberships` rows —
but `generate tenant-governance`'s `trg_protect_tenant_creator` trigger
unconditionally refused any hard `DELETE` of the founder's
`is_tenant_creator` row, so that cascade (and therefore the whole tenant
purge) always failed with `tenant_creator_row_undeletable`, forever, on
every platform running both generators.

- `_tenant_memberships_protect_creator()` now recognizes ONE sanctioned
  bypass on its `DELETE` branch: a request-scoped GUC
  (`stonescriptphp.tenant_purge_in_progress`) that `purge_expired_deletions()`
  sets via `set_config(..., true)` immediately around the tenants `DELETE`
  and clears right after. The `UPDATE` branch (creator-flag immutability)
  is never bypassed. A normal user/admin `remove_member()` call, or any
  other raw hard `DELETE`, still refuses exactly as before.
- Honestly documented, not hidden: on today's single, undifferentiated
  database role (no gateway role-split yet), `set_config()` is a plain
  built-in an app role could in principle call itself before its own raw
  `DELETE`, within the same transaction, to spoof this same bypass — this
  narrows the previous "purge is permanently and universally stuck" failure
  to a named, scoped trade-off, no worse than this database's existing
  trust boundary. Full spoof-resistance needs the (separate, not yet
  shipped) gateway role-split; see the trigger's own header comment.
- Proven against a real, non-superuser app role: soft-delete → fast-forward
  `purge_after` → purge succeeds, tenant + membership rows gone, `audit`
  trigger's DELETE row retained, `_deletion_archive` marked purged; and a
  normal admin `remove_member()` / raw DELETE attempt on a live tenant's
  creator still raises `cannot_remove_tenant_creator` /
  `tenant_creator_row_undeletable`.

## [9.7.0-rc] - 2026-08-20

### Typed request binder — `DtoHydrator` + `ITypedRouteHandler`

New, additive, backward-compatible binder that hydrates typed DTOs from a
request body/query, replacing the platform-wide `public ?array` +
hand-written `fromArray()` convention. Design doc: internal.

- `StoneScriptPHP\Binding\DtoHydrator` — generic, recursive, reflection-based
  hydrator. Strict scalar coercion (never a silent wrong-cast — a non-numeric
  string for an `int` field is a structured 400, not `(int)"abc"` → 0),
  nested userland-class DTOs, backed-enum binding (`Enum::from()`),
  array-of-DTO via a new `#[ArrayOf(RowDto::class)]` attribute (with a
  `@param X[] $name` constructor-docblock fallback for zero-edit adoption on
  existing DTOs). Collects every error across the whole object graph before
  throwing — one 400 lists every broken field/row, not just the first.
- `StoneScriptPHP\Binding\BindingException` — carries
  `array<{line, field, message}>`, the same shape every hand-rolled
  per-line validator in the platforms already emits.
- `StoneScriptPHP\ITypedRouteHandler` — marker interface for the recommended
  pattern: a handler declares ONLY `execute(FooRequest $r): FooResponse` — no
  `process()`, no `validation_rules()`, no `public ?array` properties, no
  `fromArray()`. `Router::executeHandler()` reflects `execute()`'s parameter
  type at dispatch time (an interface method cannot be typed this way — PHP
  enforces parameter contravariance on interface implementations, confirmed
  by direct repro), hydrates, calls it, wraps the response DTO into the
  standard `ApiResponse` envelope. Cross-checked at dispatch time against the
  route's `request:` metadata (already used for TS client generation since
  v9.6.0) so the two can never silently drift apart.
- Legacy `IRouteHandler` routes are unaffected except for one strict
  improvement: a public property typed as a userland class now hydrates
  recursively (structured 400 on a shape problem) instead of raw-assigning
  and throwing an uncaught `TypeError` under `strict_types` (previously a
  bare 500 on every request — confirmed live regression, see below).
- Fixes a production outage class on a downstream platform (an order-submit
  route returning 500 on every real request): the route's hand-written request
  DTO typed `customer_id` as `?string` while every real caller sends a JSON
  number — an uncaught constructor `TypeError`. Converted to the typed-binder
  pattern; `customer_id` is now `int` (required, matching the real database
  column) and the hydrator casts a numeric wire value or returns a clean
  400. The pilot conversion deletes both hand-written `fromArray()`s on that
  route. Verified against the live API with a real submit (200 + real
  order rows).
- `tests/Unit/DtoHydratorTest.php` + `tests/Unit/RouterTypedHandlerTest.php` —
  full test matrix (scalar/nested/array-of-DTO/enum/nullable/required cases).
  `phpstan-binding.neon` — PHPStan `level: max` scoped to the new code,
  passing clean. Full framework suite (911 tests) green, zero new baseline
  PHPStan errors on `Router.php`.

## [9.6.0] - 2026-08-19

### Typed contracts for every framework-owned route + request-DTO reflection + opt-in strict client-gen gate + webhook quarantine module

Owner directive: every route gets a fully-typed request DTO AND response DTO,
no `array`/`mixed`/raw-passthrough responses. This release closes the gap on
the framework's OWN 30-ish routes (ExternalAuth, BuiltinOAuth, Auth/Routes,
Subscriptions, Analytics) and ships the generator machinery a platform needs
to hold itself to the same standard.

#### 1. Response DTOs for framework routes (`StoneScriptPHP\{Auth,Subscriptions,Analytics}\...\Dto\`)

Added typed response DTOs for every framework route whose payload is under
the framework's own control (built locally, or proxying to a real,
verified auth-service endpoint): `ExchangeResponseDto`,
`ProvisionTenantResponseDto`, `ProfileResponseDto` (api-token-model branch
only — see its docblock), `RegisterResponseDto`, `LoginResponseDto`,
`RefreshResponseDto`, `LogoutResponseDto`, `OnboardingStatusResponseDto`,
`MembershipsResponseDto` (+ `MembershipListItemDto`), `OAuthInitiateResponseDto`,
`AuthHealthResponseDto`, plus supporting nested DTOs (`TenantSummaryDto`,
`TenantInfoDto`, `IdentitySummaryDto`, `IdentityInfoDto`, `MembershipSummaryDto`,
`OAuthVerifiedProfileDto`). `Auth\Dto\RefreshTokenResponseDto` for Model A
(self-contained) auth. `Subscriptions\Dto\{SubscriptionPlanDto,
SubscriptionStatusDto, SubscriptionActivateResponseDto, RazorpayWebhookAckDto}`.
`Analytics\Dto\TrackEventResponseDto`.

Several response shapes are genuinely **unions** at the source (the auth
service's Rust handlers return `#[serde(untagged)]` enums, e.g.
`LoginResponse` = success | tenant-selection | new-identity | not-found |
oauth-no-account). The client generator does not yet support typed unions
(tracked — see "Not done" below), so these are FLATTENED: every field from
every variant, all optional, with the discriminating condition documented on
the DTO class (`LoginResponseDto`, `RefreshResponseDto`, `RegisterResponseDto`).

**KNOWN BUG found during this audit, NOT fixed here (deliberately — out of
scope for a typing change, needs its own task):** cross-referencing
`ExternalAuthServiceClient`'s outbound paths against the configured external
auth service's actual route table found SIX routes calling endpoints that do
not exist on the current auth service: `ForgotPasswordRoute`/`ResetPasswordRoute`
(→ `/api/auth/forgot-password`/`reset-password`; real endpoints are
`/api/account/password-reset/request`/`confirm`), `VerifyEmailRoute`
(→ `/api/auth/verify-email`, no equivalent found), `ResendVerificationCodeRoute`
(→ `/api/auth/resend-code`, no equivalent found), `ChangePasswordRoute`
(→ `/api/auth/change-password`; real endpoint is `POST /api/account/password`),
`CheckTenantSlugRoute` (→ `/api/auth/check-tenant-slug/{slug}`, no equivalent
found). Any platform with these features enabled is calling a 404. These
routes are deliberately left WITHOUT a `response:` DTO — a fabricated typed
contract for an endpoint that doesn't exist would be worse than none.
Also found: `UpdateMembershipRoute` calls `ExternalAuthServiceClient::updateMembership()`,
a method that was already removed from that client class — this route is
dead code that fatals if ever invoked (it isn't reachable through any
documented feature-toggle path). See the `KNOWN BUG` comments at each call
site in `ExternalAuthRoutes.php`/`DefaultTenantRouteProvider.php`.

#### 2. `response:`/`request:` DTOs wired into BOTH runtime registration AND `getRouteDefinitions()`

`ExternalAuthRoutes::register()`/`DefaultTenantRouteProvider::register()`
(actual `$router->post()`/`get()` calls) and `...::getRouteDefinitions()`
(the pure-function route list `php stone generate client` consumes when a
platform merges these into its own `routes.php`) now declare the SAME
`group`/`service`/`response` per route — they cannot drift apart, because a
test (`ExternalAuthResponseDtoReflectionTest`) asserts both paths agree.

**Breaking, `getRouteDefinitions()` return shape:** `ExternalAuthRoutes`,
`DefaultTenantRouteProvider`, `SubscriptionRoutes`, and (new)
`AnalyticsRoutes::getRouteDefinitions()` now return the full array-config
format (`['handler' => X::class, 'group' => ..., 'response' => ..., ...]`)
per route instead of a bare `X::class` string. `Router::normalizeRouteConfig()`
already accepts both forms, so a platform merging these via
`array_merge($routes[$method] ?? [], ExternalAuthRoutes::getRouteDefinitions($opts)[$method] ?? [])`
into its own `routes.php` keeps working unchanged. A platform reading the
return value directly and assuming a bare string (e.g. `is_string($route)`,
`new $routes[...]`) will break — no such usage exists on the platforms today
(these framework routes were never previously merged into any platform's
`routes.php` in typed form; `getRouteDefinitions()` existed but emitted
routes with no `group`, which would have hard-errored `assertGroupDeclared()`
the moment a platform tried to use it for client-gen).

`ProfileRoute`'s `/me` registration now conditionally declares
`response: ProfileResponseDto::class` ONLY when both `roles_resolver` and
`tenants_resolver` are configured — mirroring the exact runtime branch
`ProfileRoute::process()` takes (api-token-model vs. raw-proxy fallback), so
the declared contract never lies about which shape is actually returned.

#### 3. Request-DTO reflection in `cli/generate-client.php` (the framework gap the task called out)

A route may now declare `request: SomeDto::class` (mirrors `response:`
exactly — same `reflectDto()` machinery, recursive/deduped/cycle-safe). The
generated TypeScript method's body parameter is typed to that DTO instead of
`T.ApiRequestBody` (`Record<string, unknown> | unknown[] | null`). Only
meaningful on POST/PUT/PATCH/DELETE — ignored on GET. `request` propagates
through `RouteEntry`, `Router::get()/post()/addRoute()`,
`Router::normalizeRouteConfig()`, and `Router::getRouteMeta()`, alongside the
existing `response` plumbing.

#### 4. Opt-in hard gate for typed contracts (`--strict-types` / `STONE_CLIENT_GEN_STRICT_TYPES`)

Every includable, non-streaming route missing a `response:` DTO (any method)
or a `request:` DTO (POST/PUT/PATCH/DELETE only) is now reported by
`typedContractViolations()`. Default behavior (env var unset, no CLI flag) —
**unchanged**: a `WARNING` block listing every gap, generation proceeds with
the `ApiResponse`/`ApiRequestBody` (`unknown`) fallback, byte-identical
output to pre-9.6.0 for every platform that hasn't opted in
(confirmed — all pre-existing generator tests pass unmodified). Set
`--strict-types` on the CLI invocation, or `STONE_CLIENT_GEN_STRICT_TYPES=1`
in the platform's own environment, to turn every gap into a hard failure
(`exit(1)`, nothing written) instead. This is deliberately NOT the new
default — it ships to every consuming platform via composer immediately, and
most platforms have zero typed routes today; forcing the gate on them would
brick `php stone generate client` platform-wide. A platform that has typed its
own routes can turn it on today; others adopt it as they type their own routes.

#### 5. Webhook persist-raw + alert + quarantine module (`StoneScriptPHP\Webhooks\WebhookQuarantine`)

New module for the one place a webhook route is allowed to stay untyped: the
raw third-party envelope, before its signature is verified. Once verified,
if the payload then fails to match the typed contract the route expects
(missing/malformed required fields), the route calls
`WebhookQuarantine::quarantine()` instead of silently proceeding with
defaulted values OR just `error_log()`-ing and dropping the event. It:
persists the raw envelope (headers + payload, secrets redacted) to a new
`webhook_quarantine` table; raises a `log_alert()`; never throws (a
persist-step failure escalates to `log_emergency()` instead of propagating —
this is the last line of defense for a payment-path event). Schema:
`src/Webhooks/Schema/{tables,functions}/` (idempotent — `CREATE TABLE IF NOT
EXISTS`/`CREATE OR REPLACE FUNCTION`, no destructive DDL), installed the same
way as `SubscriptionRoutes`/`AnalyticsRoutes::getSchemaFiles()`.

Wired into `PostRazorpayWebhookRoute` (previously the only real
non-`ExternalAuth` webhook route in the framework) at three points that used
to silently-absorb: (a) signature-verified-but-non-JSON body, (b)
`payment.captured` entity missing required `id`/`amount`/`email` fields
(previously defaulted to `'unknown'`/`0` and proceeded — a payment-path
correctness hazard), (c) a verified payment with no matching subscription
(previously a bare `error_log("MANUAL ACTIVATION NEEDED...")`, now also
quarantined so it's actionable instead of buried in logs).

#### Tests

47 new tests (882 total, up from 835 — full suite green): DTO reflection for
every new framework DTO class (`ExternalAuthResponseDtoReflectionTest`),
request-DTO reflection + `typedContractViolations()` + `Router` `request:`
plumbing (`ClientGeneratorRequestDtoAndStrictGateTest`), `WebhookQuarantine`'s
never-throws contract + schema-file integrity
(`WebhookQuarantineTest`), and `PostRazorpayWebhookRoute`'s three new
contract-violation branches (`PostRazorpayWebhookRouteQuarantineTest`).
One pre-existing test (`TenantRouteProviderSeamTest`) updated for the
`getRouteDefinitions()` array-format change (§2).

### Integration steps for consuming platforms once this is published

1. `composer update progalaxyelabs/stonescriptphp` (or `composer require
   progalaxyelabs/stonescriptphp:^9.6.0`).
2. If your `routes.php` calls `ExternalAuthRoutes::getRouteDefinitions()` /
   `SubscriptionRoutes::getRouteDefinitions()` / `AnalyticsRoutes::getRouteDefinitions()`
   and reads the returned per-route VALUE directly (rather than only passing
   it through `array_merge(...)` into the array your own `loadRoutes()`
   consumes), update that code for the new array-config shape — see §2 above.
   If you only merge-and-forget (the documented pattern), no change needed.
3. Run `php stone generate client <service>` and diff the output — routes
   whose framework definitions you merge in now get typed responses
   automatically (fewer `unknown` fallbacks in your generated client).
4. To turn on the hard gate for YOUR OWN typed routes:
   `STONE_CLIENT_GEN_STRICT_TYPES=1 php stone generate client <service>` (or
   `--strict-types`). Expect it to fail loudly on every route you haven't
   typed yet — that's the point; type them, or leave the gate off until you
   have.
5. If you use `password_reset`/`verify_email`/`resend_code`/`change_password`/
   `check_slug` features of `ExternalAuthRoutes`: read the KNOWN BUG note in
   §1 above before relying on them — cross-check against the live auth
   service's route table, they may be 404ing today.
6. If you have your own webhook route(s), consider adopting
   `StoneScriptPHP\Webhooks\WebhookQuarantine` — copy/symlink its schema
   files (`WebhookQuarantine::getSchemaFiles()`) the same way you already do
   for `SubscriptionRoutes`/`AnalyticsRoutes`, then call `::quarantine()` at
   your own contract-violation points.

## [9.5.0] - 2026-08-17

### Security — cross-platform identity/API token now rejected (`platform_code` enforcement)

In a deployment where multiple platforms share one auth issuer, every
signature/issuer/expiry-valid auth or API token is cryptographically valid
at every platform on that issuer — `platform_code` (the claim recording
which platform a token was minted for) was carried on every token but never
compared to the serving platform's own configured code. A token minted at
platform A could therefore be presented to platform B's
identity-token-authenticated routes and be accepted as if it had been minted
there, letting an identity provision a tenant, exchange for a tenant-scoped
API token, or accept an invitation on a platform it never registered with.

Added `StoneScriptPHP\Auth\PlatformCodeGuard`, a single shared rule now
enforced by every identity/API-token-authenticated `ExternalAuth` route
(`ProvisionTenantRoute`, `ExchangeRoute`, `SelectTenantRoute`,
`MembershipsRoute`, `UpdateMembershipRoute`, `ChangePasswordRoute`,
`ProfileRoute`) and by `InvitationCompletionService::complete()` (accept-invite):

- Token `platform_code` matches this server's configured `PLATFORM_CODE` →
  admitted, unchanged behavior.
- Token `platform_code` present but does not match → rejected, `403
  wrong_platform`, before any write.
- Token missing/empty `platform_code` claim while `PLATFORM_CODE` IS
  configured → rejected (fail closed) — an unprovable token is never treated
  as trustworthy. Real tokens issued by the shared auth service always carry
  this claim; only a forged/hand-crafted token would hit this path.
- `PLATFORM_CODE` not configured on this server at all → the check is
  skipped (fail open) so unconfigured/T1 deployments are not broken by this
  release, but a warning is logged on every request that takes this branch —
  set `PLATFORM_CODE` to close the gap.

Public routes that never consume a Bearer identity/API token
(`login`, `register`, `logout`, `refresh-token`, `forgot-password`,
`reset-password`, `verify-email`, `resend-code`, `oauth/*`,
`check-tenant-slug`, `health`) are credential- or state-based, not
token-based, and are unaffected.

Backward compatible for same-platform traffic on any deployment that already
sets `PLATFORM_CODE` — no route signature, config option, or response shape
changed. `9.5.0` rather than a patch release because deployments that DO set
`PLATFORM_CODE` will now see previously-accepted cross-platform requests
rejected, which is the intended fix but is nonetheless a behavior change
worth a minor version bump.

### Fixed — `is_tenant_owner` was never sent on tenant creation, defaulting every creator to non-owner

`ProvisionTenantRoute::process()` builds the `$data` array it sends to
`ExternalAuthServiceClient::createMembership()` on the tenant-creation path,
but never set `is_tenant_owner` on it — despite a comment on the sibling
`createMembershipForInvite()` method already (incorrectly) claiming this
route "sends an explicit structural `is_tenant_owner: true`". It never did.
Auth accepts and threads this field, defaulting to `false` when the key is
absent, so every single tenant CREATOR silently came out as a non-owner
membership — confirmed in production (35/36 live memberships had
`is_tenant_owner=false`, including tenant creators).

- `ProvisionTenantRoute::process()` now sends `is_tenant_owner: true`
  explicitly — the identity provisioning a brand-new tenant is that tenant's
  owner, structurally, by construction.
- `ExternalAuthServiceClient::createMembershipForInvite()` (the accept-invite
  path) no longer relies on an implicit auth-side default either — it now
  sends an explicit `is_tenant_owner: false` (previously it `unset()` the key
  and leaned on auth defaulting it, which happened to be the right value but
  was never stated). Every create-membership call now carries an explicit
  boolean on both paths — never an implicit default on either.

No auth-service change required — the internal create-membership handler
already read and threaded this field; the framework was simply never sending
it on the path that mattered.

## [9.4.0] - 2026-08-13

### Added — opt-in per-route client-side fetch timeout (`client_timeout_ms`)

Every generated `fetch()` call in `cli/generate-client.php`'s output was previously
UNBOUNDED — no timeout at all, relying entirely on the browser's own (effectively
unlimited) default. Found live investigating a downstream platform's `provision-tenant`:
the route genuinely takes 4.2-5.0s (it creates a whole tenant database + deploys its
schema via the gateway), and a caller with a shorter expectation of its own gave up
mid-request — the server had no idea and completed successfully 2.8s later, and the
caller's retry then collided with the framework's existing-tenant guard (409).

A route can now declare `'client_timeout_ms' => 20000` in `routes.php` (mirrors the
existing `access:` per-route pattern) to get an explicit, generous bound on its
generated client call instead of silently inheriting "however long the caller feels
like waiting." Deliberately per-route, not a global default — a blanket timeout
would risk prematurely aborting some other route's differently-slow endpoint this
change has no visibility into. Routes that don't set it keep today's unbounded
behavior, byte-identical to every client generated before this feature.

- `HttpRequestOptions.timeoutMs` (generated `http.ts`) — wires `AbortSignal.timeout()`
  into the fetch call; a timeout abort now throws a distinguishable `ApiError` (code
  `request_timeout`) instead of the generic "Network error — check your connection",
  since a client-side timeout is not the same failure as an actual network drop (the
  server may still be working).
- `RouteEntry::$clientTimeoutMs` / `Router::addRoute()` / `Router::getRouteMeta()`
  thread the value from `routes.php` through to the generator — same plumbing path
  as `access`.
- Tests: `tests/Unit/ClientGeneratorTimeoutMsTest.php` (call-site emission, combined
  with `access:`, timeout-only, and the byte-identical-default regression guard).

## [9.3.0] - 2026-08-12

### Fixed — `php stone generate client` hard-aborted for T3 platforms with an `access:authentication`/`public` route

v9.1.0 made `access: authentication`/`public` routes includable in a service
that would otherwise be entirely excluded (the A3 infra/webhook carve-out) —
real identity-scoped tier-2 endpoints like `provision-tenant` get tagged
`service: 'infra'` purely because they don't belong to a specific business
service, not because they're tenant-scoped. But that feature's own test
suite generated exclusively with `--tenancy=T2`, so it never exercised the
interaction with the v4.7 `assertT3RoutesCarryTenantPrefix()` guard: on a
real T3 (URL-tenant) platform, declaring `access: authentication` on an
infra-tagged route made it newly INCLUDED in that guard's route set — and an
identity-scoped route structurally cannot carry a `/{service}/tenant/{id}`
URL prefix (there's no tenant yet, that's the entire point of a route like
provision-tenant), so the guard flagged it as a false positive and aborted
generation entirely for that service. Found live on a downstream T3 platform
regenerating its client after the 9.1.0/9.2.0 upgrade.

`routeIsTenantUrlExempt()` (`access: authentication|public`) is now the
single shared predicate both the guard and the URL-template builder key off:
exempt routes skip the guard AND don't get `${this.t}` prepended to their
URL — skipping only the guard without also fixing the template builder would
have reintroduced the exact doubled-URL 404 bug the guard exists to prevent,
just silently instead of loudly. Genuinely tenant-scoped routes missing
their prefix are still caught exactly as before (regression-tested).

## [9.2.0] - 2026-08-12

### Fixed — `ProvisionTenantRoute`: `before_provision` hook was dead code whenever a provisioner was set

`process()`'s provisioning step used to be `if ($isReplay) {} elseif ($provisioner)
{} elseif ($hook) {}` — mutually exclusive. Every real platform uses a
`TenantProvisioner`, so `before_provision` (the seam for merging extra,
platform-specific fields into `$data` before it reaches the provisioner's
`seedData()`) was unreachable for anyone who actually needed it; it only ever
ran for the legacy no-provisioner path. This mattered specifically for a
platform that **composes** this route — holding its own `IRouteHandler` that
builds `new ProvisionTenantRoute(...)` and delegates to `process()` instead of
duplicating the whole method to get its own extra fields (e.g. a
platform-specific `state_id`/`biz_type`) into the provisioner. Now the hook
runs first (when present) to augment `$data`, then the provisioner runs on the
augmented data — both, in sequence, not either/or. A platform that never sets
both is unaffected; this only enables a combination that was previously
silently ignored.

### Fixed — `ProvisionTenantRoute`: OAuth promote failure only detected via thrown exceptions, not response body

`ExternalAuthServiceClient`/`AuthServiceClient::executeCurl()` only throws on a
non-2xx HTTP status — it never inspects the response body. A `promoteOAuthConnection()`
call that legitimately returns HTTP 200 with `{success: false, message: '...'}`
(a real, defensible shape for a bad/expired `oauth_state` — not hypothetical; a
downstream platform's own hand-rolled version of this call already guarded
against it) was silently treated as success, provisioning a tenant with an
orphaned OAuth connection (the identity can't log in via that provider next
time). `process()` now also checks the response body's `success` field, not
just whether the call threw.

## [9.1.0] - 2026-08-12

### Changed — `ProvisionTenantRoute` existing-tenant guard now compares `tenant_name` before replaying

Refines the existing-tenant guard shipped in 9.0.0: that release replayed an
existing tenant purely because the identity had ANY membership, without
checking whether the submitted name matched the existing one. An identity
that already owns "Acme Store" and submits "Globex Shop" is not retrying
a request; silently logging them into Acme Store with no indication Globex
Shop was never created is worse than an explicit error.

`findExistingTenantId()` (returned only a `tenant_id`) is now
`findExistingMembership()` (returns `tenant_id` + `tenant_name` — both
already present on every row `ExternalAuthServiceClient::getMemberships()`
returns per the auth contract's `MembershipObject`, so this needed no extra network
round trip). The existing membership's `tenant_name` is now compared against
the current request's `tenant_name`, normalized (trim + casefold, so trivial
whitespace/case drift between two rapid-fire submits of a genuine retry
doesn't false-409):

- Same name → genuine retry → replay the existing tenant (200), as in 9.0.0.
- Different name → NOT a retry → 409 `tenant_already_exists`, matching the
  exact error code downstream platforms independently converged on for this
  same "one identity, one tenant" business rule.

`allow_additional_tenant=true` still bypasses this entire guard unchanged.

### Added — access-aware token selection in the generated TypeScript client

`RouteAccess` (`public | authentication | authorization`, since 6.2.0,
enforced at runtime by `AccessTokenMiddleware`) was invisible to
`php stone generate client` — every generated method attached whatever the
`TokenStore`'s single API-token slot held, regardless of what the route
actually required. A route declaring `access: RouteAccess::AUTHENTICATION`
(e.g. `provision-tenant`, which runs *before* a tenant-scoped API token
exists) had no way to get the right token from a generated client at all;
downstream platforms independently hand-rolled raw-`fetch` bypasses for
exactly this gap.

The generator now reads each route's `access` value and threads it through
to the generated call site as a `tokenMode` option:

- `authorization` (default, unset routes unchanged) → the API token, exactly
  as before — **every existing generated client is byte-identical for this
  case**, confirmed by the full existing test suite passing unmodified.
- `authentication` → the identity/auth token, via a new
  `TokenStore.getAuthToken()` reading `ssp_auth_access_token` (the same key
  `ngx-stonescriptphp-client`'s `AuthService` already writes — no new storage
  convention).
- `public` → no `Authorization` header at all, even if a token happens to be
  in storage (previously every generated call attached whatever existed,
  regardless of the route's actual requirement).

The built-in 401 refresh-and-retry cycle (`MinimalHttp`) is now scoped to
`authorization` calls only — a 401 on an `authentication`/`public` call
surfaces directly as an `ApiError` instead of attempting an API-token
refresh unrelated to the credential that was actually sent.

Also: routes tagged `service: 'infra'`/`'webhook'` (unconditionally excluded
from generation, A3) are no longer excluded when they declare
`access: authentication` — 'infra' was designed for genuinely
unauthenticated infrastructure probes (health, JWKS), which never plausibly
need an identity token; real identity-scoped endpoints like
`provision-tenant` get registered under `service: 'infra'` too purely
because they don't belong to a specific portal/admin business service, and
that tagging choice should not also make them permanently ungeneratable.

## [9.0.0] - 2026-08-12

### Changed — BREAKING: `ProvisionTenantRoute` — `tenant_name` is now the only accepted field name

`store_name` has been removed entirely. the auth contract has always named
`tenant_name` as the canonical field; `store_name` was never part of any spec
and had silently caused real-world field-name mismatches downstream (a
spec-compliant client sending `tenant_name` got a blank tenant name, since
the framework's reflection-based property injection drops unmatched input
keys with no error). `tenant_name` is now `required` in `validation_rules()`
— same enforcement as `idempotency_key`, checked by the router before
`process()` ever runs.

**Migration:** any caller still sending `store_name` must switch to
`tenant_name`. Zero known live traffic depends on the old field name (this
route's current platforms callers have no frontend code exercising it at all,
confirmed by a repo-wide search).

### Changed — BREAKING: `ProvisionTenantRoute` now guards against duplicate-tenant creation by default

Previously, `generateUuid()` + `provisioner->provision()` ran unconditionally
on every call — a double-click or network retry silently provisioned a
brand-new, orphaned tenant database every time, even though the auth-layer
`idempotency_key` handling correctly deduplicated the resulting membership
row. Two independent downstream platforms hit this in production and each
built their own guard around it. This release generalizes that pattern into
the framework: before provisioning, the route now checks whether the calling
identity already has a membership on this platform
(`findExistingTenantId()`), and if so, replays that existing tenant instead
of creating a new one.

**This changes default behavior** for any platform whose provisioning flow
relies on always creating a brand-new tenant regardless of existing
memberships (e.g. a deliberate "create another organization" flow). Set the
new `allow_additional_tenant = true` request field to restore the old
unconditional-create behavior for that call. The guard fails open on any
lookup error — it's a best-effort optimization against wasted provisioning,
not a security boundary.

### Added — `ExternalAuthConfig::$provisionTenantRouteClass`

Lets a platform substitute its own `ProvisionTenantRoute` subclass — set
`provision_tenant_route_class` (a plain class-name string) in the options
passed to `ExternalAuthRoutes::register()`. `DefaultTenantRouteProvider`
builds whichever class this names (defaulting to the framework's own
`ProvisionTenantRoute`) using the same constructor-injection pattern
`StoneScriptPHP\Auth\AuthRoutes` already uses for `RefreshRoute`. Previously,
a platform-registered subclass in its own `routes.php` would fatal — the
router's bare `new $handlerClass()` construction has no way to satisfy
`ProvisionTenantRoute`'s required constructor arguments, and it's also
chronologically impossible to work around from `routes.php` itself (that
file's route array is evaluated before `ExternalAuthRoutes::register()` ever
builds those arguments). `mintProvisionApiToken()`, `slugify()`,
`generateUuid()`, and the new `findExistingTenantId()` are now `protected`
(previously `private`/nonexistent) so a subclass can override just the piece
it needs.

### Added — `ExternalAuthServiceClient::promoteOAuthConnection()` + `ProvisionTenantRoute` `oauth_state` support

Commits an OAuth connection linkage (`POST /api/oauth/promote`) for platforms
whose signup flow does OAuth confirm-signup followed by tenant provisioning.
Pass `oauth_state` on the provision-tenant request; the route calls promote
before provisioning and fails loud (500, no tenant created) if it fails —
an unpromoted connection would otherwise orphan the identity's ability to
log in via that provider again.

### Added — `php stone generate android-server`

New generator (`cli/generate-android-server.php`) that produces an
offline-embeddable `android-server/` tree from a platform's real `src/` —
routes.php policy-transformed to exclude admin/auth-provisioning routes, a
`schema-manifest.json` for an on-device schema-bringup driver, and an offline
`.env` profile (`DB_MODE=pgandroid`). Fixed two CLI-wiring bugs that made it
unreachable via `php stone generate android-server` (both confirmed via a
real subprocess run, not just code review): the top-level `stone` script
unconditionally stripped the generate subcommand token before it could reach
`cli/generate-dispatcher.php`'s own subcommand lookup, and that dispatcher
then resolved its generator file path against the wrong base directory in
vendor-installed mode.

### Fixed — generated `TokenStore` didn't work in single-token mode

In single-token mode, `ngx-stonescriptphp-client`'s `TokenService` aliases
the API token under the auth-token storage key instead of writing a separate
one — the generated `TokenStore` (`php stone generate client`) had no
fallback for that alias, so `get()` always returned `null` and every
business-API request went out with no `Authorization` header. Fixed with a
priority-ordered fallback chain (session api-token -> local api-token ->
local auth-token alias) that is correct regardless of which tenancy mode a
given platform runs.

### Fixed — DB_MODE-aware gateway-tenant-routing guards

`GatewayTenantMiddleware`, `SubscriptionMiddleware`, and
`StoreAccessMiddleware` each called gateway-only operations
(`Database::getGatewayClient()->setTenantId()`, a subscription-status check)
unconditionally — every authenticated request under `DB_MODE=direct` or
`DB_MODE=pgandroid` threw. Added `Database::isGatewayMode()` and gated all
three call sites behind it; each now cleanly skips the gateway-specific
operation (there is no "route to a different physical tenant database"
concept outside gateway mode) and proceeds normally instead of throwing.

## [8.0.0] - 2026-08-12

### Changed — BREAKING: "Passport"/"Card" jargon renamed to "Auth"/"API token"

The framework used "Passport" (the identity-level JWT issued by the central
auth service) and "Card" (the platform-level JWT minted by exchanging a
passport for tenant+role context) as internal naming throughout the auth
layer. Renamed to plain, direct terminology across the public surface:

- `HybridCardJwtHandler` -> `HybridApiTokenJwtHandler`
- `RequireCardMiddleware` -> `RequireApiTokenMiddleware`
- `TokenExchangeService::exchangeCard()` -> `exchangeApiToken()`
- `TokenExchangeService::validateAndExchangeCard()` -> `validateAndExchangeApiToken()`
- `ExchangeRoute::signCard()` -> `signApiToken()`
- `ProvisionTenantRoute::mintProvisionCard()` -> `mintProvisionApiToken()`
- `InvitationCompletionService::mintCard()` -> `mintApiToken()`
- `AuthenticatedUser::isCard()` -> `isApiToken()`
- `ProfileRoute::cardModelResponse()` -> `apiTokenModelResponse()`
- `InvitationException::INVALID_PASSPORT` -> `INVALID_AUTH_TOKEN` (constant
  name only — the wire-level error code string is unchanged)
- **Config key**: `Application::run(['require_card' => [...]])` ->
  `require_api_token`. Any platform's own `config/auth.php` setting
  `require_card` must be updated to `require_api_token` or the middleware
  silently stops being wired (the old key is simply unread, not an error —
  see the migration note at `src/Application.php`'s `run()` method).

Companion libraries `@progalaxyelabs/ngx-stonescriptphp-client` and
`@progalaxyelabs/stonescriptphp-client-core` received the equivalent rename
(`exchangeForCard()` -> `exchangeForApiToken()`, token-storage accessors
`*IdentityAccessToken` -> `*AuthAccessToken`, etc.) as major releases of
their own, on the same day — upgrade all three together.

**Deliberately left unchanged** (wire-level contract, not internal naming):
the JWT's own `token_type` claim still stamps the literal string `"card"`,
and `InvitationCompletionService`'s `platformConfig['card']` config key /
`mode: 'card'` response value are untouched — changing values that cross the
wire is a separate, larger compatibility decision from renaming internal
identifiers, and out of scope for this release.

### Added — pluggable DB transport mode (DB_MODE = gateway | direct | pgandroid)

`src/Database.php`'s `_fn()` used to hardcode `GatewayClient::callFunction()` —
gateway was the only possible transport. Extracted a `DbTransport` interface
(`src/Db/DbTransport.php`, core method `callFunction(string $fn, array
$params): array`) with three implementations:

- `GatewayTransport` — wraps the existing `GatewayClient`, behavior-identical
  to before this change (same validation, same error messages, same
  `GatewayException` propagation — `Database::_fn()`'s existing
  `catch(GatewayException)` handling is completely untouched).
- `DirectTransport` — (re)introduced: talks to PostgreSQL directly via PDO
  (`SELECT * FROM fn($1, ...)`), env `DB_HOST`/`DB_PORT`/`DB_NAME`/`DB_USER`/
  `DB_PASSWORD`. Needs `ext-pdo_pgsql`. Reuses the framework's existing (and,
  until now, dormant) `StoneScriptPHP\Database\DbConnectionPool` for
  connection reuse.
- `PgandroidTransport` — new: dispatches to on-device PostgreSQL via the
  android-server C++ embed host's bridge function `androidserver_db_exec(string
  $fn, string $params_json): string /* JSON */`. No PHP PG extension involved
  — the bridge is mockable in unit tests without a device.

Selected via `Env::$DB_MODE` (`gateway` | `direct` | `pgandroid`, default
`gateway`), validated fail-loud at boot on an unrecognized value. `DB_MODE`
unset/`gateway` is byte-identical to pre-refactor behavior — zero change for
the 8 live platforms that ride it today. `DbTransportException` generalizes
the "connection failure -> 503 `TenantDatabaseUnavailableException`" mapping
`GatewayException`'s `connection_failed` already had, so `direct`/`pgandroid`
get the same behavior without a parallel error-handling path.

Route handlers and generated model wrappers are unaffected — they only ever
call `Database::fn($name, $params)`; the transport underneath is invisible to
them.

## [7.6.1] - 2026-07-31

### Fixed — require-dev `symfony/mailer` demanded PHP 8.4+, platforms runs PHP 8.3

The framework's own `require-dev.symfony/mailer` was pinned to `^8.1`, which
(per Symfony's version train) needs PHP >=8.4.1. The whole platforms runs
`php:8.3-fpm-bookworm`. `require-dev` isn't transitive, so this never broke a
consuming platform directly — but the framework's own dev/test docs are the
reference platforms copy from when they add the Mailpit dev-mail path (see
`MailpitMailer.php` DEPENDENCY NOTE), and `^8.1` was the wrong value to copy:
any platform that did locked a `symfony/mailer`
version requiring PHP 8.4+ into its OWN `require`, which then fatals on boot
under the platforms's actual PHP 8.3 runtime — worse, this reproduces on ANY
machine whose local PHP happens to be 8.4+ (this workstation runs PHP 8.4.11),
since without a `config.platform.php` floor, Composer resolves against
whatever PHP is running `composer update`, not the target runtime.

Changed `require-dev.symfony/mailer` from `^8.1` to `^7.0` — Symfony 7.x
supports PHP 8.2 through 8.4+ with no upper bound, so this is unconditionally
safe to resolve on any machine (dev laptop or CI) without needing a platform
pin. This is the same constraint some platforms already carry in
their own composer.json as a local workaround; the framework's own reference
now matches so future platforms copy the right value.

No `require` (production) dependency changed — this is a require-dev-only fix
with zero autoload/runtime impact for platforms that don't touch email.

## [7.6.0] - 2026-07-28

### Fixed — invitation acceptance: unrecoverable token burn + guaranteed failure for tenanted invitees

`InvitationCompletionService::complete()` had two defects that, together, made
invitation acceptance fail permanently for the most common class of invitee.
Both are fixed. **No platform code changes are required to benefit.**

**1. Missing `idempotency_key` on the auth membership call (step 8).**
Auth's `auth_register_account` refuses to create a membership when the identity
already belongs to a *different* tenant on the same platform and no
`idempotency_key` is supplied — it returns `tenant_already_exists` (409), which
surfaced here as `MEMBERSHIP_FAILED` (502). Accepting an invitation is exactly
that shape: the invitee joins the **inviter's** tenant, which is by definition
not their own. Any platform that auto-provisions a personal workspace at signup
(the common pattern) therefore broke for **every** invitee who had ever signed
in before accepting.

Step 8 now sends a stable `idempotency_key` derived from the invitation id
(`'invite:' . $invitation->id`), so auth dedupes on retry and replays the
existing membership instead of creating a duplicate. Distinct invitations still
produce distinct keys, so genuine multi-tenant membership is unaffected.

**2. `markAccepted()` ran before the only step that can fail.**
Because `markAccepted()` spends a single-use token, a step-8 failure left the
invitation permanently `status='accepted'` with **no membership granted**. The
invitee could not retry (`invite_already_used`), and the only recovery was a
manual DB edit or re-issuing the invitation. Combined with (1), this was not a
rare edge case — it was the default outcome.

`markAccepted()` is now the **last** operation, after step 8 succeeds, making a
failed accept safely retryable. The inverse risk (membership created in auth but
the invitation left `pending` if the final mark fails) is strictly preferable:
re-accepting is idempotent — auth replays on the stable key, and the platform's
own membership writer in step 6 is already required to be idempotent — whereas a
burnt token is not recoverable in-band at all.

**Found live in production**, where an invited customer's accept 502'd and
destroyed the invitation. A unit test was pinning the old ordering as correct
(`expects($this->once())->method('markAccepted')` in the step-8-failure case); it
now asserts `never()`.

## [7.5.0] - 2026-07-24

### Added — test-domain email routing (Mailpit)

- **`MailerFactory::forRecipient($to)`** picks the email provider per recipient,
  the same way the auth service already routes its OTP mail: a recipient whose
  domain matches `TEST_EMAIL_DOMAIN` (and where Mailpit is configured) is
  delivered to **Mailpit** over plain SMTP; every other address goes to the
  production provider (`MyZeptoMail` / ZeptoMail). Routing is data-driven by the
  recipient address, not a dev/prod flag — so a `@<TEST_EMAIL_DOMAIN>` address is
  captured in Mailpit wherever Mailpit is wired.
- **`MailpitMailer`** — an `EmailInterface` provider that sends via SMTP (no
  auth, no TLS) using `symfony/mailer`. This closes a real gap: previously every
  provider was ZeptoMail-only, so in dev (no ZeptoMail creds) all
  non-OTP email — invites, notifications — was silently skipped and never
  reached Mailpit, even though the auth service's OTP mail did. Now any caller
  that routes through `MailerFactory` gets the same testability OTP mail has.
- New env vars: `TEST_EMAIL_DOMAIN`, `MAILPIT_SMTP_HOST`, `MAILPIT_SMTP_PORT`.

  **Dependency note:** `symfony/mailer` is a **require-dev** dependency, so the
  Mailpit path is a dev/test feature by default — `MailpitMailer::isConfigured()`
  checks `class_exists()` and returns false when the library is absent, so a prod
  `--no-dev` build falls back to ZeptoMail and never touches it. Two follow-ons:
  (1) `require-dev` is **not transitive** — a platform depending on this
  framework does not inherit `symfony/mailer`; a consuming platform that wants
  the Mailpit dev path must add `symfony/mailer` to **its own** `require-dev`.
  (2) To route test addresses to Mailpit in production too (as auth does),
  promote `symfony/mailer` to `require` and set `MAILPIT_SMTP_*` in prod.

  Callers that did `new MyZeptoMail()` directly (notably the `invitations`
  scaffold's email step) should switch to `MailerFactory::forRecipient($to)` so
  their mail becomes Mailpit-testable.

## [7.4.1] - 2026-07-24

### Fixed

- **`TenantGovernanceResolver` now forces MAIN-DB gateway context** for its
  `get_identity_tenant_memberships` / `resolve_role_id` calls. Those functions
  live in the platform's main DB, but the resolvers run inside the exchange
  flow, which can carry a non-null tenant context (a prior tenant-scoped call
  on the same PHP-FPM worker, or T3 tenant-URL middleware). Without pinning the
  context to null, the gateway routed the call to a tenant DB where the
  function doesn't exist — surfacing as `function ...(unknown) does not exist`
  and a 500 in `tenants_resolver` on the very first real exchange. Both
  resolvers now route through a `queryMainDb()` helper that pins tenant context
  to null and restores it (best-effort, and separate from the query itself so
  fake-mode unit tests still work). Found while integrating the first consuming
  platform. A platform that had already hand-rolled its resolver to force main
  context is unaffected.

## [7.4.0] - 2026-07-24

**Platform-owned tenant governance — the replacement for the role data 7.3.0
took out of auth.** The 7.3.0 release correctly removed role/RBAC data
from the auth service, but left a gap: nothing gave platforms a durable,
cross-tenant-queryable membership ledger of their own to put in its place.
This release ships that primitive, once, in the framework — so no platform
hand-rolls it (and diverges) again.

### Added

- **`php stone generate tenant-governance`** — scaffolds a platform-owned
  `tenant_memberships` table (in the platform's OWN main DB — never auth,
  never a per-tenant DB), a creator-immutability trigger, and fourteen SQL
  functions (twelve public + two internal helpers) with `php stone generate
  model` wrappers for the public ones, plus an optional
  `config/tenant-governance.php` display-name enricher hook. Detects the
  nested `src/postgresql/main/postgresql/` layout real platforms use and
  places files there, else falls back to the flat layout. Deliberately
  registers NO HTTP routes — promote/demote/invite endpoints are
  platform-specific. Mirrors the existing
  `php stone generate invitations` precedent (scaffold into the consuming
  repo; the platform owns and edits from there).
- **`StoneScriptPHP\Auth\TenantGovernance\TenantGovernanceResolver`** — a
  framework-shipped default implementation of the `tenants_resolver` /
  `roles_resolver` closures `ExchangeRoute` expects. Reads the platform's own
  governance ledger (`get_identity_tenant_memberships` / `resolve_role_id`)
  with zero dependency on auth's membership response beyond the identity id.
  Wire it into `config/auth.php` in two lines; pass an optional enricher
  closure for human-readable tenant names in `available_tenants`.

### Governance model

- Tiered flags per identity × tenant: `is_tenant_creator` (permanent
  provenance marker, row never hard-deletable — DB-trigger enforced),
  `is_tenant_owner` (many allowed, transferable, a tenant must always keep
  ≥1 active owner — race-safe via `FOR UPDATE` owner-row locking),
  `is_tenant_admin` (manages member↔admin, peer-demotable), plain member
  baseline. `job_role` is a fully separate, non-permission dimension.
- `remove_member` is a **soft delete** (`status='removed'`, distinct from
  `suspended`); the creator can be suspended but never removed. A later
  `add_member` reactivates a removed row rather than duplicating it.
- Every mutation returns a typed `{error: ...}` on a business-rule violation
  (`cannot_demote_last_owner`, `cannot_remove_tenant_creator`, ...), never a
  bare 5xx.

## [7.3.0] - 2026-07-23

**Framework-side half of "roles belong to the platform, not auth."**
The external auth service's `tenant_memberships.role`/`.roles` columns
and every endpoint that read/wrote them are being removed on that side (a
contract both sides are built against). This release makes the framework match. The card-issuing
path (`ExchangeRoute`, `TokenExchangeService::exchangeCard()`, `ProfileRoute`)
required NO change — it already sourced the card's role exclusively from the
platform's own `roles_resolver`, never from auth.

### Removed

- `ExternalAuthServiceClient::inviteMember()` / `::updateMembership()` —
  both called auth endpoints that no longer exist (`POST /api/auth/invite`,
  removed 2026-07-21; `PUT /api/memberships/:id`, removed as part of this
  release — it was the one user-curlable membership mutation, authenticated by a bare
  passport with no `X-Platform-Secret`). Unlike `acceptInvite()` (kept,
  `@deprecated`, for SemVer compatibility), these two are deleted outright —
  nothing about them was worth preserving a permanently-failing stub for.

### Added

- `ExternalAuthServiceClient::createMembership()` now documents (and passes
  through) an optional `is_tenant_owner` field — set `true` only when the
  call is creating a brand-new tenant. It's set once, at creation, and there
  is no update path for it.
- `ExternalAuthServiceClient::setMembershipStatus()` — wraps the new
  `PUT /api/internal/membership-status`. Auth
  refuses to suspend a tenant's owner-membership via a typed
  `{error: "cannot_suspend_tenant_owner"}` response body, not a 5xx —
  callers should inspect the response, not just catch the exception.
  Deciding who may change whose status is entirely the calling platform's
  own RBAC, before this method is invoked — this endpoint deliberately takes
  no `acting_identity_id` parameter.

### Fixed

- `AuthenticatedUser::fromPayload()` no longer falls back to a raw
  `$payload['role']` claim when resolving `role_id`/`user_role`. A
  passport's `role` claim is now always a fixed, neutral sentinel (e.g.
  `"authenticated"`) — it never carries a real application role, and the
  old fallback chain would have silently treated it as one the moment this
  method ran on a passport instead of a card.
- `RequireRoleMiddleware` was checking `$claims['role']`, but no card this
  framework mints has ever carried that claim — cards stamp `role_id`
  (`TokenExchangeService::exchangeCard()`). Every card holder using this
  middleware was unconditionally 403'd regardless of their actual role.
  Now checks `role_id` (falling back to the legacy `user_role` alias).
  Found while working on the change above; not caused by it.

### TypeScript clients (`ngx-stonescriptphp-client` / `stonescriptphp-client-core`)

Released alongside as `stonescriptphp-client-core@3.3.0` /
`ngx-stonescriptphp-client@6.5.0` — see each package's own CHANGELOG.
Summary: `TenantMembership.role` removed (auth's `GET /api/auth/memberships`
no longer returns one, for any plugin); `User.role` is **kept** (used by the
unrelated Model A `StoneScriptPHPAuth` plugin, which reads it from its own
backend) but `ProgalaxyElabsAuth` never populates it anymore;
`TenantSelectedEvent.role` removed along with its two emit sites
(`tenant-select.component.ts`, `tenant-login.component.ts`).

## [7.2.0] - 2026-07-21

**Real, live-breaking fix + new opt-in feature.** The external auth service
removed its invitation system entirely (`POST /api/memberships/invite`,
`POST /api/memberships/accept-invite`, `POST /api/auth/accept-invite`,
`POST /api/internal/invite-member` are gone in every environment as of
2026-07-21). This framework's `invite-member`/`accept-invite` proxy routes
were pointing at those now-dead endpoints for every platform still on
framework defaults.

### Removed — `invite`/`accept_invite` framework defaults

- `DefaultTenantRouteProvider` no longer registers `POST {prefix}/invite-member`
  or `POST {prefix}/accept-invite` — the auth-service endpoints they proxied
  to no longer exist, so there is no configuration under which re-enabling
  them would work.
- `src/Auth/ExternalAuth/Routes/InviteMemberRoute.php` and
  `AcceptInviteRoute.php` deleted.
- `ExternalAuthConfig`'s `invite`/`accept_invite` feature toggles and the
  `after_accept_invite` hook removed (both are now no-ops if still passed).
- `ExternalAuthServiceClient::inviteMember()` / `::acceptInvite()` marked
  `@deprecated` (kept for SemVer compatibility only — always fail at
  runtime now, since the endpoints they call are gone).

### Added — `php stone generate invitations`

- New CLI command scaffolds a platform-owned invitation system (table
  migration, 3 SQL functions + their `php stone generate model` wrappers,
  3 route handlers, a generated repository, `config/invitations.php`) into
  the CONSUMING platform's own repo — same precedent as
  `php stone generate auth:*`. The external auth service owns zero invitation
  data; its only involvement is the pre-existing, unchanged
  `POST /api/internal/create-membership` server-to-server call.
- New framework-shipped `StoneScriptPHP\Auth\Invitations\InvitationCompletionService`
  — the generic, correctness-sensitive accept-invite orchestration (token-hash
  lookup, expiry/status checks, passport JWKS validation, the
  `invite_email_mismatch` guard, the `create-membership` call, T2 card
  minting / T3 passthrough). Ships in the framework so every adopting
  platform gets this correctness for free, without a shared default route
  forcing one role model on every platform.
- New `ExternalAuthServiceClient::createMembershipForInvite()` — thin
  wrapper over the existing `createMembership()` that deliberately never
  sends a `role` key (role authority lives 100% in the platform's own
  `platform_invitations.role`, never in anything auth stores).

## [7.1.2] - 2026-07-18

**Bug fix, backward-compatible.** External-mode tier-2 identity routes now
register with the correct typed access (`authentication`) so the 7.x typed-auth
`AccessTokenMiddleware` admits a passport on them. Required to make an
external/card-model platform actually WORK under 7.x (not just boot) — surfaced
by the first external-mode 7.x adoption in the platforms.

### Fixed — external tier-2 routes were mis-typed as `authorization`

Under 7.0.0's strict typed model, any registered route with no explicit `access`
defaults to `access=authorization` (a card, `purpose=authorization`). But the
framework's own external-auth **tier-2 identity routes** — `GET /me`,
`POST /change-password`, `POST /select-tenant`, `POST /provision-tenant`,
`POST /invite-member`, `GET /memberships`, `PUT /memberships/{id}` — consume a
**passport** (`purpose=authentication`), never a tenant-scoped card. They are
exactly the routes already listed in `ExternalAuthRoutes::protectedPaths()` (the
`RequireCardMiddleware` "no card needed" exemption set). Left at the
`authorization` default, `AccessTokenMiddleware` rejected a valid passport on
them with a 403 purpose-mismatch — e.g. `MembershipsRoute`, which proxies the
bearer straight to the auth service's JWKS-validated `/memberships`, could never
receive the passport it forwards.

- `ExternalAuthRoutes` now registers `/me` and `/change-password` with
  `access: RouteAccess::AUTHENTICATION`.
- `DefaultTenantRouteProvider` now registers `/select-tenant`,
  `/provision-tenant`, `/invite-member`, `/memberships`, `/memberships/{id}`
  with `access: RouteAccess::AUTHENTICATION`.
- Pre-auth/proxy routes (`/login`, `/register`, `/exchange`, `/refresh-token`,
  `/logout`, …) are unchanged — they stay `access=public`.

No behaviour change for platforms below 7.0.0. Regression tests added in
`tests/Unit/TenantRouteProviderSeamTest.php`.

## [7.1.1] - 2026-07-17

**Bug fix, backward-compatible.** `Database::array_to_class_object()` now
correctly hydrates a SQL `NULL` result column to PHP `null` when the target
model property is declared nullable (e.g. `public ?string $token = null;`).

### Fixed — nullable property NULL hydration

Previously, the NULL branch reflected `ReflectionNamedType::allowsNull()` into
a local variable but never used it: any non-`int`/non-`bool` property received
`''` for a `NULL` column regardless of nullability, and non-nullable `int`/
`bool` properties correctly received `0`/`false`. This meant a genuinely-NULL
nullable column (e.g. an optional encrypted-token field) hydrated as an empty
string instead of `null`, so `$row->prop !== null` checks on nullable
properties incorrectly treated an absent value as present — silently passing
`''` into any downstream code that expected either a real value or `null`
(e.g. a decrypt routine, producing a "malformed ciphertext" failure rather
than a clean not-set branch).

- `array_to_class_object()` now checks `$p_type` nullability FIRST in the
  `NULL` branch: nullable properties (of any type) are set to `null`.
  Non-nullable properties keep the exact prior defaults (`int` → `0`,
  `bool` → `false`, everything else → `''`) — no behavior change for
  non-nullable properties.
- Added regression tests: a nullable string property hydrates to `null` for a
  SQL `NULL`; a non-nullable string property still hydrates to `''`; and
  non-nullable `int`/`bool` properties still hydrate to `0`/`false`.

## [7.1.0] - 2026-07-16

**Additive, backward-compatible.** Adds a standalone single-token auth mode for
the standalone + no-tenant cell of the auth matrix (one principal, one signing
key, no exchange). Nothing in the existing two-token (external / multi-tenant)
path changes — the strict `AccessTokenMiddleware` purpose gate, the registrar's
`create()`, and the boot-time wiring assertions are untouched.

### Added — `SingleTokenMiddleware` + `AuthMiddlewareRegistrar::createSingleToken()`

A standalone + no-tenant platform issues ONE login token that is BOTH the
identity (passport) and the API bearer — there is no exchange step and no second
signing authority. The two-token model's strict authn/authz `purpose` equality
gate (a passport, `purpose=authentication`, is rejected 403 on an API route that
requires `authorization`) forces such a platform to hand-roll a redundant
same-key self-exchange purely to flip the `purpose` claim.

- **`SingleTokenMiddleware`** (`src/Auth/Middleware/SingleTokenMiddleware.php`)
  extends `AccessTokenMiddleware` and overrides only the purpose hook: it accepts
  a valid, in-date, correctly-signed access token from the trusted issuer
  REGARDLESS of its `purpose` claim. Every other check — signature, `iss`→key
  selection, `exp`, and `type == access` (a refresh token still can never satisfy
  an access route) — is retained exactly as strict. The identity-token-as-API-bearer
  allowance is a deliberate exception scoped precisely to the standalone +
  no-tenant cell (one principal, one key → nothing to separate).
- **`AuthMiddlewareRegistrar::createSingleToken($verifier, $store, $options)`**
  returns `[SingleTokenMiddleware, RefreshTokenMiddleware]` as a unit — refresh
  routes stay protected exactly as in `create()`. Because `SingleTokenMiddleware`
  extends `AccessTokenMiddleware`, `assertFullyWired()` recognises the pipeline as
  fully protecting access-token routes; a single-token platform boots as fully
  wired, not half-wired.

### Changed — `AccessTokenMiddleware` purpose check extracted to an overridable hook

The strict purpose-equality check moved into a `protected assertPurpose()` method
(behaviour identical; `deny()` is now `protected`). This is the seam
`SingleTokenMiddleware` overrides. No behavioural change for existing consumers.

## [7.0.0] - 2026-07-15

**BREAKING RELEASE.** The typed access/token_type route model + typed-auth
middleware are now the framework's single, strict auth model — there is no pre-7.0
fallback. Every platform with protected routes MUST migrate on upgrade (declare
`access`/`token_type` and wire `AuthMiddlewareRegistrar::create()`), or the app
fails fast at boot with an actionable migration error. See **BREAKING CHANGES** and
**Migration** below, and `docs/upgrading/UPGRADING-7.0.md`. Also folds in the CORS fail-closed fix.

### Fixed — CORS: fail-closed by default, allowed-origins.php actually wired up

A real Google-OAuth login completed server-side (200 OK) but the browser blocked
reading the response — `Access-Control-Allow-Origin` was silently missing for a
real, listed dev origin. Root cause was three compounding framework bugs, not one:

- `Env::$ALLOWED_ORIGINS` defaulted to a hardcoded, generic
  `'http://localhost:3000,http://localhost:4200'` — silently wrong for any
  platform running its Angular dev server on a different port (every real
  platform in the platforms does), with no loud failure to notice it by.
- `Application.php`'s `$env->ALLOWED_ORIGINS ?? '*'` fallback was dead code —
  `Env::$ALLOWED_ORIGINS` is a non-nullable typed string with an explicit
  default, so it is never actually `null`. The intended "unconfigured ->
  allow all" fallback never ran, and would have been unsafe if it had:
  `CorsMiddleware` always sends `Access-Control-Allow-Credentials: true`, and
  `Access-Control-Allow-Origin: *` combined with credentials is invalid in
  browsers and a real security hole.
- `src/config/allowed-origins.php` has been scaffolded by the skeleton since
  day one but was never read by `Application.php`/`Env.php` at all — every
  platform that populated it (following the skeleton's implication that it
  does something) was configuring dead weight.

Fix:
- **`Env`** now reads `src/config/allowed-origins.php` (if the app defines
  one) as the base for `ALLOWED_ORIGINS`, with the `ALLOWED_ORIGINS` env var
  still overriding it exactly like every other typed `Env` property already
  resolves (env > default). Unconfigured (neither file nor env var) is now
  genuinely empty — fail-closed, never `'*'`. The config file is validated at
  the **token level before it is ever executed**: only a bare
  `return [...]` array-literal-of-strings is accepted. This isn't a style
  rule — this file is read mid-`Env::__construct()`, before
  `Env::get_instance()` is safe to call reentrantly and before most of
  `Env`'s own properties are resolved, so a config file calling any
  function (`Env::get_instance()`, `getenv()`, `array_merge()`, closures,
  `new`, etc.) would run in that same unsafe window. Rejecting the file at
  the token level (`Env::isPureArrayReturnSource()`) guarantees the code in
  it never executes at all, rather than merely discouraging it in a comment.
  A defensive `self::$_instance = $this;` was also added as the first line
  of `Env::__construct()`, closing a real reentrancy hazard this change
  could otherwise have introduced (a config file calling
  `Env::get_instance()` before this guard would recurse into a second
  construction — infinite loop / boot crash).
- **`CorsMiddleware`**: a configured `'*'` is stripped (with a loud
  `log_warning`, not silently dropped or, worse, honored) rather than ever
  being treated as match-all, for the credentials-safety reason above.
  Origin matching is now case-insensitive on both sides (configured origins
  are lowercased too, not just the incoming header). The origin-match
  decision (`resolveAllowedOrigin()`) is extracted as its own pure,
  independently-testable method.

Verified: 616/616 tests pass (600 pre-existing + 16 new, including a test
that a config file calling `Env::get_instance()` is rejected without ever
executing, not merely discouraged). The root cause was reproduced in a real
browser (missing `Access-Control-Allow-Origin` on both the `OPTIONS` preflight
and the actual `POST /api/auth/exchange` for an `Origin: http://localhost:3040`
header) before the fix.

### Added — Typed auth-token model (access/refresh, authentication/authorization)

Every auth token now carries two orthogonal, strictly-checked claims, routes
declare a typed access model, and refresh tokens are DB-gated with hard revocation.
This is the framework's single auth model in 7.0.0 — strict, no opt-out. See
**BREAKING CHANGES** for what every consuming platform must do on upgrade.

- **`StoneScriptPHP\Auth\TokenClaims`** — the typed vocabulary. `type` ∈
  {`access`, `refresh`} (what the credential IS) and `purpose` ∈
  {`authentication`, `authorization`} (what it is FOR). These are DISTINCT from
  the pre-existing `token_type` (card/platform) CLASS claim — not an overload.
- **`RsaJwtHandler::generateToken()`** now stamps `type` (from its token-type arg,
  previously used only to pick the expiry) and takes + stamps a new `$purpose`
  argument. Both are first-class defaults; an explicit `$payload` value still wins
  (so the internal OAuth `purpose=oauth_state` marker is preserved).
  `HybridCardJwtHandler::generateToken()` gains the same `$purpose` passthrough.
- **`TokenExchangeService::exchangeCard()`** stamps `purpose=authorization` and a
  `type` (new `$tokenType` arg, default `access`) on cards, alongside the existing
  `token_type=card`. `validateIdentityToken()` gains an optional
  `$expectedPurpose` assertion (off by default — see notes).
- **`StoneScriptPHP\Auth\TrustedIssuerVerifier`** — mandatory-`iss`, issuer-selects-
  the-key verification. A token's `iss` selects its verification key from a trusted
  map (local RSA public key, or JWKS for federated identity); an untrusted or
  missing `iss` is rejected outright, and a token whose `iss` was forged to route
  it to a different key fails the signature check. This is the typed evolution of
  `MultiAuthJwtValidator.auth_servers[]`, unifying the local-key and JWKS paths.
- **`StoneScriptPHP\Auth\RefreshTokenStore`** (+ reference
  **`InMemoryRefreshTokenStore`**) — framework-owned persistence for ALL refresh
  tokens (identity AND card), discriminated by `purpose`. **Revoke = DELETE the
  row (hard).** A refresh token is valid iff its row exists.
- **`StoneScriptPHP\Auth\Middleware\AccessTokenMiddleware`** — STATELESS. For a
  route whose `access` is authentication/authorization, verifies a Bearer access
  token: signature + `iss`(→key-select) + `exp` + `type==access` +
  `purpose==route.access`. No DB.
- **`StoneScriptPHP\Auth\Middleware\RefreshTokenMiddleware`** — STATEFUL. For a
  `token_type=refresh` route, verifies the body refresh token (sig + `iss` + `exp`
  + `type==refresh` + `purpose`) AND that its row exists in the `RefreshTokenStore`
  (absent ⇒ revoked ⇒ reject). `purpose` is a constructor parameter, not a third
  class — the two middleware split by TYPE only.
- **`StoneScriptPHP\Routing\RouteAccess`** + new `RouteEntry`/`Router` fields —
  routes declare `access` ∈ {`public`, `authentication`, `authorization`} plus a
  `token_type` ∈ {`access`, `refresh`}, replacing the `is_public` boolean. `is_public`
  still resolves (`is_public=true` ⇒ `access=public`); a protected route with no
  explicit `access` is treated as `authorization`/`access`.
- **`StoneScriptPHP\Auth\Middleware\AuthMiddlewareRegistrar`** — safe-by-construction
  wiring. `create()` returns BOTH typed-auth middleware as a unit (install one, get
  both). `assertFullyWired()` is a fail-fast boot guard — wired automatically into
  `Application::run()` — that refuses to boot when protected routes exist but the
  typed-auth middleware are not (fully) wired. It distinguishes two cases with
  distinct, actionable messages (both `AuthMiddlewareRegistrar::AuthWiringException`,
  caught by `run()` and rendered as a clean 500 — never a bare stack trace): an
  **un-migrated** platform (neither middleware wired → full migration guide, also
  exposed as `AuthMiddlewareRegistrar::migrationMessage()`) and a **half-wired** one
  (one credential class left unprotected → names the missing middleware). Adds
  read-only `Router::getGlobalMiddleware()` and `MiddlewarePipeline::getMiddleware()`.
- **`RefreshTokenMiddleware` body-parser robustness** — reads the refresh token from
  the request body; documents that `JsonBodyParserMiddleware` should precede it, and
  self-parses `php://input` as a fallback when the `body` key is absent, so a
  mis-ordered pipeline cannot silently 401 every refresh endpoint.
- **`MultiAuthJwtValidator` bounded stale JWKS** — new optional `max_stale_ttl`
  per-issuer config caps how long a stale key set is served when the auth service is
  unreachable; past the ceiling it fails closed rather than trust a possibly
  rotated/revoked key. Unset ⇒ unbounded (prior behavior preserved).
  `TrustedIssuerVerifier` passes it through for `jwks` issuers.

### Deprecated

- **`TokenStorageInterface`** — deprecated in favour of `RefreshTokenStore`. Its
  contract said "revoke = UPDATE revoked_at, keep an audit trail" (soft-delete) and
  has no `purpose` discriminator; it serves only the legacy cookie/CSRF refresh
  flow. The settled model is hard-delete via `RefreshTokenStore`. Retained only so
  the legacy cookie routes keep compiling.

### BREAKING CHANGES (on upgrade)

Merely vendoring 7.0.0 changes boot behaviour for every platform with protected
routes. This is the intended, strict, single-mode cutover.

- **Boot now requires the typed-auth middleware.** `Application::run()` fails fast if
  protected routes exist but `AccessTokenMiddleware` + `RefreshTokenMiddleware` are
  not wired. An un-migrated (old `is_public`-only) platform — including one that just
  wanted the CORS fix — gets the migration error at boot and does NOT serve requests.
  (This corrects a 6.2.0-line regression where the guard fired with only a cryptic
  assertion/500; it now emits a clear, actionable migration message and `run()`
  renders it as a controlled 500 rather than an uncaught stack trace.)
- **Refresh routes are DB-gated.** `RefreshTokenMiddleware` rejects any refresh token
  with no `RefreshTokenStore` row — including all previously-issued (rowless) tokens
  ⇒ a one-time forced re-login platform-wide. Identity refresh tokens, never persisted
  before, must be written to the store at mint time.
- **Access routes are strictly typed.** `AccessTokenMiddleware` requires `type=access`
  and `purpose==route.access`; an identity token can no longer satisfy a card route
  (or vice-versa) even when signature + `iss` match — closing the
  issuer-indistinguishable token-confusion hole on single-key/builtin platforms.
- **`iss` verification is mandatory.** `TrustedIssuerVerifier` requires an explicit
  trusted-issuer→key map; there is no "skip issuer check when unset" escape hatch.
- **`TokenStorageInterface` is deprecated** in favour of `RefreshTokenStore` (see
  above). `validateIdentityToken()`'s `$expectedPurpose` stays OFF by default: the
  federated passport minter stamps `purpose` in a later phase, so enabling it before
  that would reject in-flight passports. Builtin-mode platforms may enable it today.

### Migration

To take 7.0.0, each consuming platform must:

1. **Declare `access`/`token_type` on routes** in `routes.php` — `public` for open
   endpoints; `authentication`+`access` for identity-bearer routes; `authorization`+
   `access` for card/business routes; `authentication`/`authorization`+`refresh` for
   the refresh/logout endpoints.
2. **Wire both typed-auth middleware:**
   `$auth = AuthMiddlewareRegistrar::create($trustedIssuerVerifier, $refreshTokenStore);`
   then `Application::run(['middleware' => [...$auth], /* ... */])`.
3. **Provide a `TrustedIssuerVerifier`** (issuer→key map: local RSA key for
   builtin/card, JWKS for federated identity) and a **`RefreshTokenStore`**
   implementation (persist every refresh token; revoke = delete the row).

The boot error text emitted to an un-migrated platform is itself the migration
checklist (`AuthMiddlewareRegistrar::migrationMessage()`). Full guide in
`docs/upgrading/UPGRADING-7.0.md`.

## [6.1.0] - 2026-07-09

### Added — Plugin extensibility seam (Phase 1, non-breaking)

Adds hook points so multi-tenancy (and other optional functionality) can
later be extracted into opt-in plugins, WITHOUT changing any current
behavior. Purely additive — every contribution point defaults to "nothing",
so a platform that never touches `plugins`/`tenancy` config gets byte-for-byte
identical behavior to 6.0.0.

- **`StoneScriptPHP\Plugin\PluginInterface`** (+ `AbstractPlugin` convenience
  base with no-op defaults) — a plugin contributes middleware, routes,
  migration paths, schema paths, and/or a tenancy strategy. Wired via
  `Application::run(['plugins' => [...]])`, conventionally sourced from a
  platform's own `src/config/plugins.php`. Plugin middleware is appended after
  a platform's own custom middleware; plugin routes are merged UNDER a
  platform's own `routes.php` (an explicit platform route always wins on a
  METHOD+path collision). Invalid `plugins[]` entries are dropped with a
  warning, never fatal.
- **`StoneScriptPHP\Tenancy\TenancyStrategyInterface`** + default
  **`NoTenantStrategy`** — `GatewayTenantMiddleware` no longer reads
  `tenant_id` directly off the authenticated user; it delegates to a strategy.
  `NoTenantStrategy` reproduces the pre-6.1.0 middleware body exactly
  (`$user->tenant_id ?? null`, nothing derived from elsewhere) — every
  existing T1 and card-model T2 platform is unaffected. A future
  multi-tenancy plugin can register an alternate strategy via
  `PluginInterface::tenancyStrategy()` or `Application::run(['tenancy' =>
  ['strategy' => ...]])`.
- **`Migrations::addMigrationPath()` / `Migrations::addSchemaPath()`** —
  process-wide registries a plugin can populate at boot so its own
  `*.sql` migrations and `{tables,functions}` schema-drift directories are
  scanned additively alongside the app's own `ROOT_PATH/migrations/` and
  `src/App/Database/postgresql/{tables,functions}/`. Empty by default.
- **`StoneScriptPHP\Auth\ExternalAuth\TenantRouteProviderInterface`** +
  default **`DefaultTenantRouteProvider`** — `ExternalAuthRoutes` no longer
  hard-`use`-imports the tenant-specific route classes (`SelectTenantRoute`,
  `ProvisionTenantRoute`, `InviteMemberRoute`, `MembershipsRoute`,
  `UpdateMembershipRoute`, `CheckTenantSlugRoute`, `AcceptInviteRoute`); it
  delegates both registration AND public/protected path computation to a
  provider (default: `DefaultTenantRouteProvider`, which registers the exact
  same routes under the exact same feature toggles as before this refactor).
  Registration and the `RequireCardMiddleware` exemption-path derivation
  (`ExternalAuthRoutes::protectedPaths()`) are bundled into ONE interface so
  they cannot drift apart — a plugin author replacing the provider must
  implement both together, preventing a recurrence of the 2026-07-05
  platform-wide RequireCardMiddleware incident. Identity-only routes (register,
  login, logout, refresh, password reset, change-password, profile, OAuth,
  exchange, etc.) stay in `ExternalAuthRoutes` — nothing about their
  registration changed.

Verified non-breaking: full framework test suite (541 tests, up from 517)
green; phpstan clean against the existing baseline (0 new errors); `composer
update` via a local path-repo override against a real single-tenant platform
(`AUTH_MODE=builtin`) and a real multi-tenant platform (`AUTH_MODE=external`,
card model) installs cleanly and both boot with identical route/middleware
wiring — including a live check that a platform's own `select_tenant: false`
/ `check_slug: false` config still correctly 404s those routes, and its
enabled tenant routes (`memberships`, `invite-member`) still correctly
require auth (401), unchanged from before this refactor.

## [6.0.0] - 2026-07-08

### Routing consolidation — BREAKING CHANGES

The framework had accumulated four coexisting routing philosophies since a
Jan 2026 architecture pivot: two router engines (one dead), three
`routes.php` config formats, two Route-Handler authoring patterns, and a CLI
generator actively incompatible with both the official skeleton's format and
the real 11-platform platforms' format. Consolidated onto exactly ONE routing
implementation — the one already load-bearing in production across all 11
real platforms — with no deprecation window. Full evidence trail, rationale,
and phased rollout plan: `ROUTING-CONSOLIDATION-PLAN.md`.

**Removed** (confirmed zero real-world usage across all 11 platforms before removal):

- **Legacy `StoneScriptPHP\Router` + `RequestParser` family** (`src/Router.php`:
  `Router`, `RequestParser`, `GetRequestParser`, `PostRequestParser`,
  `OptionsRequestParser`, `NullRequestParser`). Deprecated since 3.28.0; had
  zero call sites in the framework, skeleton, or any of the 11 platforms
  platforms. `Routing\Router` (the middleware-pipeline router) is now the
  only router.
- **`BaseRoute`** (`src/BaseRoute.php`) — the template-method Route/Service/
  Contract/DTO split. Zero `extends BaseRoute` anywhere in any real
  platform's route directory; only `cli/generate-route.php` ever produced
  it. Route handlers implement `IRouteHandler` directly now (see below).
- **The `'public'`/`'protected'` sectioned `routes.php` format.**
  `Routing\Router::loadRoutes()` now *rejects* this shape with a clear
  migration error, rather than silently registering routes under the bogus
  HTTP methods "PUBLIC"/"PROTECTED" (which would never match any real
  request — the failure mode before this fix would have been *silent*, not
  loud). Only `StoneScriptPHP-Server`'s own skeleton template used this
  format; no real platform did.
- **Programmatic `$router->group()` route registration** (a `routes.php`
  that calls Router methods directly instead of returning an array).
  `Router::group()` and its `groupContext` state are removed entirely.
  `cli/generate-client.php`'s `loadRoutesFromPlatform()` no longer supports
  this style either — `routes.php` must return an array. Zero call sites
  anywhere, including inside the framework's own `Application.php`.
  (`Router::scope()` — a *different* mechanism for attaching middleware to a
  named scope, not route registration — is unaffected.)

### Fixed

- **`cli/generate-route.php` was actively broken, not just inconsistent.**
  It read a `'class'` array key that no real platform's `routes.php` ever
  used (they use `'handler'`) and would corrupt any real platform's
  `routes.php` if run — every existing route would lose its `service`/
  `group`/`action`/`is_public` metadata and become invalid PHP
  (`'$path' => ::class,`). Rewritten to read/write the same flat array
  format every real platform uses, with `--service=`/`--group=`/`--action=`/
  `--public` flags, and to scaffold a route class implementing
  `IRouteHandler` directly (matching real platforms convention) instead of the
  5-file `BaseRoute`/Service/Contract/DTO split. Verified end-to-end against
  a realistic multi-route fixture: pre-existing routes' metadata now
  survives a regenerate byte-for-byte; before this fix it would have been
  silently destroyed.
- **`cli/init.php`'s scaffolded `public/index.php` and example route were
  both fatally broken.** The entry-point template called `new Router();
  $router->handleRequest();` — neither the bare-constructor `Router` nor
  `handleRequest()` ever existed, on the legacy or current router. The
  example route used `#[Route]`/`#[GET]` PHP attributes from
  `StoneScriptPHP\Attributes\Route`/`GET` — classes that were never
  implemented anywhere in the framework. Both would have fatally errored on
  first use. Fixed to emit the same working `Application::run()` +
  `IRouteHandler` pattern the skeleton actually uses; `init.php` also now
  creates a `routes.php` wiring the example route (it previously created
  none at all, despite its own `public/index.php` needing one).

### Documentation

- `SPEC.md` §3 Routing Conventions rewritten to describe the one supported
  format (previously described a fictional `'scope'`/`'scopes'` key
  convention that was never implemented — the real, only-ever-implemented
  key is `service`).
- `SPEC.md` §10 Gap 5 (Router doesn't support PUT/PATCH/DELETE) marked
  resolved — it was exclusively about the now-deleted legacy router; the
  current router was never affected.
- `SPEC.md` §10 Gap 2 and Gap 8 citations updated to point at current code
  instead of the deleted legacy `Router.php`/`BaseRoute`.
- New `ROUTING-CONSOLIDATION-PLAN.md` — full evidence trail, phased rollout
  plan (framework → skeleton → sandbox platform → live deploy), and
  environment map for this work.

## [5.12.0] - 2026-07-08

### Added

- **`Database::fake()` / `Database::isFaked()` / `Database::clearFakeMode()`**
  — a business-logic test can now stub `Database::fn()`'s responses without a
  live gateway/Postgres. Previously `Database` was a private-constructor
  singleton with zero injection seam; the framework's own
  `tests/Unit/DatabaseTest.php::test_fn_accepts_array_parameters()` proved
  this by skipping itself unless a live gateway was configured. See
  `TESTABILITY-SPEC.md` requirement T2-1.
  - `Database::fake(array $responses)` — `function_name => array $rows |
    \Closure(array $params): array`. Calls merge (re-registering the same
    function name overwrites just that key); a `\Closure` can maintain its
    own counter for sequential/varying responses, or `throw` a
    `GatewayException` to simulate a gateway error — it receives the exact
    same translation `_fn()` already applies to real errors
    (`connection_failed` → `TenantDatabaseUnavailableException`, everything
    else → wrapped `Exception`), no parallel error-handling path to keep in
    sync.
  - Calling `Database::fn()` for a function not registered while faked
    throws immediately with a clear message, rather than silently falling
    through to a real gateway call or returning an empty result.
  - `Database::isConnected()` returns `true` while faked;
    `Database::getGatewayClient()` throws a clear, distinct error while
    faked (it has no fake-mode equivalent — it's for tenant routing against
    a live connection).
  - `Database::clearFakeMode()` clears the fake registry only — it does not
    touch the real singleton/`GatewayClient`, because fake mode never
    populates it in the first place (the fake branch in `_fn()` short-circuits
    before the real client is ever constructed). Must be called in
    `tearDown()`, same discipline as `Auth\AuthContext::clear()`.
  - Zero behavior change for existing code: `Database::fn()` with no
    `Database::fake()` call behaves exactly as before (confirmed by a
    regression test asserting the real `DB_GATEWAY_URL`-missing config error
    still surfaces, not a fake-mode error).

## [5.11.0] - 2026-07-08

### Added

- **`Routing\Router::dispatch()` accepts an optional `IncomingRequest`**
  (`StoneScriptPHP\Routing\IncomingRequest`), letting a test drive the full
  middleware pipeline + handler dispatch (method matching, header-driven
  middleware, request body shape) without touching PHP superglobals or
  `php://input`, and without a live HTTP server. `dispatch(null)` — every
  current production call site (`Application::run()`) — is unaffected;
  behavior is identical to before this change. See `TESTABILITY-SPEC.md`
  requirement T1-1.
  - New `Routing\IncomingRequest` value object: `method`, `path`, `headers`,
    `query`, `body`, `cookies`.
  - The request context array threaded through the middleware pipeline gained
    a `'cookies'` key (previously absent), sourced from the injected request
    or `$_COOKIE` by default.
  - `Auth\CookieHelper::getRefreshToken()` / `getCsrfToken()` now accept an
    optional cookie map parameter (default `null` → `$_COOKIE`, fully
    backward compatible with all existing call sites), so cookie-based auth
    flows (refresh-token cookie, CSRF double-submit) can be unit tested
    without mutating the real superglobal.
  - Not included in this change: automatically wiring the request context's
    `'cookies'` key into route handlers that call `CookieHelper` internally
    (`RefreshRoute`, `LogoutRoute`, `CsrfHelper`) — those still default to
    `$_COOKIE` today. Tracked as follow-up work under T1-1/T1-2.

## [5.10.1] - 2026-07-08

### Fixed

- **Router::loadRoutes() Format 2 (flat format) had no way to mark an
  individual route public.** `loadRoutes()` hardcoded `isPublic=false` for
  every flat-format route regardless of intent, so routes that must work
  without a pre-existing valid access token (e.g. a token-refresh endpoint
  validated by its own body-supplied refresh token) were incorrectly gated
  by `JwtAuthMiddleware` requiring one first — an unsatisfiable requirement
  for their actual purpose. For example, a `POST /user/refresh-access` endpoint
  returned 401 "Missing authentication token" instead of ever reaching the
  handler's own refresh-token validation.
  - `RouteEntry` gained an `isPublic` field (default `false`, backward
    compatible). Flat-format route config arrays can now set
    `'is_public' => true` per route, same effect as Format 1's `public`
    section. `normalizeRouteConfig()` reads it; `loadRoutes()`'s flat-format
    branch now passes it through instead of a hardcoded `false`.

## [5.10.0] - 2026-07-07

### Added

- **Builtin (standalone) Google OAuth popup flow — no central auth service
  required.** Until now, `AUTH_MODE=builtin` platforms had no first-class way
  to offer "Sign in with Google" via `ngx-stonescriptphp-client`'s stock
  `StoneScriptPHPAuth.loginWithProvider('google')`, which expects a real
  `GET {host}/oauth/google` redirect-to-Google-and-back popup flow — that
  contract previously existed only as a proxy to a central auth service
  (`Auth\ExternalAuth\OAuthInitiateRoute`/`OAuthCallbackRoute`, gated to
  `external`/`hybrid` mode), forcing standalone platforms to hand-roll a
  client-side GSI-credential workaround instead.
  - New `Auth\BuiltinOAuth\GoogleOAuthRoutes::register()` registers
    `GET {prefix}/oauth/google` (redirects to Google's consent screen, with a
    stateless signed-JWT CSRF `state` — no Redis/session store needed) and
    `GET {prefix}/oauth/google/callback` (exchanges the code, verifies the ID
    token via the same checks as the existing `auth:google` scaffold
    template, resolves the local user via an app-supplied
    `GoogleOAuthUserResolver`, mints this platform's own JWT, and renders the
    postMessage-bridge HTML page the frontend library already listens for).
  - Wired into `Application::run()`: set `AUTH_MODE=builtin` and pass
    `auth.oauth.google.enabled = true` plus `client_id`/`client_secret`/
    `redirect_uri`/`user_resolver` under `auth.oauth.google`.
  - New `RedirectResponse`/`HtmlResponse` (both `ApiResponse` subclasses, so
    `IRouteHandler`/`Router` are unaffected — zero breaking changes) let a
    route handler emit a 302 redirect or raw HTML instead of the usual JSON
    body; `Application::run()`'s output step special-cases both.
  - `google/apiclient` moved from `suggest`-only to also being a
    `require-dev` dependency (for this feature's own test coverage) — still
    optional for consuming apps that don't enable Google OAuth.

## [5.8.0] - 2026-07-05

### Fixed

- **`RequireCardMiddleware` had zero path awareness — real platforms incident
  (2026-07-05).** Wired globally (the previously-documented usage),
  it 403'd ANY authenticated-but-tenant-less request, with no way to distinguish
  a genuinely tenant-scoped business route from `ExternalAuthRoutes`' own tier-2
  routes (`provision-tenant`, `select-tenant`, `change-password`,
  `invite-member`, `memberships`, `me`) — routes that intentionally accept a
  passport and were never supposed to require a card. This was latent since the
  card model shipped; it was masked by the pre-5.7.0 `JwtAuthMiddleware` bug
  (see 5.7.0 entry below) until that bug was fixed, at which point every new
  user's first "create organization" call started 403-ing platform-wide on any
  platform with a tier-2 route enabled.
  - **Fix:** `RequireCardMiddleware`'s constructor now accepts an optional
    `$tenantAgnosticPaths` list, checked against the matched route pattern
    before rejecting a tenant-less token. Backward compatible — default is an
    empty list, reproducing the old strict (buggy) behavior exactly for any
    existing bare `new RequireCardMiddleware()` call site.
  - **New recommended usage:** `Application::run(['require_card' => ['enabled'
    => true]])` auto-derives the exemption list from
    `ExternalAuthRoutes::protectedPaths($authRouteOptions)` — the same config
    that defines those routes, so the list can never hand-drift out of sync.
    Mirrors the existing `tenant_url_match` config key's self-skip pattern.

- **`ExternalAuthRoutes::protectedPaths()` ignored `legacy_compat`.** Since
  `legacy_compat` defaults to `true`, a platform on the default config would
  get the new `require_card` exemption correctly applied to
  `/api/auth/provision-tenant` but NOT to the legacy `/auth/provision-tenant`
  duplicate — silently 403-ing any client still calling the legacy prefix. Now
  mirrors `publicPaths()`'s existing (correct) legacy-prefix handling.

### Added

- `framework-spec.md §5.5` compliance test: `POST /api/auth/exchange` was already
  correct (no shared state, no revoke-on-exchange), but untested — a client may
  hold multiple concurrently-valid cards across different tenants (one per
  browser tab) with no server-side coordination required. Locked in with a
  regression test simulating two tabs exchanging into different tenants
  sequentially.

## [5.7.1] - 2026-07-04

### Changed

- Documentation hygiene: scrubbed internal references from the v5.6.1/v5.7.0
  change notes and code comments. No functional change.

## [5.7.0] - 2026-07-04

### Fixed

- **CRITICAL — guard middlewares were inert no-ops platform-wide.**
  `JwtAuthMiddleware` (`src/Routing/Middleware/JwtAuthMiddleware.php`) — the
  middleware `Application::run()` wires globally on EVERY platform — stored the
  authenticated user only via `AuthContext::setUser()` and never populated
  `$request['jwt_claims']`. But the entire `Auth\Middleware\*` guard family
  (`RequireCardMiddleware`, `RequireTenantMiddleware`, `RequireRoleMiddleware`,
  `RequireIssuerMiddleware`, `TenantUrlMatchMiddleware`) — plus
  `RequestContextTrait` used by controllers — reads authorization state
  EXCLUSIVELY from `$request['jwt_claims']`. Because that key was always empty,
  every guard treated every request (authenticated or not) as an unauthenticated
  public route and silently passed it through — card/role/tenant/issuer
  requirements were never enforced. Confirmed live in an integration session
  (2026-07-04): a passport-only (tenant-less) token reached a tenant-scoped
  route handler instead of getting 403 `tenant_context_required`.
  - **Root cause / two parallel families:** the codebase had two middleware
    families for the same concern — `Routing\Middleware\JwtAuthMiddleware`
    (writes to `AuthContext`, actually wired by `Application::run()`) and
    `Auth\Middleware\*` guards + `ValidateJwtMiddleware` (read/write
    `$request['jwt_claims']`, backed by framework-spec.md §6 and covered by
    existing unit tests). They never talked to each other.
  - **Fix:** `JwtAuthMiddleware::handle()` now sets
    `$request['jwt_claims'] = $payload` from the SAME validated payload used to
    build `AuthContext`'s `AuthenticatedUser`, immediately before calling
    `$next()`. `AuthContext` (used by `auth()`/`GatewayTenantMiddleware`/request
    logging) and `$request['jwt_claims']` (used by every guard) can no longer
    drift apart — one payload, two read paths, single source of truth.
  - **Mitigant that held throughout:** data isolation was never at risk —
    `GatewayTenantMiddleware` reads `auth()->tenant_id` (from `AuthContext`,
    which WAS correctly populated) and unconditionally scopes every
    `Database::fn()` call to it. This was a request-level AUTHORIZATION gap
    (should this request even reach the handler?), not a data-leak-through-the-
    DB bug.

- **`TenantUrlMatchMiddleware` can now be wired globally — scope-aware gap
  closed (framework-spec.md §5.2).** Previously this middleware
  fail-closed with HTTP 500 `middleware_misconfigured` on ANY route that didn't
  resolve its URL param, which meant it could only ever be wired per-route —
  wiring it globally would 500 every flat/non-tenant route (health, webhooks,
  admin/auth, infra). It is now **self-skipping**: it inspects the matched
  route's PATTERN (`$request['route']['pattern']`, set by `Router::dispatch()`)
  and passes through untouched when the pattern doesn't declare the configured
  tenant param (e.g. `{tenantId}`) as a path segment — mirroring how
  `StoreAccessMiddleware` already self-skips non-tenant-scoped routes by
  pattern. A route whose pattern DOES declare the param but fails to resolve it
  into `$request['params']` still fails closed with 500 (genuine
  router/param-name-drift bug, unchanged).
  - New `Application::run()` config key: `'tenant_url_match' => ['enabled' =>
    true, 'param' => 'tenantId']` — opt-in (off by default for backward
    compat), wires `TenantUrlMatchMiddleware` as global middleware. Safe on
    every route because of the self-skip behaviour above.

### Added

- 27 new/updated framework unit tests locking down the JwtAuthMiddleware ↔
  Require* guard contract:
  - `tests/Unit/JwtAuthMiddlewareTest.php` (new) — proves `jwt_claims` is
    populated from the same payload as `AuthContext`, for card tokens,
    passport tokens, public routes, missing/invalid tokens.
  - `tests/Unit/AuthMiddlewarePipelineIntegrationTest.php` (new) — end-to-end
    pipeline tests composing the REAL `JwtAuthMiddleware` with
    `RequireCardMiddleware` / `RequireTenantMiddleware` / `RequireRoleMiddleware`
    / `TenantUrlMatchMiddleware` exactly as `Application::run()` wires them,
    including the exact live-repro scenario (passport → 403, not
    handler) and the flat-route-unaffected-by-global-middleware case.
  - `tests/Unit/CardBoundaryMiddlewareTest.php` (updated) — existing
    `TenantUrlMatchMiddleware` tests updated for the new pattern-based self-skip
    check; added dedicated self-skip tests (no `{tenantId}` in pattern, absent
    `route` key, card claims present but route still non-tenant-scoped).

### Live verification (local dev environment, 2026-07-04)

Reproduced the exact wiring (`JwtAuthMiddleware` + `RequireCardMiddleware`
only, real RSA-signed JWTs via `RsaJwtHandler`, served over real HTTP via PHP's
built-in server in a `php:8.3-cli-bookworm` container) and confirmed:
- **Pre-fix code:** passport-only token → tenant-scoped route → `HTTP 200`,
  handler reached (the bug, reproduced live).
- **Post-fix code, same wiring:** passport-only token → tenant-scoped route →
  `HTTP 403 tenant_context_required`, handler never reached.
- Valid card on its own tenant route → `HTTP 200`.
- Valid card on a foreign tenant route (`TenantUrlMatchMiddleware` wired) →
  `HTTP 403 tenant_mismatch`.
- `/health` (no `{tenantId}` in pattern) → `HTTP 200`, unaffected by
  `TenantUrlMatchMiddleware` wired globally in the same pipeline.
- No token at all → `HTTP 401` (existing behaviour, unchanged).

## [5.6.1] - 2026-07-04

### Fixed

- **Killed the silent localhost auth-URL fallback** — the framework
  no longer has ANY code path that silently defaults `AUTH_SERVICE_URL` or the
  gateway URL to `http://localhost:3139` / `http://localhost:9000`. Every
  resolution site now either reads a real, explicitly-configured value or fails
  loud at the point of use with a `RuntimeException` naming exactly what's
  missing — matching the loud-failure posture the framework already used for
  `AUTH_ISSUER` (`ExternalAuthConfig`).
  - `Env::$AUTH_SERVICE_URL` no longer defaults to `'http://localhost:3139'`;
    it now defaults to `''` (same pattern as `AUTH_ISSUER`), so an unconfigured
    platform is visibly unconfigured instead of silently pointed at loopback.
  - `Application::buildJwtHandler()` and `Application::buildAuthRouteOptions()`
    (used for `external`/`hybrid` `AUTH_MODE` and for `store_access`) share a new
    `Application::resolveAuthServiceUrl()` helper: explicit `auth.server.url` >
    non-empty `AUTH_SERVICE_URL` env var > loud `RuntimeException`. No default.
  - `ExternalAuthConfig::__construct()` applies the same check directly
    (defense-in-depth for callers that bypass `Application::run()`).
  - `bootstrap.php`'s `TokenValidator` service factory (`gateway_url`) now
    resolves from `Env::$DB_GATEWAY_URL` — a framework-required secret that
    `Env::__construct()` already fails loud on when missing — instead of
    defaulting to `'http://localhost:9000'`. Extracted into the new, directly
    unit-testable `stonescript_resolve_gateway_url()` (`src/helpers.php`). Also
    fixed the factory to construct the real
    `StoneScriptDB\Auth\TokenValidator(string $gatewayBaseUrl)` (single-arg
    constructor) instead of a nonexistent
    `StoneScriptDB\GatewayClient\Auth\TokenValidator` with a 3-arg signature —
    this service had no callers anywhere in the platforms, so the mismatch was
    latent, but it's fixed now rather than left broken for the next platform
    that wires it up.
  - `AuthService.php`'s legacy `CentralizedAuth` class (dead code — zero
    callers found across the framework or any downstream platform) had the
    same `'http://localhost:3139'` default in its constructor; replaced with
    an empty default and loud failures at first actual use (`getJWKS()` /
    `proxyAuthRequest()`) rather than eagerly in the constructor, so
    multi-auth-mode callers that never touch the single-issuer path are
    unaffected.
  - `AuthServiceClient::getDefaultAuthServiceUrl()` (the third code path named
    in the original bug evidence) previously had already been fixed to check
    `AUTH_SERVICE_URL` env first (env-first, prior release), but still fell
    back to a hardcoded `'http://auth:3139'` when neither the env var nor a
    legacy `ROOT_PATH/config/auth.php` resolved anything. That step-4 default
    is now removed — it throws a `RuntimeException` instead. The framework's
    primary path (`ExternalAuthRoutes` → `ExternalAuthConfig` →
    `Application::resolveAuthServiceUrl()`) already fails loud and always
    passes an explicit URL into the constructor, so this fallback was only
    reachable by direct/manual instantiation of `AuthServiceClient` subclasses
    (`MembershipClient`, `InvitationClient`) that bypass that resolution —
    exactly the callers a silent default could strand.
  - Root cause: only a couple of downstream platforms had ever added a
    `ROOT_PATH/config/auth.php` shim working around
    `AuthServiceClient::getDefaultAuthServiceUrl()`'s old localhost-only
    fallback — one such shim quotes the confirmed production error
    `Failed to connect to localhost port 3139`. The other platforms had no
    such shim and were relying entirely on their docker-compose files
    explicitly setting `AUTH_SERVICE_URL`/`DB_GATEWAY_URL` — which, as of this
    release, all downstream platforms in fact do (a platforms audit of every
    platform's `docker/docker-compose.yaml` + `docker/docker-compose.swarm.yaml`
    found zero platforms currently resolving to localhost in practice), but
    nothing in the framework *enforced* that until now. This closes the gap so
    a future platform (or a CLI/cron context that doesn't inherit
    docker-compose env) can never silently repeat that incident.
  - Backward-compatible: `bootstrap.php` still honors a present
    `ROOT_PATH/config/auth.php` file's `gateway_url` key as an override, so
    existing root shims are not required to be removed in this release —
    they are now provably redundant (env vars already present platform-wide) and
    should be removed in a follow-up per-platform cleanup **once each platform's
    committed `composer.lock` pins `progalaxyelabs/stonescriptphp >= 5.6.1`**
    (some platforms are still pinned to 5.6.0 as of this release — do not
    remove any shim until each platform adopts this version, or the still-old
    framework in production would silently fall back to localhost with
    nothing left to catch it).
  - Tests: `tests/Unit/AuthServiceUrlResolutionTest.php` (new),
    `tests/Unit/GatewayUrlResolutionTest.php` (new),
    `tests/Unit/AuthServiceClientDefaultUrlTest.php` (new), plus additions to
    `tests/Unit/ExternalAuthConfigTest.php`. Full suite: 461/461 passing
    (0 failures) — verified locally (PHP 8.4.11) AND in a local dev environment
    inside `php:8.3-cli-bookworm` (matches the production PHP-FPM base image),
    both clean runs. Additionally proved end-to-end in a local dev environment
    with a script simulating a downstream platform's real production env vars
    (from its `docker-compose.swarm.yaml`, no root shim): resolves
    `gateway_url=http://<internal-gateway>:9000` and
    `auth_service_url=http://<auth-service>:3139` from Env — never
    localhost — and, with `AUTH_SERVICE_URL` unset, throws a `RuntimeException`
    naming exactly what's missing instead of silently defaulting.

## [5.6.0] - 2026-07-04

### Added

- **Opt-in framework schema now discoverable, never silently unadopted**
  (`cli/sync-vendor-schema.php`, `cli/helpers/vendor-schema-sync.php`,
  `cli/gateway-migrate-vendor-main.php`). Framework features that ship their
  own SQL under `src/<Feature>/Schema/{tables,functions,...}/` (e.g.
  `RequestLogging`) previously had zero discovery mechanism beyond a
  changelog line saying "copy these files in" — platforms audit on 2026-07-04
  found not one platform had ever done so, despite several being on a
  framework version that includes the feature (see
  `stonescriptphp-server`'s `IMPROVEMENT-SUGGESTIONS-2026-07.md`).
  - `cli/sync-vendor-schema.php` stages (copies, never applies) every
    `vendor/progalaxyelabs/stonescriptphp/src/*/Schema/*` folder it finds
    into the platform's own `src/postgresql/vendor/postgresql/` — a build
    artifact regenerated fresh on every run (never hand-edited, never
    committed), so newly-available opt-in schema shows up as real files in
    the working tree the moment the framework version changes. Intended to
    be wired into a platform's own `composer.json`
    `post-install-cmd`/`post-update-cmd`, alongside the existing `stone` CLI
    copy step (`stonescriptphp-server` ships this wiring by default).
  - `php stone gateway:migrate-vendor-main` is a new, **deliberately
    separate** command that activates whatever's staged in
    `src/postgresql/vendor/`. It is **never** invoked automatically by
    `gateway:register-main`, `gateway:migrate-main`, or any deploy-manager
    hook — StoneScriptPHP is opensource, so unreviewed contributor-authored
    schema must never auto-execute against a real database as a side effect
    of the routine, already-automatic main-database migration path.
    Activating an opt-in feature stays a deliberate, reviewable act a
    maintainer runs once. It merges the staged vendor files into the SAME
    archive/upload as the platform's own `main` schema (never a separate
    schema name) — the gateway resolves the target database as
    `{platform}_{schema_name}` with no tenant uuid
    (`stonescriptdb-gateway`'s `router.rs::database_name()`), so a distinct
    name would target a different, nonexistent database rather than the
    platform's actual main database that features like `RequestLogging`
    expect to write to.
  - `cli/helpers/schema-archive-builder.php`'s `buildSchemaArchive()` gains
    an optional `$mergeTargets` parameter (default `[]`, no behavior change
    for existing callers) that merges additional `{target}/postgresql/`
    directories into the same archive as the primary target.

## [5.5.8] - 2026-07-03

### Changed

- De-brand: the v5.5.7 T3 tenant-prefix hard-error guard (`cli/generate-client.php`,
  `tests/Unit/ClientGeneratorV4Test.php`) re-introduced a private downstream
  platform's name into doc comments, an error message, and a test regression
  comment/assertion message — a regression of the v5.5.6 de-brand pass.
  Genericized every occurrence to neutral phrasing ("a downstream JWT-tenancy
  (T2) platform", "a consuming platform's production portal", "the production
  incident this guard was added for") while keeping the technical narrative
  (root cause, fix, regression-test intent) fully intact. No generator logic
  or test assertions changed — only comments and message strings. Verified
  via full-tree grep for each known private platform name (zero hits outside
  `progalaxyelabs/` vendor identifiers) and a full test run (435 tests, 0
  failures/errors).

## [5.5.6] - 2026-07-03

### Changed

- De-brand: swept the whole source tree for leaked private-platform names
  that had crept back into CHANGELOG entries and doc comments in v5.5.2
  through v5.5.5 (a regression of the v5.5.1 de-brand pass). Genericized
  references in `CHANGELOG.md`, `cli/generate-client.php`,
  `src/Auth/BearerToken.php`, `src/Auth/Client/AuthServiceClient.php`, and
  `tests/Unit/AuthServiceClientBuildAuthHeaderTest.php` — narrative
  substance (what broke, which class/method, root cause) is preserved;
  private platform names and internal triage dates are replaced with
  neutral phrasing ("a downstream platform", "several platforms'
  tenants_resolver closures") or the existing `exampleapp-api` example
  convention. No code behavior changed. Verified via full-tree grep for
  each known private platform name (zero hits outside `progalaxyelabs/`
  vendor identifiers) and a full test run (432 tests, 0 failures/errors).

## [5.5.5] - 2026-07-03

### Changed

- **Consolidated Bearer-prefix stripping into one canonical, public utility:
  `StoneScriptPHP\Auth\BearerToken::strip()`.** The double-`"Bearer "` fix
  shipped in v5.5.3 (`AuthServiceClient::buildAuthHeader()` normalizing
  before re-prepending) already made the bug structurally impossible for any
  caller of `getMemberships()`/similar SDK methods. But the strip logic
  itself still existed as two independently-maintained copies of the same
  regex — one inside `AuthServiceClient::buildAuthHeader()` (outbound) and
  one inside `BaseExternalAuthRoute::getBearerToken()` (inbound) — and
  anything running OUTSIDE a route class (e.g. a platform's
  `config/auth.php` `tenants_resolver` closure, which reads
  `$_SERVER['HTTP_AUTHORIZATION']` directly and has no access to
  `BaseExternalAuthRoute`) had no framework utility to call. At least one
  downstream platform hit exactly that gap and hand-rolled a local
  `App\Lib\BearerToken::strip()` as a same-day fast fix. Both existing call
  sites now delegate to the new `StoneScriptPHP\Auth\BearerToken::strip()`
  (public, static, idempotent, null/empty-safe, case-insensitive,
  whitespace-tolerant) — single source of truth, and platform code (route
  classes, config closures, anywhere) can call it directly instead of
  duplicating the regex. That platform-local copy has since been deleted;
  its `tenants_resolver` now calls the framework utility. Added
  `BearerTokenTest` (8 tests). Full
  suite: 432 tests, 0 failures/errors (same skip/incomplete/deprecation
  baseline as v5.5.4), zero regressions.

## [5.5.4] - 2026-07-02

### Fixed

- **Test-suite hygiene: resolved all 5 pre-existing `Unit` test failures/errors/warnings
  instead of deferring them again.** These had repeatedly been waved off as
  "pre-existing baseline, no regression from my change." Investigated and fixed each:

  1. **`DatabaseTest::test_copy_from_returns_boolean` / `test_query_returns_string`
     (errors)**: `Database::query()`, `Database::copy_from()`, and `Database::getConnection()`
     called a private `getDirectConnection()`/`getConnectionInstance()` factory method
     that was deleted from `Database` in the Jan 2026 v2.4.2 gateway-only-mode migration
     (commit `62f4128`) — that migration correctly converted `internal_query()` to
     always-throw but missed these three siblings, leaving them permanently broken
     (`Call to undefined method`). Confirmed dead via: (a) `phpstan-baseline.neon` already
     had these exact "undefined method" errors baselined/suppressed rather than fixed,
     (b) zero production callers anywhere in the codebase, (c) the one caller,
     `cli/dba.php`, is itself an orphaned script never wired into the `stone` CLI
     dispatcher. Deleted the three dead `Database` methods, the now-fully-orphaned
     `src/Database/DirectConnection.php` + `src/Database/ConnectionInterface.php`
     (implementations of the v2 direct-connection mode with zero remaining callers),
     `cli/dba.php`, the two corresponding dead tests, and the matching stale
     `phpstan-baseline.neon` entries.

     **Also fixed the underlying root cause**, not just the two named tests: a sibling
     error, `DatabaseTest::test_fn_accepts_array_parameters`, was intermittently failing
     because five other test classes (`ExternalAuthConfigTest`, `ExchangeRouteTest`,
     `JwtHandlerFlatClaimsTest`, `ApplicationResolverThreadingTest`,
     `HybridCardJwtHandlerTest`) `putenv('DB_GATEWAY_URL=...')` in `setUp()` without ever
     unsetting it in `tearDown()` — since PHPUnit runs the whole suite in one process,
     this leaked `DB_GATEWAY_URL` forward into every later test, silently flipping
     `if (!getenv('DB_GATEWAY_URL'))` skip-guards regardless of what the invoking shell's
     env actually had. `MigrationsTest.php` had already documented this leak as a known
     workaround (gating on `DATABASE_HOST` instead) rather than fixing it. Added
     tracked, symmetric `setEnvIfEmpty()`/`tearDown()` cleanup to all five leaking test
     classes so `putenv()` calls are always undone. Verified deterministic behavior with
     `DB_GATEWAY_URL` both unset (test skips) and explicitly set (test attempts a real
     gateway call and fails on connection-refused, as a genuine opt-in integration test
     should — not on leaked state).

  2. **`GatewayAuthHeaderTest::test_migrate_step_signatures_accept_admin_token` (failure)**:
     investigated as a potential security regression per the task's explicit instruction
     to determine privilege-downgrade vs. legitimate rename before touching anything.
     Traced `stepMigrateDatabase`/`stepMigrateAllDatabases` (`cli/helpers/gateway-common.php`)
     and their `resolveGatewayPlatformToken()`/`stepProvisionPlatformToken()` call chain:
     this is a **legitimate, intentional rename**, not a downgrade. Commit `567050c`
     ("v5.0.1 — platform token support for gateway v4.1.0+") shows the *admin* token was
     already returning HTTP 403 against gateway v4.1.0+ for `POST /v2/migrate` and
     `/v2/migrate-all` — the gateway's own contract changed to require a per-platform
     bearer token for these specific endpoints. Critically, the platform token is itself
     only provisionable via `POST /admin/platform-token`, which requires the admin token
     — so the admin credential remains the trust root; `platformToken` is a properly
     least-privilege-scoped credential for this operation, not a bypass. Renamed the test
     to `test_migrate_step_signatures_accept_platform_token`, updated its assertions and
     comments to check for `'platformToken'`, and corrected the class-level docblock
     (which still incorrectly described these endpoints as behind `admin_auth_middleware`).
     No production code change for this one — the code was already correct; only the
     stale test/docs needed to catch up.

  3. **`GenerateEnvSchemaTest::test_matches_real_env_required_vars` (failure)**: confirmed
     `DB_GATEWAY_SCHEMA_NAME` (declared `public string $DB_GATEWAY_SCHEMA_NAME;` — no
     default, non-nullable, in `src/Env.php`) is genuinely required — `Database::initConnection()`
     throws `'DB_GATEWAY_SCHEMA_NAME is required'` when empty, and it's exactly the
     3rd no-default/non-nullable string property alongside `DB_GATEWAY_URL` and
     `DB_GATEWAY_PLATFORM` (verified by enumerating every `public` property in `Env.php`).
     This is real drift from the v5.2.0 gateway-v4-routing change (commit `4edadad`) that
     the test's expected array was never updated for. Updated the expectation.

  4. **`RouterTest::test_router_returns_500_when_route_handler_throws_exception` (warnings)**:
     `res_error()` (`src/helpers.php`) read `$_SERVER['REQUEST_METHOD']`/`['REQUEST_URI']`
     unconditionally. `res_error()` is called from global exception/error handlers
     (`error_handler.php`) and route handlers alike, not exclusively within a populated
     HTTP request — a CLI-invoked code path (migrations, queue workers, `php stone`
     commands, or a fatal error firing before the SAPI populates `$_SERVER`) legitimately
     has neither key set. `src/bootstrap.php` already established the correct defensive
     pattern for this exact log-line shape (`($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' .
     ($_SERVER['REQUEST_URI'] ?? '')`); `res_error()` now matches it. This is a genuine
     production robustness fix, not just a test-warning silencer.

  Full `Unit` suite: 420 tests (3 errors, 2 failures, 2 warnings) → 418 tests (2 dead
  tests deleted), 0 errors, 0 failures, 0 warnings, same 4 pre-existing PHPUnit
  deprecations as before (verified unrelated via `git stash` A/B comparison). Full suite
  (`Unit` + `Feature`): 424 tests, 0 errors/failures/warnings. `phpstan analyse` unaffected
  aside from the now-accurate baseline shrink (7 pre-existing unrelated errors confirmed
  present before this change too, via the same `git stash` comparison — not introduced
  here, out of scope for this fix).

## [5.5.3] - 2026-07-02

### Fixed

- **`AuthServiceClient::buildAuthHeader()` double-"Bearer " prefix bug**: this
  protected method (used by every `AuthServiceClient`/`ExternalAuthServiceClient`
  method that forwards a bearer token, e.g. `getMemberships()`) always
  unconditionally prepended `"Bearer "` to the token it was given, assuming
  callers only ever pass a *bare* token. In practice, several downstream
  platforms' `tenants_resolver` closures read `$_SERVER['HTTP_AUTHORIZATION']`
  directly — which already carries the `"Bearer "` prefix as sent by the
  client — and forwarded that raw header value straight into
  `getMemberships()`. The result was `Authorization: Bearer Bearer <token>` on
  the outbound call to the auth service; the auth service's bearer-parsing
  only strips a single `"Bearer "` prefix, so the "token" it tries to verify
  is itself `"Bearer <token>"` — an invalid JWT shape — verification fails,
  and the auth service returns 401. Every affected `tenants_resolver` caught
  that as a generic error and returned an empty tenants list, which
  `ExchangeRoute` then reported as a misleading `403 tenant_access_denied` —
  even for an identity with a verifiably correct, active tenant membership
  row in the database (caught during live production bug triage).
  `buildAuthHeader()` now strips any pre-existing `"Bearer "` prefix
  (case-insensitive, tolerant of extra whitespace) before adding it back, so
  it produces exactly one correct header regardless of whether the caller
  passes a bare token or a raw header value that already has the prefix. This
  is a single framework-level fix — every affected platform is corrected on
  the next `composer update`, no platform-code changes needed. Added
  `AuthServiceClientBuildAuthHeaderTest` (7 tests) covering the bare-token,
  raw-header, case-insensitivity, whitespace-tolerance, null/empty, and
  non-prefix-substring cases.

## [5.5.2] - 2026-07-02

### Fixed

- **Generated client double-slash URL bug**: `MinimalHttp` in the generated `http.ts`
  (`php stone generate client`) built request URLs via raw string concatenation
  (`this.baseUrl + path`). Fleet convention writes `environment.apiServer.host` with
  a trailing slash, and call-site paths (typed generated methods, and hand-written
  `ApiService.get('/products', …)` escape-hatch wrappers) are written with a leading
  slash — the concat produced `https://api.example.com//products`. PHP's
  `RouteMatcher`/`Router::matchRoute()` do an exact string match on the path and do
  not normalize repeated slashes, so the request 404s ("Not found") instead of
  reaching the intended route (CorsMiddleware is global and still runs on the 404
  path, so this is a pure routing miss, not a CORS-specific failure — a separate
  downstream investigation into a similar-looking CORS-missing-header symptom
  found an unrelated `ALLOWED_ORIGINS` misconfiguration as the actual cause on
  that request). Added `MinimalHttp.joinUrl(base, path)`, a private
  static helper that strips trailing slashes from the base and leading slashes from
  the path before joining with exactly one `/` — correct for every combination of
  trailing/leading slash on either side. Applied to both the main request URL and
  the default same-origin refresh-token URL. Mirrors the trim-then-join pattern
  already used in `ngx-stonescriptphp-client` (`environment.apiServer.host.replace(/\/$/, '')`).
  Added `ClientGeneratorV4Test::test_generated_http_ts_normalizes_url_join_for_all_slash_combinations`,
  which extracts the emitted `joinUrl` method body and executes it under Node for
  4 slash-combination cases, plus asserts the raw concat is gone from emitted source.

## [5.5.1] - 2026-06-29

### Changed

- De-brand: replaced all private `TENANCY-IDENTITY-MODEL` doc citations with public
  `framework-spec.md §6` references throughout src/ and tests/.
- De-brand: genericized private platform names used as examples/fixtures in src/ and
  tests/ (private platform domains → `exampleapp.in`, platform codes → `exampleapp`/`sampleapp`).
- De-brand: removed internal task numbers from code comments and test doc blocks.
- De-brand: genericized private auth-server name in `StoreAccessMiddleware` comment.
- Spec: genericized private platform examples in `generate-api-client-spec.md` and
  `navigation-spec.md`; removed private doc reference from `auth-server-spec.md`;
  genericized `deploy-manager` product name in `gateway-spec.md`.

## [5.5.0] - 2026-06-29

### Added

- **Platform-level request logging** (`src/RequestLogging/`) — Every HTTP request is now persisted to
  `{platform}_main.request_logs` in a self-sufficient row, regardless of whether the request succeeded,
  threw an uncaught exception, or died on a fatal error. Implemented per the approved request-logging spec.

  Key design points:
  - `RequestLogger::arm()` is called as the FIRST action in `Application::run()`, registering a
    `register_shutdown_function` before any middleware/router wiring — the only hook that survives
    success, uncaught exceptions, AND PHP fatal errors.
  - Duration measured from `INDEX_START_TIME` constant (standardized in the skeleton `public/index.php`);
    falls back to the time captured at the top of `run()` for older platforms.
  - `RequestContext` static class holds `error_class`/`error_message` for the current request;
    stamped by `ExceptionHandler` on both uncaught exceptions and fatal errors.
  - `RequestLogger::resolveClientIp()` is proxy-aware: `trust_proxy=true` uses `X-Real-IP` /
    rightmost XFF entry; `trust_proxy=false` uses `REMOTE_ADDR` only (no XFF spoofing).
  - `X-Request-Id` header captured if present (Traefik join key); else UUIDv4 generated.
  - `fastcgi_finish_request()` called before the DB write — logging is off the critical path.
  - **Fail-open on all errors**: gateway down, table missing, any exception → swallowed to STDERR,
    response unaffected. The framework ships independent of the migration being applied.
  - Config keys: `request_logging.enabled` (default `true`) and `trust_proxy` in the
    `request_logging` config section; also reads `TRUST_PROXY` env var.
  - Migration file `src/RequestLogging/Schema/tables/req_001_request_logs.pgsql` and insert
    function `src/RequestLogging/Schema/functions/rl_insert_request_log.pgsql` shipped with
    the framework. Platforms copy/symlink and run `php stone migrate up` to activate.
  - 35 unit tests covering all §10 scenarios: success, exception, fatal, null identity,
    fail-open (gateway down + table missing), client_ip (trust_proxy on/off), request_id
    (generated vs captured).

## [5.4.0] - 2026-06-29

### Added

- **`HybridCardJwtHandler`** (`src/Auth/HybridCardJwtHandler.php`) — New `JwtHandlerInterface`
  implementation that validates BOTH platform-minted cards (platform RSA key, fast, no network) AND
  auth-service passports (JWKS fallback). This is the load-bearing fix for the passport/card model
  (framework-spec.md §6): `Application::run()` in `external`/`hybrid` mode now defaults to
  `HybridCardJwtHandler` instead of the previous JWKS-only `MultiAuthJwtAdapter`. Without this fix,
  platform-minted cards were rejected with "Unknown issuer" because only the auth service's JWKS key
  was known to the validator. Validation order: platform RSA → JWKS fallback (passports on non-excluded
  routes). Expose a custom handler via `$config['jwt']['handler']` if needed.

- **`RequireCardMiddleware`** (`src/Auth/Middleware/RequireCardMiddleware.php`) — Global enforcement
  middleware for the card model with public-route pass-through. Differs from `RequireTenantMiddleware`
  in one critical way: when `jwt_claims` is absent (public route excluded by `JwtAuthMiddleware`), it
  passes through to the route handler instead of returning 401. This allows the exchange endpoint
  (`POST /api/auth/exchange`) — which validates its own inbound passport — to be wired globally without
  self-blocking. Wire on multi-tenant platforms via `$config['middleware'] => [new RequireCardMiddleware()]`
  in `Application::run()`. T1 platforms (no card concept) must NOT wire it.

- **`jwt.handler` injection key** — `Application::run()` now accepts `$config['jwt']['handler']` as a
  pre-built `JwtHandlerInterface` instance. When supplied it takes precedence over the default handler
  selection (builtin → RsaJwtHandler, external/hybrid → HybridCardJwtHandler). Use for custom JWKS
  sources, multi-issuer setups, or unit-test doubles.

### Fixed

- **Defect 1 — `Application::run()` rejected platform-minted cards** (`src/Application.php`).
  `buildJwtHandler()` in external/hybrid mode created `MultiAuthJwtAdapter` (JWKS-only). Cards signed
  by the platform's own RSA key carried `iss=JWT_ISSUER` (not the auth service issuer) and were rejected.
  Fixed: external/hybrid mode now defaults to `HybridCardJwtHandler` (RSA + JWKS chain). The old
  `MultiAuthJwtAdapter` path is removed from the default; platforms can still inject it via `jwt.handler`.

- **Defect 3 — `buildAuthRouteOptions()` did not thread resolver closures** (`src/Application.php`).
  `Application::run()` accepted `tenants_resolver` and `roles_resolver` in `$config['auth']` but
  `buildAuthRouteOptions()` only flat-merged `features` and `hooks` — the resolver closures were
  silently dropped. This forced the canary platform to bypass `Application::run()` entirely and call
  `ExternalAuthRoutes::register()` directly with a manual bootstrap. Fixed: both closures are now
  forwarded to the options array passed to `ExternalAuthRoutes::register()`, which already accepts them.
  Platforms can now wire the card model via the standard `Application::run()` config without any manual
  bootstrap replacement.

- **Defect 4 — `JWT_ISSUER` defaulted silently to `'example.com'`** (`src/Auth/RsaJwtHandler.php`).
  `generateToken()` used `$env->JWT_ISSUER ?? 'example.com'` — minting cards with `iss=example.com`
  when `JWT_ISSUER` was unset. These cards passed local validation (both sides using the placeholder)
  but broke the moment `JWT_ISSUER` was set to a real value. Fixed: `generateToken()` now throws
  `RuntimeException('JWT_ISSUER is not set or empty...')` if `JWT_ISSUER` is absent. Additionally,
  `verifyToken()` now skips the issuer check when `JWT_ISSUER` is unset rather than comparing against
  `'example.com'` — this allows `HybridCardJwtHandler`'s RSA-then-JWKS chain to return `false` cleanly
  and attempt the JWKS fallback without a false positive on the placeholder issuer.

- **Defect 5 — memberships guidance clarified** (framework-spec.md §6).
  The main-DB SQL function `auth_get_memberships()` returns empty (`WHERE false` stub). The correct
  approach is `ExternalAuthServiceClient::getMemberships(authHeader)` in the `tenants_resolver`.
  This is now documented in framework-spec.md §6.

### Changed

- `Application::buildAuthRouteOptions()` — now passes `tenants_resolver` and `roles_resolver` through
  to `ExternalAuthRoutes::register()`. Fully backward-compatible: platforms that do not supply these
  keys see no change in behaviour.

- `Application::buildJwtHandler()` — signature extended with `array $jwtConfig = []` to accept the
  `jwt.handler` injection key. Backward-compatible.

- `RsaJwtHandler::verifyToken()` — issuer check now skips (rather than failing against `'example.com'`)
  when `JWT_ISSUER` is unset. This improves `HybridCardJwtHandler` chain behaviour: the RSA path returns
  `false` cleanly, letting JWKS attempt the token.

- `framework-spec.md §6` — expanded cross-platform implementation guidance: role source-of-truth,
  memberships via HTTP client, identity bridge via email, gateway tenant restore, JWT_ISSUER enforcement,
  HybridCardJwtHandler default, TenantUrlMatchMiddleware guidance, RequireCardMiddleware guidance, and a
  reference `auth.php` + `index.php` config snippet for multi-tenant platforms.

### Tests

- Added `HybridCardJwtHandlerTest` (7 tests) — validates platform card via RSA path, rejects wrong-key
  token, generation round-trip, JWT_ISSUER fail-loud on generate, JWT_ISSUER-unset skip on verify,
  invalid JWT returns false.
- Added `RequireCardMiddlewareTest` (7 tests) — no claims pass-through, empty claims pass-through, card
  with tenant_id passes, passport on business route 403, null tenant_id 403, contrast with
  RequireTenantMiddleware (no 401 on absent claims), request not mutated.
- Added `ApplicationResolverThreadingTest` (4 tests) — tenants_resolver exposed via ExternalAuthConfig,
  null default, ExchangeRoute end-to-end with threaded resolvers, pre-fix 501 contrast test.

## [4.6.0] - 2026-06-21

### Fixed

- **Mid-path `{id}` parameter undeclared in sibling method signatures — TS2304 under strict tsc (`cli/generate-client.php` `buildGroupMethods()` / `buildMethodTs()`).** When a resource group has multiple methods sharing a path parameter in a non-tail position — e.g. `GET /routes/{id}` alongside `POST /routes/{id}/start` and `POST /routes/{id}/assign-driver` — only the first method (which happened to have `{id}` as its tail) was declaring `id: string | number` in its TypeScript signature. The sibling methods had `${id}` interpolated in their URL template (because `buildUrlTemplate()` replaces ALL `{param}` segments with `${id}`) but their method signatures were emitted as `(data?) =>` without the `id` parameter — producing `TS2304: Cannot find name 'id'` under strict `tsc`. Detected in production Docker builds on multiple platforms on 2026-06-21; dev builds passed because dev mounts a pre-built dist and never runs `tsc` on the generated client.

  Root cause: `buildMethodTs()` received a `$tailId` flag from `hasTailId($path)`, which only checked whether the LAST path segment is a `{param}`. Routes with `{id}` in a non-tail position (followed by an action segment like `/start`, `/suspend`, `/assign-driver`, `/update`, `/delete`) returned `hasTailId=false` and therefore received the no-id method signature even though their URL template required `id`.

  Fix: replaced `hasTailId()` with a new `templateNeedsIdParam(string $path, string $serviceName, bool $isTenantScoped): bool` helper that strips the tenant prefix (`/{service}/tenant/{tenantId}` for T3, `/tenant/{param}` for T2/admin) and then checks whether any `{param}` placeholder remains in the path — which is exactly the condition under which `buildUrlTemplate()` will emit `${id}` in the template. The `$tailId` parameter to `buildMethodTs()` is renamed `$needsIdParam` to reflect its corrected semantics.

  Affected route shapes: any resource group with `POST /resource/{id}/action` or `GET /resource/{id}/sub-resource` siblings alongside a plain `GET /resource` or `POST /resource/create`. This is an extremely common REST + RPC pattern (inventory update/delete, route start/assign, tenant suspend, etc.) — all affected platforms had it.

- **Systemic gap: generator test suite never compiled its emitted TypeScript.** All prior generator tests checked string patterns in `client.ts` but never ran `tsc` on the output. This allowed broken TypeScript to ship green through the test suite and only fail at prod Docker build time — the fourth generator defect found this way in a single day. Added four `tsc --noEmit` compile-gate tests (see Tests section below) that prevent this class of defect from shipping again.

### Added

- `templateNeedsIdParam(string $path, string $serviceName, bool $isTenantScoped): bool` — helper that correctly determines whether the emitted URL template will contain `${id}` by scanning all non-tenant path segments. Replaces `hasTailId()` as the method-signature decision gate in `buildGroupMethods()`.
- `hasAnyPathParam(string $path): bool` — utility that detects any `{param}` or `:param` placeholder anywhere in a path (not yet wired into the main flow, available for future use).

### Tests

- Added `test_mid_path_id_param_declared_in_sibling_post_methods_t3` — T3 portal: `POST /routes/{id}/start` and `/assign-driver` must declare `id` in signature; `list` and routes without id must not. Verifies URL template interpolation position.
- Added `test_mid_path_id_param_declared_in_admin_sibling_post_methods` — admin: `POST /tenants/{id}/suspend` must declare `id` in signature.
- Added `test_mid_path_id_param_declared_in_update_delete_action_methods` — portal: `POST /items/{id}/update` and `/items/{id}/delete` must declare `id` in signature.
- Added `test_generated_portal_client_compiles_under_strict_tsc` — **compile gate**: generates portal package from the mid-path fixture and runs `tsc --project tsconfig.json --noEmit` (strict mode ON, as in prod). Fails with the full `tsc` error output if compilation fails.
- Added `test_generated_admin_client_compiles_under_strict_tsc` — same compile gate for the admin (non-tenant-scoped) package.
- Added `test_generated_t2_client_compiles_under_strict_tsc` — compile gate for T2 (no URL tenant segment) client.
- Added `test_full_fixture_compiles_under_strict_tsc` — compile gate on the full A1–A6 fixture (streaming, infra exclusion, explicit action overrides, RPC verbs, portal + admin) — the test that would have caught every prior generator emission defect.
- `findTscBinary(): ?string` — locates `tsc` from sibling npm packages in the repo tree (`stonescriptphp-client-core`, `stonescriptphp-auth-client`, etc.); tests are skipped gracefully if none is found.
- Total: 58 tests in `ClientGeneratorV4Test` (was 51); full suite 322 tests all passing.

## [4.5.0] - 2026-06-21

### Fixed

- **Multi-scope clobber — every multi-service platform affected (`cli/generate-client.php` main generation loop).** When a `routes.php` declares multiple backend services (e.g. `portal` + `admin`), running `php stone generate client portal` then `php stone generate client admin` caused the second run to overwrite the first run's `portal/package.json` name with the admin scope — leaving both packages named `...-admin-client`. Root cause: `derivePackageName()` was called with `$scopeArg` (the CLI argument) instead of `$serviceName` (the service currently being generated). Every multi-service platform with multiple Angular service directories was affected. Fixed by passing `$serviceName` to `derivePackageName()` so each service package always gets its own correct name regardless of which scope arg was passed on the CLI.

### Changed

- **`<scope>` positional argument is now OPTIONAL and DEPRECATED.** The argument is accepted without error for backward compatibility but no longer affects the generated package names — those now derive from each service's name in `routes.php`. A deprecation notice is emitted to stderr when the arg is supplied. Remove it from your `php stone generate client` invocations; it will be removed in v5. The recommended invocation is now simply `php stone generate client` (or with flags like `--tenancy=T2`).
- **`derivePackageName(string $composerName, string $serviceName)` parameter rename.** The second parameter was previously described as `$scope` (the CLI arg); it is now correctly documented as `$serviceName` (the routes.php service name). The calling convention is unchanged.

### Tests

- Added `test_generator_package_name_uses_service_name_not_scope_arg` — asserts that passing `scope=www` does NOT affect package names when the services in routes.php are `portal` and `admin`.
- Added `test_multi_scope_sequential_runs_do_not_clobber_package_names` — the exact regression test for the multi-scope clobber bug: runs the generator twice (scope=portal, then scope=admin) and asserts `portal/package.json` is not overwritten by the second run.
- Added `test_generator_succeeds_when_scope_arg_omitted` — verifies the generator exits 0 and produces correct per-service names when no scope arg is provided (v4.5 behavior).
- Replaced `test_generator_package_naming_canonical_examples` — now tests vendor-prefixed and bare composer names, both producing per-service distinct names.
- Replaced `test_vendor_prefix_with_www_scope` with `test_vendor_prefix_each_service_gets_distinct_scoped_name` — verifies both `portal` and `admin` services get distinct `@vendor/pkg-{service}-client` names.
- Updated `test_non_vendor_prefixed_composer_name_keeps_unscoped_form` — now asserts both `portal` and `admin` packages get distinct unscoped names.
- Updated `test_empty_composer_name_falls_back_to_service_name_client` — renamed from `test_empty_composer_name_falls_back_to_scope_client`; verifies fallback uses service name, not scope arg.
- Updated `test_scope_parsed_from_dispatcher_adjusted_argv_not_raw_argv` (Bug 1 regression) — updated expected name from scope-based to service-based; anti-regression assertions still verify stone subcommand tokens (`"generate"`, `"client"`) don't appear in generated names.
- Total: 66 tests in ClientGeneratorV4Test (was 65); full suite 315 tests all passing.

## [4.4.1] - 2026-06-21

### Fixed
- **Bug 1 — scope arg mis-parsed on the real `stone` dispatch path (`cli/generate-client.php` line ~84).** When invoked as `php stone generate client <scope>`, the `stone` dispatcher sets `$_SERVER['argv']` to `[$scriptPath, $scope, ...flags]` and then `require`s the generator. The global `$argv` still held the full stone invocation (`stone generate client <scope>`), so the generator's first-non-flag pick-up would grab `"generate"` instead of the actual scope — producing invalid package names ending in `-generate-client`. Fixed by rewriting `$argv` from `$_SERVER['argv']` at the top of `generate-client.php`. `--service=` workaround is no longer required.
- **Bug 2 — vendor-prefixed composer name produced an invalid npm package name (`cli/generate-client.php` `derivePackageName()` ~line 208).** The original rule emitted `{composer-name}-{scope}-client` using the composer name AS-IS. Composer names with a vendor prefix (e.g. `progalaxyelabs/progalaxy-api`) produced `progalaxyelabs/progalaxy-api-portal-client` — an invalid npm name (bare slash without `@`). Fixed: when the composer `name` contains a `/`, the generator now emits the valid npm scoped form `@{vendor}/{pkg}-{scope}-client` (e.g. `@progalaxyelabs/progalaxy-api-portal-client`). Non-vendor names (no slash) keep the existing unscoped form `{name}-{scope}-client` unchanged.

## [4.4.0] - 2026-06-19

### Added
- **`php stone generate client <scope>` — scope-derived package naming.** The `<scope>` positional argument (the Angular service directory name: `portal`, `admin`, `www`, `business`, …) is now **required**. The generator derives the npm package `name` deterministically as `{composer.json name}-{scope}-client` (e.g. `exampleapp-api` + `portal` → `exampleapp-api-portal-client`). This replaces the prior `@stonescript/api-client-{service}` convention. The `--service=` filter remains for single-package generation. Omitting `<scope>` is a hard error with a usage message.

## [4.3.1] - 2026-06-19

### Fixed
- **Escape-hatch passthroughs now cover all five verbs (CLIENT-SDK-SPEC §12).** The generated `ApiClient` previously exposed only `get` and `post` escape-hatch methods; `put`, `patch`, and `delete` were absent. Services calling PUT/DELETE/PATCH routes via the escape hatch (rather than via typed `api.<group>.<action>()` methods) received a TypeScript compile error. The generator now emits matching `put`/`patch`/`delete` passthroughs that mirror the `post` shape exactly: same `body?: unknown` signature, same `escapePath()` tenant-awareness for T3 portal clients, same verbatim path pass-through for admin/T2 clients. `MinimalHttp` already carried these verbs since v4.2.0 — this fix wires them to the escape-hatch surface.

## [4.3.0] - 2026-06-19

### Added
- **Typed return types in the generated client (CLIENT-SDK-SPEC §10).** A route may now declare a response DTO via a `'response' => SomeDto::class` slot (plus optional `'collection' => true`). `php stone generate client` reflects the DTO's public typed properties into a TypeScript `interface` emitted in `src/types.ts`, and types the generated method `Promise<Dto>` (single) or `Promise<Dto[]>` (collection) with a matching `this.http.<verb><Dto[]>(...)` generic. Consumers call typed endpoints with **zero casts**. Routes with **no** `'response'` slot are unchanged — they keep the `ApiResponse` (= `unknown`) fallback, so the feature is fully incremental and graceful.
  - PHP→TS type mapping: `int`/`float`→`number`, `string`→`string`, `bool`→`boolean`, `?T`→`T | null` + optional `?`, `DateTimeInterface`→`string`, untyped/bare `array`→`unknown[]`, a `/** @var Foo[] */` (or `array<Foo>`) docblock array→`Foo[]`, a nested DTO class→its own interface (emitted recursively, deduped, cycle-safe), a string-backed enum→a string-literal union (other enums→`string`), union/intersection/`mixed`→`unknown`.
  - The route metadata pipeline (`RouteEntry`, `Router::normalizeRouteConfig`, `Router::addRoute`/`get`/`post`, `Router::getRouteMeta`) now threads the `response` and `collection` keys through to the generator. Backward-compatible additive change → MINOR bump 4.2.0 → 4.3.0.

## [4.2.0] - 2026-06-19

### Added
- **Generated client now supports PUT/DELETE/PATCH.** `php stone generate client` previously emitted a `Promise.reject(new Error('Unsupported HTTP method'))` stub for any non-GET/POST route, making every PUT/DELETE/PATCH endpoint uncallable platform-wide. The emitted `MinimalHttp` transport now has `put()`, `patch()`, and `delete()` methods that delegate to the same private `request()` as `post()` — identical auth-header injection, 401-refresh retry, and error handling across all verbs. The method-emission switch now emits real typed methods (`this.http.put/patch/delete(...)`) for these verbs. DELETE carries an optional body.

### Changed
- **`ApiResponse` generated type is now `unknown`** (was `Record<string, unknown> | unknown[] | null`). The old union's `unknown[]` member broke strict narrowing and forced consumers into `as unknown as X` double-casts; `unknown` lets consumers narrow with a single `as X`. (CLIENT-SDK-SPEC §6)

### Added (earlier in Unreleased)
- New `php stone generate contract` CLI command for auto-generating contract interfaces and DTOs from route handlers
- Uses PHP Reflection to extract public properties from route classes without requiring AI
- Automatically infers required/optional fields from `validation_rules()` method
- Generates typed Request/Response DTOs with `readonly` constructor parameters
- Supports `--dry-run` flag for previewing generated files
- Supports `--force` flag for overwriting existing contracts
- Can generate for a single route or all routes at once
- Skips routes that already have contracts unless `--force` is used

## [3.21.0] - 2026-05-01

### Fixed
- **CORS preflight blocked PUT/PATCH/DELETE from browsers.** `CorsMiddleware` defaulted `Access-Control-Allow-Methods` to `GET, POST, OPTIONS`, so any state-changing request from a browser failed preflight with "Did not find method in CORS header 'Access-Control-Allow-Methods'". Default widened to `GET, POST, PUT, PATCH, DELETE, OPTIONS`.
- `Application` now sources allowed methods from `ALLOWED_METHODS` env (falls back to the new wider default), matching the `ALLOWED_ORIGINS` pattern.
- Stale `Access-Control-Allow-Methods: POST, GET, OPTIONS` fallbacks in `src/Router.php` and `cli/cli-server-router.php` updated to match. These only fire on error/404 paths and the dev cli-server, but would have leaked the old narrow list and confused debugging.

### Notes
- No server-side authorization change — the methods header is browser-side only; server already accepts whatever the routes table declares. JWT/scope/tenant middleware unchanged.
- Browsers may continue to fail PUT/PATCH/DELETE for up to `Access-Control-Max-Age` (900s) after deploy due to cached preflights.

## [3.14.0] - 2026-03-22

### Added
- **Route scope support** — routes in `routes.php` can now declare a `scope` (e.g., `portal`, `admin`, `shared`)
- New `RouteEntry` value object (`src/Routing/RouteEntry.php`) to hold handler, scope, and alias metadata
- `Router::normalizeRouteConfig()` static method for parsing both old string format and new array format
- `Router::scope()` method for grouping scope-specific middleware:
  ```php
  $router->scope('portal', function($r) {
      $r->use(new GatewayTenantMiddleware());
  });
  ```
- `ScopeMiddlewareBuilder` class for clean middleware registration within a scope
- `Router::getRouteMeta()` and `Router::getKnownScopes()` methods for introspecting route metadata
- Scope metadata included in `$request['route']['scope']` during dispatch
- `--scope` flag for `php stone generate client` — generates client with only scope + shared routes
- Alias support: routes marked `'alias' => true` are routable but excluded from client generation
- Optional top-level `'scopes'` key in routes.php for documenting available scopes
- Scope-aware resource name extraction strips scope prefix (e.g., `/portal/invoices` → resource `invoices`)

### Changed
- `Router::loadRoutes()` now supports route values as arrays: `['handler' => class, 'scope' => '...', 'alias' => bool]`
- Legacy `RequestParser` (old Router) normalizes new array format via `normalizeRoutes()` for backward compatibility
- `extractResourceName()` and `pathToMethodName()` in generate-client now accept `$knownScopes` parameter
- Scope-specific middleware runs after global middleware but before route-specific middleware

## [2.9.0] - 2026-02-11

### Added
- Built-in `/health` endpoint in Router for automatic health checks
- Default health check returns `{"status": "ok", "service": "stonescriptphp-api", "timestamp": "<ISO8601>"}` format
- Platform APIs can still override `/health` with custom implementation if needed

## [2.4.3] - 2026-01-16

### Changed
- Removed serve/stop commands from framework CLI (these are application-level commands, not framework commands)
- Framework CLI now focuses on code generation and framework utilities

## [2.4.2] - 2026-01-08

### Repository Cleanup
- Cleaned up repository for open-source distribution
- Improved documentation structure
- Updated package metadata

### Documentation
- Fixed broken documentation links in README.md
- Updated version references throughout documentation
- Consolidated documentation links to point to https://stonescriptphp.org/docs
- Updated HLD.md to reflect current architecture and version

### Changed
- Documentation now primarily hosted on official website
- Local docs/ directory removed in favor of online documentation

## Previous Versions

For versions prior to 2.4.2, please refer to:
- [GitHub Releases](https://github.com/progalaxyelabs/StoneScriptPHP/releases)
- [Git commit history](https://github.com/progalaxyelabs/StoneScriptPHP/commits/main)

---

## Version History Summary

- **2.4.x** - Current stable release with production improvements
- **2.3.x** - Enhanced authentication and security features
- **2.2.x** - Caching system improvements
- **2.1.x** - CLI tools enhancement
- **2.0.x** - Major framework refactor with PostgreSQL-first architecture
- **1.x.x** - Initial stable releases

For detailed upgrade guides, visit: https://stonescriptphp.org/docs/upgrade
