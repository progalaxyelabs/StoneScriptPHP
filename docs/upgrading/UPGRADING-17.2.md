# Upgrading to 17.2.0: provision-tenant needs only an identity and a platform

`POST {prefix}/provision-tenant` no longer needs a tenant name. A tenant is a valid platform plus a valid identity;
the name comes later. This is the server half of ngx-stonescriptphp-client 9.0.0.

## The contract (current tenancy flow, `LEGACY_TENANCY=false`)

Request (JSON, Bearer = the caller's identity token):

| field | rule |
|---|---|
| `idempotency_key` | REQUIRED, max 64. The 9.0.0 client sends one stable key per identity. |
| `tenant_name` | OPTIONAL, max 255. Empty or absent = an unnamed tenant (the platform row stores `''`, auth stores NULL; needs an auth version that returns `is_tenant_owner`). |
| `allow_additional_tenant` | optional bool, default false. `true` skips every guard below and uses the client key as given. |
| everything else | unchanged (`oauth_state`, `display_name`, `email`, `phone`, `address`, ...). |

Answers:

| situation | HTTP | body |
|---|---|---|
| new tenant built | 201 | session envelope (`access_token`, `active_tenant`, `roles`, `privileges`, ...) |
| identity already owns a provisioned tenant, or a half-built one is resumed | 200 | same envelope, `message: "Tenant already provisioned"`. No second database. An unnamed request takes the existing tenant; a tenant created unnamed is never renamed by a replay. |
| a NAME is sent and matches none of the owned tenants | 409 | `error: tenant_already_exists` (unchanged) |
| the identity has a PENDING invitation on this platform | 409 | `error: invitation_pending` (also `error_code`). Nothing is created. |
| a build for this identity is running right now | 409 | `error: provision_in_progress`, `retryable: true`, header `Retry-After: 5`. Starts no second build. |
| the identity's earlier tenant was removed | 409 | `error: tenant_removed`. Send `allow_additional_tenant=true` to create a new one. |
| the key was first used by another identity | 409 | `error: idempotency_key_other_identity`. No tenant. |
| the key was used for a different request | 409 | `error: idempotency_key_reused` |
| the owner membership of the tenant is removed or suspended | 409 | `error: membership_inactive`. No token. |
| legacy implicit path (`LEGACY_TENANCY=true`, no `allow_additional_tenant`): the identity has an ACTIVE membership on the platform but none marked owner (old creators predate `is_tenant_owner`, default false, never backfilled) | 409 | `error: membership_exists`. Nothing built; the client goes to select-tenant. |
| membership lookup / invitation check could not be answered | 503 | `error: tenant_lookup_failed` or `invitation_check_failed`, `retryable: true`, `Retry-After: 5`. Nothing created. |
| a step failed | 500 | `correlation_id`, `step`; retry with the same key resumes |

`provision_in_progress` is answered at once (the route never waits on the lock). The client retries with the SAME key
after `Retry-After`.

## How one tenant per (identity, platform) is enforced

1. Owned provisioned tenants are listed through the membership authority first; one found is returned.
2. Otherwise the reservation key sent to auth / the builtin authority is DERIVED from `(platform_code, identity_id)`
   (`identityTenantKey()`), not taken from the client. Any client key therefore reaches the same reservation, so a
   half-built tenant resumes and a different key cannot start a second database. The client key is still required
   (it is the client's retry handle and is validated), but it is not what separates tenants.
3. A host-local file lock per (platform, identity) (`acquireProvisionLock()`) turns a concurrent duplicate into
   `provision_in_progress`. Across several hosts the derived key and the idempotent steps still prevent a second tenant.

Fail closed: when the owned-tenant lookup or the membership verification errors, the answer is `503
tenant_lookup_failed` (retryable), never "owns nothing" followed by a new reservation. A replayed tenant whose owner
membership is removed or suspended answers `409 membership_inactive` and no token. A client key already used by ANOTHER
identity answers `409 idempotency_key_other_identity` (built-in and external mode); it never attaches to the first
identity's tenant.

A tenant half-built by an OLD client under a random key: on the default (auto) path auth's `auto_provision` returns the
identity's existing owner tenant (half-built or not), and the sequence resumes it.

### Auth service requirements

This release requires an external auth service that implements the 17.2 tenancy contract. An older one refuses an
empty name (`invalid_tenant_name`), and every unnamed provision in external mode is then a 500. The contract:

- an empty tenant name is accepted and stored as unnamed;
- `auto_provision=true` (what the default path sends) returns the identity's existing active owner tenant instead of
  creating one; `allow_additional_tenant=true` sends no `auto_provision` (an explicit second business, allowed);
- the auth service enforces at most one auto-provisioned tenant per (platform, identity) under concurrency. There is
  no one-owner-tenant rule: one identity may legitimately own several businesses;
- a key used by another identity answers `idempotency_key_other_identity`; a half-built tenant resumes under any name;
  a removed/suspended owner membership answers `membership_inactive`. Auth's `error` code is carried into
  `ProvisioningException::$reason` and mapped to the 409s above.

Deploy order: the auth service (schema and code) BEFORE any platform runs 17.2.

## Pending invitations: platform wiring

Invitations live in the platform's own table, so the framework cannot read them. Provide either the hook
`pending_invitation` as a top-level `ExternalAuthConfig` option, `callable(string $identityId, string $email): bool`
(like `before_provision`), or override `ProvisionTenantRoute::hasPendingInvitation()`. Without either, nothing is
refused. A throwing check FAILS CLOSED: `503 invitation_check_failed` (retryable), nothing created. Auth holds no
invitations (table deprecated, functions dropped in auth migration 037), so the check is always platform-side.

## Platform overrides that still require `tenant_name`

A platform that subclasses `ProvisionTenantRoute` and re-declares `validation_rules()` with `tenant_name` as
`required` keeps requiring it until it changes. Each such override must: make `tenant_name` optional, wire
`pending_invitation`, and accept `''` in its own tenant-row column code (`tenants.name` stays `NOT NULL`, `''` is valid).

## Legacy flow (`LEGACY_TENANCY=true`)

`tenant_name` becomes optional. An existing membership is replayed ONLY when it is the identity's own ACTIVE owner
membership (`is_tenant_owner` true); a staff membership is never replayed as the owner (it was `memberships[0]`
before). An empty name replays that owner membership instead of a 409. `GET /api/auth/memberships` rows must carry
`is_tenant_owner` (an auth version that returns it). A row WITHOUT the field means "cannot tell": the request fails closed with a
retryable 503 `tenant_lookup_failed` (no replay, no new tenant). A failed memberships lookup is the same 503.
If the identity has an ACTIVE membership on the platform but none is marked owner (creators from before the owner flag
existed, which was added DEFAULT false and never backfilled, look like staff), the implicit path answers 409
`membership_exists` and builds nothing; the client goes to select-tenant. `allow_additional_tenant=true` still builds.
The lock, derived key, `invitation_pending` and the 409/503 codes above are current-flow only.

## HARD release rule

A platform takes 17.2 ONLY after the auth binary that returns `is_tenant_owner` in the memberships list is
LIVE. Before that, every legacy-flow provision gets 503 `tenant_lookup_failed`, and unnamed provisions are a 500.

## Code changes

- `ProvisioningException::$reason` (new, nullable) with the constants `REASON_TENANT_REMOVED`, `REASON_KEY_OTHER_IDENTITY`, `REASON_KEY_REUSED`, `REASON_MEMBERSHIP_INACTIVE`.
- `MembershipAuthority::reserveTenant()` gained a trailing `bool $autoProvision = false`; a custom implementation must add it. `ProvisionRequest::$autoProvision` (new, default false).
- `TenantProvisioningSequence::provision()` accepts an empty tenant name.
- New protected seams on `ProvisionTenantRoute`: `identityTenantKey()`, `hasPendingInvitation()`, `acquireProvisionLock()`.
