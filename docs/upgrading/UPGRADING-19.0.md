# Upgrading to 19.0

One rule, on every way in and every way of staying in: a person who is erased, unknown, suspended, removed or demoted
loses exactly that access at once and cannot get it back alone. If the check cannot be made, the answer is a refusal.

## What you must do

1. **Regenerate the tenancy SQL and deploy it** (`php stone generate tenancy`). New in the main database:
   `tenant_membership_status_history`, `tenancy_mark_pending` (tables), `tenancy_access_state`, `tenancy_mark_pending_save`,
   `tenancy_mark_pending_list`, `tenancy_mark_pending_done` (functions). `tenancy_set_membership_status` and
   `tenancy_mirror_membership_status` now take a reason and an actor (and, for the first, `p_owner_login_dead`); the
   migration `tenancy_status_history` removes the old two-argument versions. New in every tenant database:
   `tenant_user_set_status`, `tenant_user_get_status` (functions) and `user_status_history` (table).
   Order: the gateway deploys functions first, migrations second, table sync last. The new functions are plpgsql and
   only touch tables the sync creates, so run the main-database deploy and then `gateway:migrate-tenant` for every live tenant.
2. **The per-request check is on** whenever `require_api_token` is enabled. Every request with a tenant token reads the
   tenant status, the membership and the tenant user (answers kept 5 seconds, `tenant_access.ttl_seconds`). Until the
   functions of step 1 are deployed, such requests are answered 503 `access_check_unavailable`, never allowed.
3. **Any code that changed a membership status** by calling `MainTenantStore::setMembershipStatus()`,
   `MembershipAuthority::setMembershipStatus()` or `mirrorMembershipStatus()` should pass a reason and an actor (the
   defaults are empty and the database refuses an empty reason).
4. **Refresh without a claims provider** now mints a token with the identity only: no tenant, no role. The person selects
   the tenant again (`select-tenant` / `exchange`). A platform that wants the tenant kept across a refresh passes a
   claims provider that reads tenant and role from the database. Nothing is copied from the old token.
5. **Turning a person off** from your own code: use `TenantAccessMarker::mark()` (membership in the main database, then
   the user in the tenant database, retried from `tenancy_mark_pending` until done; call `retryPending()` from a timer).
   Never delete the row. Coming back is an explicit `mark(..., 'active', ...)`; nothing else (upsert, invite, queued job)
   sets a removed or suspended person active again, and a queued "active" never overwrites a later turn-off.
6. **Own service credential (optional, per platform).** Set `SERVICE_CLIENT_ID`, `SERVICE_KEY_FILE`, `SERVICE_KEY_ID`.
   The key file must be readable by its owner only (0600/0400) and by the PHP-FPM pool user: `chown <pool user> file; chmod 600 file`.
   When set, the shared platform secret is not read and not sent; setting both is a boot error; a missing, loose or
   unreadable key file stops boot. The token is short-lived, kept until 60 s before it ends and requested again once after a 401.
   Sent in `X-Service-Authorization`. Platforms needing code beyond configuration: none for tenancy; platforms that call
   `ExternalAuthServiceClient` / `AuthServiceClient` with the legacy `X-Platform-Secret` directly are not moved by this
   release (see "Not covered").

## The actor on every database call (second check inside SQL)

Every database function now checks its caller itself, in addition to the PHP middleware. The two checks do not depend on each other.

7. **Every SQL function takes `p_actor UUID, p_scope TEXT` as its first two parameters** and its first
   statement is `PERFORM framework_assert_actor(p_actor, p_scope, '<handles>', ...)`. A function HANDLES exactly one scope:
   - `system`: the actor is a platform or job account (the platform's own work);
   - `service`: the actor is a service or public-reader account;
   - `user`: the actor is a signed-in person (optionally only for their own rows, or only with a given role);
   - `helper`: a function whose name starts with `_`. It handles whatever scope it was passed, never starts a request (the gateway
     refuses `_` names), and is called only by the other three, which pass `p_actor, p_scope` on unchanged.
   The scope is never changed inside SQL. A function that takes a different scope than it handles raises `scope_not_handled`.
   A function that both the API and other SQL need is split in two: `_x` holds the logic (helper) and `x` is a thin entry that
   handles one scope and calls `_x` (the audit-trail functions `framework_audit_append`, `framework_audit_delete` and
   `framework_audit_erase_expired` are system-scope entries over `_framework_audit_*` helpers).
   A function that has its own `p_actor` (a text label) must rename it (the framework tenancy functions use `p_operator`).
   `php stone generate model` refuses a function without the two parameters. A function with a changed signature replaces the
   old one (the gateway drops the old overload), so deploy the function and its PHP caller together.
8. **`Database::fn()`, `fnTyped()`, `mutate()`, `mutateTyped()` and `Mutation::run()` take a required `Actor`.** Build it with
   `Actor::current()` (the person signed in on this request; refuses when nobody is), `Actor::fromUser($user)`, `Actor::identity($id)`,
   `Actor::service($id)`, `Actor::system($id)`, `Actor::platform()` (env `PLATFORM_ACTOR_ID`, scope `system`: jobs, workers, seeders)
   or `Actor::publicReader()` (env `PUBLIC_READER_ACTOR_ID`, scope `service`: visitor-facing reads).
   There is no null actor. Never build one from request input.
9. **Register the service accounts once per database.** Set `PLATFORM_ACTOR_ID` (and `PUBLIC_READER_ACTOR_ID` if you read
   public data). Run `php stone actors:register` after `gateway:migrate-main` for the main database; tenant databases are
   registered by the tenant provisioning seeder (`ServiceActorRegistry`); tenant databases that already exist are registered with
   `php stone actors:register --tenant=<uuid>` (one) or `--all-provisioned` (every tenant the main database lists as provisioned),
   after `gateway:migrate-tenant`. The first call into an empty database may be the
   platform registering itself (as `system`, kind `platform`, id = actor; allowed once while no active platform account exists).
   `framework_service_actors` and `framework_assert_actor` are now part of `php stone generate tenancy`.
10. **A route with no declared access answers 403 `access_not_enforced`** (router deny-by-default, logged). Declare each route
    public or authenticated. `RequireIssuerMiddleware` refuses a token without `issuer_type`; `PermissionMiddleware` and
    `RoleMiddleware` throw on an empty list instead of letting everyone through.

## Limits you must know (found in review)

- The per-request check runs only when `require_api_token` is enabled in `Application::run()`. A platform that wires
  `RequireApiTokenMiddleware` by hand, or relies only on `store_access` / `tenant_url_match`, has no check: add
  `new TenantAccessMiddleware(new AccessCheck(new DatabaseAccessReader()))` after it.
- It needs the local membership and the tenant `users` rows (`identity_id`, `status`) to exist. A platform on the legacy
  flow (`LEGACY_TENANCY=true`) that keeps memberships only in auth must backfill them before upgrading, or every tenant
  request is refused. The legacy flow's own token mint (`ExchangeRoute` legacy branch) does not run the access rule.
- Roles: a current-flow token (`roles[]`) is refused at once when it names a role the person no longer holds. A legacy
  token with a single `role_id` is not re-checked per request; a demotion reaches it at the next token (default 1 h).
- When auth confirms a turn-off but the local mirror write fails, the recorded drift (`tenancy_mirror_drift`) counts:
  `tenancy_access_state` returns the drift status, so the person is refused anyway.
- The service credential is validated when the membership authority is first built (the first tenancy request), not at
  PHP boot. The token is kept per object, so each request that builds a new authority asks auth once.
- `generate tenancy` now brings existing function files that still carry the generated header up to the template
  (`Updated:`), so the changed status functions replace the old ones; run it, then deploy functions and migrations.
- `TenantAccessMarker::retryPending()` has no timer of its own: call it from your scheduler. `drain()` compares ids as
  lowercase strings.

## Every way in and the proof

| Path | Rule | Proof |
|---|---|---|
| Request with a tenant token | tenant usable + membership active + tenant user active, else 403; unreadable = 503 | `TenantAccessRuleTest` (11 verdict cases, middleware, cache) |
| Token exchange / select-tenant / provision-tenant replay (`tenantSessionResponse`) | same rule read fresh (no cache) before a token is minted | `SelectTenantFlowTest::test_a_person_who_fails_the_access_rule_gets_no_token` |
| Cookie refresh | identity only; tenant and role never copied; provider re-reads; removed = refused; DB down = 503 and the old token stays usable | `RefreshClaimsReReadTest` (demoted and removed after 3 refreshes) |
| Persisted-session refresh | same claims rule | `RefreshClaimsReReadTest`, `RefreshKeepsIdentityTest` |
| Exchange keeps sign-in time | `auth_time` of the source token is carried | `RefreshClaimsReReadTest` |
| Dead login | user marked `removed` (row kept, history row written) | `tests/sql/run-tenancy-sql.sh` A2 |
| Upsert of a removed/suspended user | stays removed/suspended | `tests/sql/run-tenancy-sql.sh` A2 |
| Last-owner guard | refused for a live person; allowed for a dead owner with a reason | `tests/sql/run-tenancy-sql.sh` C, `TenantAccessRuleTest` |
| Queued restore | last word per person wins | `TenantAccessRuleTest::testQueuedRestoreCannotUndoALaterTurnOff` |
| Service call to auth | own key, short-lived token, retry once, fail closed | `ServiceCredentialTest` |

## Not covered by this release (other repositories or later)

- The central auth service (accepting `X-Service-Authorization` on its internal routes, the per-platform switch that
  refuses the old secret, the onboarding-status token, the queued un-revoke sweep) lives in its own repository.
- `ExternalAuthServiceClient`, `AuthServiceClient`, `TenantProvisioner` and `PlatformRegisterCommand` still send the legacy
  secret; only `AuthTenancyClient` (membership, tenant, provisioning calls) uses the service credential.
- Platforms must call `TenantAccessMarker` from their own erase and member-removal flows.
