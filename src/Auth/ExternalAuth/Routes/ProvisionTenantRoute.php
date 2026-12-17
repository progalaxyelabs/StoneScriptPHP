<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\ExternalAuth\Routes;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthServiceClient;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthConfig;
use StoneScriptPHP\Auth\TokenExchangeService;
use StoneScriptPHP\Auth\TokenExchangeException;
use StoneScriptPHP\Tenancy\TenantProvisioner;
use StoneScriptPHP\Tenancy\Provisioning\BuiltinMembershipAuthority;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseMainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseTenantDbSeeder;
use StoneScriptPHP\Tenancy\Provisioning\GatewayTenantDatabaseCreator;
use StoneScriptPHP\Tenancy\Provisioning\ProvisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\ProvisioningException;
use StoneScriptPHP\Tenancy\Provisioning\TenantPrivilegeSeed;
use StoneScriptPHP\Tenancy\Provisioning\TenantProvisioningSequence;
use StoneScriptPHP\Exceptions\ValidationException;
use StoneScriptPHP\Exceptions\FrameworkException;

/**
 * POST {prefix}/provision-tenant (PROTECTED)
 *
 * Creates a tenant for a logged-in user who has an identity but no tenant.
 *
 * Flow:
 *   1. Decode JWT — extract identity_id
 *   2. tenant_name (the auth contract — the only accepted field name for this;
 *      `store_name` was removed 2026-08-12) is validated `required` at the
 *      router edge before process() ever runs.
 *   3. Existing-tenant guard (the auth contract/S9, 2026-08-12): unless
 *      allow_additional_tenant=true, check whether this identity already has
 *      a membership on this platform (findExistingMembership()). If found AND
 *      its tenant_name matches (case/whitespace-insensitive) the name on THIS
 *      request, REPLAY that tenant (200) instead of generating a new uuid and
 *      provisioning a new (orphaned, on a retry) database — fixes a real bug:
 *      this used to run unconditionally, so a double-click/network retry
 *      physically provisioned a new, orphaned tenant database every time,
 *      even though step 5's idempotency_key handling correctly deduped the
 *      MEMBERSHIP. If found but the name DIFFERS, this is not a retry of the
 *      same request — it looks like a genuine attempt to register a second,
 *      differently-named tenant. Silently replaying the existing one would
 *      log the identity into a store they didn't ask for with no indication
 *      their actual request was never created, so this returns 409
 *      `tenant_already_exists` instead (the same error code downstream
 *      platforms already converged on independently).
 *   4. Generate tenant_id (or reuse the existing one from step 3), slug, db_schema.
 *   5. the auth contract: if oauth_state is present (and this is NOT a replay),
 *      call ExternalAuthServiceClient::promoteOAuthConnection() to commit the
 *      OAuth connection linkage before provisioning.
 *   6. Call provisioner->provision($data) — sequential platform steps
 *      (skipped entirely on replay — the tenant + database already exist):
 *        a. createTenantRecord()  — write tenant to main DB
 *        b. createDatabase()      — provision tenant DB via gateway
 *        c. runMigrations()       — run migrations (default no-op)
 *        d. seedData()            — platform-specific seeding (default no-op)
 *   7. Call auth's POST /api/internal/create-membership — idempotent on
 *      (identity_id, tenant_id); reports is_new_tenant=false on replay.
 *   8. Return full platform JWT envelope (the auth contract, framework-spec.md §6):
 *      access_token, token_type, expires_in, active_tenant, available_tenants[],
 *      active_role, available_roles[], identity {id, email, display_name},
 *      membership {id, tenant_id, role}
 *
 * Falls back to legacy before_provision / after_provision hooks when no
 * provisioner instance is provided (backward compatibility).
 *
 * A platform needing different idempotency/field/response-shape/OAuth
 * behavior than the above can now extend this class and register the
 * subclass via `ExternalAuthConfig`'s `provision_tenant_route_class` option
 * (see that property's docblock) — the constructor stays a normal 3+1-arg
 * DI constructor (for testability, same as every other ExternalAuth route),
 * and mintProvisionApiToken()/slugify()/generateUuid()/findExistingMembership()
 * are protected, not private, specifically so a subclass can override just
 * the piece it needs instead of reimplementing this whole class.
 *
 * @package StoneScriptPHP\Auth\ExternalAuth\Routes
 */
class ProvisionTenantRoute extends BaseExternalAuthRoute
{
    /**
     * the auth contract: the ONLY accepted field name for the tenant's display
     * name. `store_name` was removed entirely (2026-08-12) — it was never
     * part of any spec, and it's what drove real-world field-name divergence
     * between this framework default and downstream platform-specific
     * overrides. This route's current callers on the platforms have zero live
     * frontend traffic exercising it today (confirmed by a repo-wide search
     * across the platforms — no caller anywhere sends store_name to this route).
     * Required — see validation_rules(), same enforcement pattern as
     * idempotency_key below.
     */
    public string $tenant_name      = '';
    /** the auth contract S9 — required, client-generated UUID. Prevents double-creates on retry. */
    public string $idempotency_key  = '';
    /**
     * the auth contract. Optional. Present when this call follows an OAuth
     * confirm-signup — the Bearer token at this point is the short-lived
     * oauth_pending JWT confirm-signup issued. When set, process() calls
     * ExternalAuthServiceClient::promoteOAuthConnection() to commit the
     * OAuth connection linkage (oauth_pending_connections -> oauth_connections)
     * before creating the tenant membership. Added 2026-08-12 — a downstream
     * platform needed this for its OAuth-signup-then-provision handoff and
     * the framework had no equivalent, one of the reasons it reimplemented
     * this whole route instead of extending it.
     */
    public string $oauth_state      = '';
    /**
     * When true, skip the existing-tenant guard below and always provision a
     * genuinely new tenant even if the identity already has one for this
     * platform. Mirrors a pattern a downstream platform's own override
     * already used (an `allow_additional` field) for a "create a second
     * business/organization" flow that deliberately needs to skip the guard
     * below. Default false: the SAFE default is "prevent duplicate-tenant
     * creation on a double-click or network retry" — see the guard's own
     * comment in process() for the bug this fixes. Added 2026-08-12.
     */
    public bool $allow_additional_tenant = false;
    public string $display_name     = '';
    public string $email        = '';
    public string $phone        = '';          // preferred field name
    public string $phone_number = '';          // kept for backwards compat
    public string $address      = '';
    public string $city         = '';
    public string $state        = '';
    public string $pincode      = '';
    public string $country      = '';

    private ?TenantProvisioner $provisioner;

    public function __construct(
        ExternalAuthServiceClient $client,
        array $hooks,
        ExternalAuthConfig $config,
        ?TenantProvisioner $provisioner = null
    ) {
        parent::__construct($client, $hooks, $config);
        $this->provisioner = $provisioner;
    }

    /**
     * {@inheritdoc}
     */
    public function validation_rules(): array
    {
        return array_merge([
            'tenant_name'     => 'optional|string|max:255',   // optional since 17.2: empty = an unnamed tenant, named later
            'idempotency_key' => 'required|string|max:64',   // the auth contract S9
            'oauth_state'     => 'optional|string|max:512',
            'allow_additional_tenant' => 'optional|boolean',
            'display_name'    => 'optional|string|max:255',
            'email'        => 'optional|string|max:255',
            'phone'        => 'optional|string|max:50',
            'phone_number' => 'optional|string|max:50',   // backwards compat
            'address'      => 'optional|string|max:500',
            'city'         => 'optional|string|max:100',
            'state'        => 'optional|string|max:100',
            'pincode'      => 'optional|string|max:10',
            'country'      => 'optional|string|max:50',
        ], $this->config->extraValidation);
    }

    /**
     * {@inheritdoc}
     */
    public function process(): ApiResponse
    {
        // 1. Get identity from verified JWT (JwtAuthMiddleware already ran)
        $user = auth();
        if (!$user || !isset($user->user_id)) {
            return res_error('Authorization required', 401);
        }
        $identityId = (string) $user->user_id;

        // SECURITY: reject a token minted for a DIFFERENT platform before any
        // membership/tenant write happens — see PlatformCodeGuard's class
        // docblock for why this exists (shared auth issuer means the token's
        // signature/exp/iss alone never proved it was meant for THIS
        // platform). This must run before step 2 onward touches anything.
        if ($denial = $this->guardPlatformCode($user->platform_code)) {
            return $denial;
        }

        // tenant_name is OPTIONAL since 17.2 (validation_rules() above): an empty name means an unnamed tenant,
        // named later. idempotency_key stays required and is validated by the Router before process() runs.
        $resolvedName = trim($this->tenant_name);   // may be '' (an unnamed tenant)

        // Current tenancy flow (LEGACY_TENANCY=false): the framework's default sequence runs instead of the
        // legacy 14.x flow below. Platforms switch one at a time; LEGACY_TENANCY defaults to true.
        if (!$this->legacyTenancy()) {
            return $this->processTenancy($identityId, $user, $resolvedName);
        }

        // the auth contract/S9 — existing-tenant guard (2026-08-12 fix for a real,
        // confirmed bug, not a hypothetical): generateUuid() +
        // provisioner->provision() used to run UNCONDITIONALLY on every call,
        // before idempotency_key was ever checked against anything — a
        // double-click or network retry generated a BRAND NEW random uuid and
        // physically provisioned a real, orphaned tenant database for it every
        // single time, even though createMembership() (step 4 below) correctly
        // deduped the MEMBERSHIP row afterward via idempotency_key. The
        // orphaned database was never cleaned up — createDatabase() is only
        // idempotent BY uuid, and each retry used a different one.
        //
        // Two downstream platforms that hit this in production built their own
        // app-level guard around it independently (one a cache-based approach,
        // the other an existing-membership check equivalent to this one). This
        // generalizes that pattern into the framework itself. Bypassable via
        // allow_additional_tenant for platforms/flows that legitimately create
        // more than one tenant per identity (e.g. a "create a second
        // business/organization" flow).
        //
        // Fail-open on lookup error: this guard is a best-effort optimization
        // to avoid the orphaned-DB waste, not the dedup authority — auth's
        // createMembership() (idempotency_key-keyed) remains the real
        // correctness guarantee against duplicate MEMBERSHIPS either way.
        //
        // Name comparison (2026-08-12): MembershipObject.tenant_name is
        // already present on every row getMemberships() returns (the auth contract —
        // no extra lookup needed). A genuine double-click/retry resubmits the
        // exact same form state, so an existing membership whose tenant_name
        // matches THIS request's tenant_name (normalized: trim + casefold, to
        // tolerate trivial whitespace/case drift between two rapid-fire
        // submits rather than risk a false 409 on a real retry) is treated as
        // that same retry and replayed. A existing membership with a
        // DIFFERENT name is not a retry — see the class docblock's step 3 for
        // why that returns 409 instead of a silent, surprising replay.
        $existingMembership = null;
        if (!$this->allow_additional_tenant) {
            try {
                $existingMembership = $this->findExistingMembership();
            } catch (\DomainException $e) {
                log_warning('ProvisionTenantRoute: ' . $e->getMessage());
                return $this->codedError('membership_exists', 'You already belong to an organization on this platform. Select it instead of creating a new one.', 409);
            } catch (\UnexpectedValueException $e) {
                // FAIL CLOSED: "can't tell if this is the owner" must neither replay as owner nor build a new tenant.
                log_warning('ProvisionTenantRoute: existing-tenant guard cannot decide: ' . $e->getMessage());
                return $this->retryableError('tenant_lookup_failed', 'Could not verify your organizations. Retry shortly with the same idempotency_key.');
            }
        }

        if ($existingMembership !== null) {
            $sameName = $resolvedName === '' || mb_strtolower(trim($existingMembership['tenant_name'])) === mb_strtolower($resolvedName);
            if (!$sameName) {
                log_warning(
                    "ProvisionTenantRoute: identity={$identityId} already has tenant=" .
                    "{$existingMembership['tenant_id']} ({$existingMembership['tenant_name']}) — " .
                    "denying request for a differently-named tenant ({$resolvedName})"
                );
                return new ApiResponse(
                    'error',
                    'Tenant already exists',
                    ['error' => 'tenant_already_exists'],
                    409
                );
            }
        }

        $existingTenantId = $existingMembership['tenant_id'] ?? null;
        $isReplay = $existingTenantId !== null;

        // 2. Resolve tenant identifiers — a genuinely NEW uuid, or the
        // EXISTING tenant's id when the guard above found one. The db_schema
        // naming convention is deterministic ({platform}_{uuid}), so it's
        // recomputable for an existing tenant without an extra lookup.
        // tenant_slug is intentionally not generated here — it is optional and
        // not used for routing on shared-portal platforms. Platforms that need
        // subdomain routing should generate their own slug and set it in the
        // provisioner's createTenantRecord().
        $tenantId       = $isReplay ? $existingTenantId : $this->generateUuid();
        $tenantDbSchema = $this->config->platformCode . '_' . str_replace('-', '_', $tenantId);

        $phone = $this->phone ?: $this->phone_number; // accept either field name

        $data = [
            'identity_id'      => $identityId,
            'tenant_id'        => $tenantId,
            'platform_code'    => $this->config->platformCode,
            'tenant_name'      => $resolvedName,
            'tenant_slug'      => null,  // Optional — not generated by default
            'tenant_db_schema' => $tenantDbSchema,
            'display_name'     => $this->display_name ?: ($user->display_name ?? ''),
            'email'            => $this->email ?: ($user->email ?? ''),
            'phone'            => $phone,
            'phone_number'     => $phone,   // keep for seedData() compatibility
            'address'          => $this->address,
            'city'             => $this->city,
            'state'            => $this->state,
            'pincode'          => $this->pincode,
            'country'          => $this->country,
            'role'             => 'owner',
            // BUGFIX (2026-08-17): this route provisions a BRAND-NEW tenant —
            // the identity calling it IS that tenant's owner, structurally,
            // by construction. This key was missing entirely (despite
            // ExternalAuthServiceClient::createMembershipForInvite()'s own
            // docblock already claiming "ProvisionTenantRoute ... with an
            // explicit structural is_tenant_owner: true" — that claim was
            // aspirational, not actual), so auth defaulted is_tenant_owner to
            // false on every single tenant-creation call — confirmed in
            // production: 35/36 live memberships had is_tenant_owner=false,
            // including tenant creators. Never omit this on the creator path.
            'is_tenant_owner'  => true,
            // the auth contract/S9 — threaded to create-membership so auth can dedup
            // on replay and return the existing tenant instead of double-creating.
            'idempotency_key'  => $this->idempotency_key,
        ];

        // the auth contract — OAuth promote. Only on the genuinely-new-tenant path:
        // a replay means this identity already has a tenant, so any OAuth
        // connection linkage for it was already promoted on the ORIGINAL call
        // that created that tenant — repeating it here would be redundant, not
        // wrong, but there is nothing new to commit. Fatal if it fails on the
        // new-tenant path: without it, the OAuth connection is orphaned and the
        // identity cannot log in via that provider next time (see
        // ExternalAuthServiceClient::promoteOAuthConnection()'s docblock).
        if (!$isReplay && $this->oauth_state !== '') {
            $rawToken = $this->getBearerToken() ?? '';
            try {
                $promoteResult = $this->client->promoteOAuthConnection($this->oauth_state, $rawToken);
            } catch (\Throwable $e) {
                log_error('ProvisionTenantRoute: OAuth promote failed for state=' . $this->oauth_state . ': ' . $e->getMessage());
                return res_error('Failed to complete OAuth sign-in. Please try again.', 500);
            }
            // AuthServiceClient::executeCurl() only throws on a non-2xx HTTP
            // status — it never inspects the response body. If the auth
            // service ever answers 200 with {success:false} for a bad/expired
            // oauth_state (a real, defensible response shape — not a
            // hypothetical: a downstream platform's own hand-rolled version of
            // this exact call already checked for it), a bare try/catch alone
            // would silently treat that as success and provision a tenant with
            // an orphaned OAuth connection. Fixed 2026-08-12.
            if (!($promoteResult['success'] ?? false)) {
                $promoteErr = $promoteResult['message'] ?? 'unknown error';
                log_error('ProvisionTenantRoute: OAuth promote failed for state=' . $this->oauth_state . ': ' . $promoteErr);
                return res_error('Failed to complete OAuth sign-in. Please try again.', 500);
            }
        }

        // 3. Run provisioning. Skipped entirely on replay: the tenant record +
        // database already exist (that's what makes it a replay), re-running
        // provision() would at best no-op (createDatabase() 409s) and at worst
        // re-run seedData() against live data.
        //
        // before_provision then provisioner, NOT either/or (fixed 2026-08-12):
        // this used to be `elseif ($provisioner) {} elseif ($hook) {}` — mutually
        // exclusive, so before_provision was unreachable dead code for any
        // platform using a real TenantProvisioner (i.e. every modern platform;
        // hooks were a pre-provisioner-class mechanism). That mattered because
        // before_provision is exactly the seam a platform COMPOSING this route
        // (holding its own IRouteHandler that builds `new ProvisionTenantRoute(...)`
        // and delegates to process(), instead of duplicating this whole method to
        // get its own extra fields into the provisioner) needs: extra request
        // fields the composing wrapper reads off its OWN public properties
        // (fields this base class never declared, e.g. a platform-specific
        // biz_type or state_id) have to reach $data BEFORE provision($data) runs,
        // or seedData() never sees them. Running the hook first — on every call
        // that reaches this branch, provisioner or not — makes that possible
        // without reimplementing provisioning, the auth call, or the
        // response-building below. Both null: same no-op as before.
        if ($isReplay) {
            // No-op — see above.
        } else {
            if (isset($this->hooks['before_provision']) && is_callable($this->hooks['before_provision'])) {
                try {
                    $hookResult = ($this->hooks['before_provision'])($data);
                    if ($hookResult === false) {
                        return res_error('Tenant provisioning failed');
                    }
                    if (is_array($hookResult)) {
                        $data = array_merge($data, $hookResult);
                    }
                } catch (\Throwable $e) {
                    $correlationId = bin2hex(random_bytes(6));
                    log_error("before_provision hook failed [correlation_id=$correlationId]: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                    return res_error('Tenant provisioning failed (reference ' . $correlationId . ')');
                }
            }

            if ($this->provisioner !== null) {
                try {
                    $data = $this->provisioner->provision($data);
                } catch (\Throwable $e) {
                    log_error("TenantProvisioner::provision failed: " . $e->getMessage());

                    // Return structured validation errors for ValidationException (422)
                    if ($e instanceof ValidationException) {
                        return new ApiResponse(
                            'error',
                            $e->getMessage(),
                            null,
                            $e->getHttpStatusCode(),
                            $e->getValidationErrors()
                        );
                    }

                    // Return structured error with proper status code for other FrameworkExceptions
                    if ($e instanceof FrameworkException) {
                        return res_error($e->getMessage(), $e->getHttpStatusCode());
                    }

                    // Generic 500 for unexpected errors: the exception text stays in the log under the reference.
                    $correlationId = bin2hex(random_bytes(6));
                    log_error("Tenant provisioning failed [correlation_id=$correlationId]: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                    return res_error('Tenant provisioning failed (reference ' . $correlationId . ')');
                }
            }
        }

        // 4. Call auth to create membership (server-to-server)
        $platformSecret = $this->config->platformSecret;
        if (!$platformSecret) {
            log_error("provision-tenant: EXTERNAL_AUTH_CLIENT_SECRET not configured (required for auth service calls)");
            return res_error('Server configuration error', 500);
        }

        try {
            $result = $this->client->createMembership($data, $platformSecret);
        } catch (\Throwable $e) {
            log_error("create-membership failed: " . $e->getMessage());
            return res_error('Failed to create organization membership');
        }

        // 5. Call after_provision hook (legacy — no-op when using provisioner)
        if (isset($this->hooks['after_provision']) && is_callable($this->hooks['after_provision'])) {
            try {
                ($this->hooks['after_provision'])($result, $data);
            } catch (\Throwable $e) {
                log_error("after_provision hook failed: " . $e->getMessage());
            }
        }

        // Determine effective tenant data (idempotent replay returns existing tenant).
        // framework-spec.md §6: provision-tenant grants owner role + mints the
        // same API token that exchange would mint. The API token is minted here rather than
        // relayed from the auth service (which issues auth tokens, not API tokens).
        $tenantSlug = $data['tenant_slug'] ?? ($result['tenant_slug'] ?? null);

        // the auth contract/S9 idempotent replay: when the same idempotency_key is reused,
        // auth returns is_new_tenant=false + the EXISTING tenant_id.
        $isNewTenant       = $result['is_new_tenant'] ?? true;
        $effectiveTenantId = $result['tenant_id'] ?? $data['tenant_id'];
        $effectiveDbSchema = $result['tenant_db_schema'] ?? $result['db_schema'] ?? $data['tenant_db_schema'];
        $statusCode = $isNewTenant ? 201 : 200;
        $message    = $isNewTenant ? 'Tenant provisioned' : 'Tenant already provisioned';

        // framework-spec.md §6: provision grants 'owner' and mints an API token.
        // The API token is the authoritative platform token — not the auth service's access_token.
        // The auth service token ($result['access_token']) is an auth token (identity JWT);
        // we mint a platform API token so the client is immediately authorised without a
        // separate exchange call.
        $apiToken    = $this->mintProvisionApiToken($identityId, $effectiveTenantId, 'owner', $data);
        $activeRole  = 'owner';
        $activeTenant = [
            'id'        => $effectiveTenantId,
            'name'      => $data['tenant_name'],
            'slug'      => $tenantSlug,
            'db_schema' => $effectiveDbSchema,
        ];

        // No API token, no session. The auth service's access_token is an identity token: since
        // TenantClaimPolicy it never selects a tenant on this API, so relaying it (as before) handed the client
        // a token that silently ran every call outside the tenant it had just created. The tenant itself is
        // provisioned; a retry is idempotent and mints the token once signing works.
        if ($apiToken === null) {
            log_error('ProvisionTenantRoute: tenant ' . $effectiveTenantId . ' is provisioned but no API token could be '
                . 'signed (signing key/issuer configuration). The client must retry or exchange.');
            http_response_code(500);
            $failure = new ApiResponse('error', 'The tenant is provisioned, but this server could not sign its access '
                . 'token. Try again; if it keeps failing, check the API token signing key configuration.', [
                'error'         => 'api_token_unavailable',
                'active_tenant' => $activeTenant,
            ], 500);
            $failure->errorCode = 'api_token_unavailable';
            return $failure;
        }

        return new ApiResponse('ok', $message, [
            // API token (platform JWT) — the client uses this for all subsequent requests.
            'access_token'       => $apiToken,
            'token_type'         => 'Bearer',
            'expires_in'         => $this->config->exchangeTtl,

            // §6 session contract fields — client reads context from response, not token.
            'active_tenant'      => $activeTenant,
            'available_tenants'  => [$activeTenant],
            'active_role'        => $activeRole,
            'available_roles'    => [$activeRole],

            // Legacy / supplementary fields retained for backward compatibility.
            'identity' => [
                'id'           => $identityId,
                'email'        => ($data['email'] ?: null) ?: null,
                'display_name' => ($data['display_name'] ?: null) ?: null,
            ],
            'membership' => [
                'id'        => $result['membership_id'] ?? null,
                'tenant_id' => $effectiveTenantId,
                'role'      => $activeRole,
            ],
        ], $statusCode);
    }

    /**
     * The provisioning sequence for this request. Protected: a platform overrides this to pass its own hooks
     * (business columns, tenant seed data) or stores, never to change the order of the steps.
     */
    protected function buildTenancySequence(): TenantProvisioningSequence
    {
        $env = \StoneScriptPHP\Env::get_instance();
        $store = new DatabaseMainTenantStore();
        $slug = $env->DB_GATEWAY_PLATFORM ?? '';
        $schema = $env->DB_GATEWAY_TENANT_SCHEMA_NAME ?? 'tenant';
        $hooks = array_filter([
            'after_tenant_row' => $this->hooks['after_tenant_row'] ?? null,
            'seed_tenant' => $this->hooks['seed_tenant'] ?? null,
        ], 'is_callable');

        return new TenantProvisioningSequence(
            $this->membershipAuthority(),
            $store,
            new GatewayTenantDatabaseCreator($slug, $env->DB_GATEWAY_URL ?? '', (string) ($env->DB_GATEWAY_PLATFORM_TOKEN ?? ''), $schema),
            new DatabaseTenantDbSeeder(),
            $hooks,
            'owner',
            $slug !== '' ? $slug : null,
            $schema,
            $this->tenantPrivilegeSeed(),
        );
    }

    /**
     * The platform-wide privilege seed written into every new tenant database (`config/tenant-privileges.php`).
     * Protected so a platform can supply it another way.
     *
     * @return array<string,list<string>>
     */
    protected function tenantPrivilegeSeed(): array
    {
        return TenantPrivilegeSeed::fromFile(rtrim((string) ROOT_PATH, '/\\') . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'tenant-privileges.php');
    }

    private function processTenancy(string $identityId, object $user, string $tenantName): ApiResponse
    {
        $displayName = $this->display_name ?: (string) ($user->display_name ?? '');
        $email = $this->email ?: (string) ($user->email ?? '');
        $phone = $this->phone ?: $this->phone_number;
        $bearer = $this->getBearerToken();

        // Only one build per identity at a time. The lock is taken BEFORE the OAuth promote: the pending session is
        // single-use, so a duplicate that promoted first would burn it and answer oauth_session_used. A retry that
        // arrives while the first call is still working gets 409 provision_in_progress (retryable, same key).
        $release = $this->acquireProvisionLock($identityId);
        if ($release === null) {
            $busy = $this->codedError('provision_in_progress', 'Your organization is still being set up. Retry shortly with the same idempotency_key.', 409, ['retryable' => true]);
            $busy->headers['Retry-After'] = '5';
            return $busy;
        }
        try {
            return $this->processTenancyLocked($identityId, $bearer, $tenantName, $displayName, $email, $phone);
        } finally {
            $release();
        }
    }

    private function processTenancyLocked(string $identityId, ?string $bearer, string $tenantName, string $displayName, string $email, string $phone): ApiResponse
    {
        // Google sign-up: the Bearer token is the short-lived oauth_pending token. Promote the connection FIRST
        // and carry on with the access token auth returns (it is the identity token the authority needs and it
        // names the real identity). A promote that auth refuses stops here: nothing was provisioned.
        if ($this->oauth_state !== '') {
            // Standalone (builtin) platforms have no external identity provider to promote a Google sign-up with.
            if ($this->membershipAuthority() instanceof BuiltinMembershipAuthority) {
                return new ApiResponse('error', 'OAuth sign-up is not available on a standalone platform', ['error' => 'oauth_not_supported'], 400);
            }
            $promoted = $this->promoteOAuth((string) $bearer);
            if ($promoted instanceof ApiResponse) {
                return $promoted;
            }
            [$bearer, $identityId] = $promoted;
        }

        $profile = ['email' => $email, 'display_name' => $displayName];

        // One tenant per (identity, platform), enforced HERE and not only through the client's key:
        //  - an identity that already OWNS a provisioned tenant gets that tenant back (idempotent). An empty
        //    tenant_name accepts any owned tenant; a name must match one, else 409 tenant_already_exists;
        //  - a half-built tenant resumes: the key used for the reservation is derived from (platform, identity)
        //    (see identityTenantKey()), so a different client key still reaches the same auth reservation;
        //  - allow_additional_tenant=true bypasses both and uses the client's own key.
        if (!$this->allow_additional_tenant) {
            $replay = $this->replayOwnedTenant($identityId, $bearer, $tenantName, $profile);
            if ($replay !== null) {
                return $replay;
            }

            // A pending invitation means the identity should join that tenant, not create one: nothing is created.
            // FAIL CLOSED: a check that cannot be answered is a retryable 503, never "no invitation".
            try {
                $invited = $this->hasPendingInvitation($identityId, $email);
            } catch (\Throwable $e) {
                log_error('ProvisionTenantRoute: pending_invitation check failed (refusing, retryable): ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                return $this->retryableError('invitation_check_failed', 'Could not check for a pending invitation. Retry shortly with the same idempotency_key.');
            }
            if ($invited) {
                return $this->codedError('invitation_pending', 'You have a pending invitation on this platform. Accept it instead of creating a new organization.', 409);
            }
        }

        return $this->runTenancySequence($identityId, $bearer, $tenantName, $displayName, $email, $phone);
    }

    /** A retryable failure: 503 with a machine code and Retry-After. Nothing was created. */
    private function retryableError(string $code, string $message): ApiResponse
    {
        $r = $this->codedError($code, $message, 503, ['retryable' => true]);
        $r->headers['Retry-After'] = '5';
        return $r;
    }

    /**
     * Owned provisioned tenant for this identity as a session response, or null when there is none to replay.
     * An empty requested name takes any owned tenant; a name must match one of them, else 409 tenant_already_exists.
     * A tenant that was created unnamed is never renamed by a replay. FAIL CLOSED: a membership lookup that errors
     * is a retryable 503 (never "none found" followed by a reservation), and a tenant whose membership is not
     * ACTIVE (removed, suspended) is never replayed into a token: 409 membership_inactive.
     *
     * @param array{email:string,display_name:string} $profile
     */
    private function replayOwnedTenant(string $identityId, ?string $bearer, string $tenantName, array $profile): ?ApiResponse
    {
        try {
            $ownedTenants = $this->findOwnedTenants($identityId, $bearer);
        } catch (\Throwable $e) {
            log_error('ProvisionTenantRoute: existing-tenant lookup failed (refusing, retryable): ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return $this->retryableError('tenant_lookup_failed', 'Could not look up your organizations. Retry shortly with the same idempotency_key.');
        }
        if ($ownedTenants === []) {
            return null;
        }
        $matched = false;
        foreach ($ownedTenants as $owned) {
            $ownedName = mb_strtolower(trim($owned['tenant_name']));
            if (!($tenantName === '' || $ownedName === '' || $ownedName === mb_strtolower($tenantName))) {
                continue;
            }
            $matched = true;
            try {
                $active = $this->membershipAuthority()->verifyMembership($identityId, $bearer, $owned['tenant_id']);
            } catch (\Throwable $e) {
                log_error('ProvisionTenantRoute: membership verification failed (refusing, retryable): ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                return $this->retryableError('tenant_lookup_failed', 'Could not verify your membership. Retry shortly with the same idempotency_key.');
            }
            if ($active !== null) {
                return $this->tenantSessionResponse($identityId, $active, $profile, 'Tenant already provisioned', 200);
            }
        }
        if ($matched) {
            return $this->codedError('membership_inactive', 'Your membership of this organization is not active.', 409);
        }
        log_warning("ProvisionTenantRoute: identity={$identityId} already owns " . count($ownedTenants) . ' tenant(s) - denying a differently named tenant');
        return new ApiResponse('error', 'Tenant already exists', ['error' => 'tenant_already_exists'], 409);
    }

    /**
     * The reservation key. By default derived from (platform, identity), so every provision call of one identity on
     * one platform reaches the SAME auth reservation whatever key the client sent: a different key can never start a
     * second database, and a half-built tenant is resumed. allow_additional_tenant uses the client key as given.
     */
    protected function identityTenantKey(string $identityId): string
    {
        if ($this->allow_additional_tenant) {
            return $this->idempotency_key;
        }
        return 'idp1-' . substr(hash('sha256', $this->config->platformCode . '|' . $identityId), 0, 48);
    }

    /**
     * Does this identity have a PENDING invitation on this platform? Invitations are a platform-owned table
     * (`php stone generate invitations`), so the framework cannot read them itself: a platform supplies the check as
     * the `pending_invitation` hook, `callable(string $identityId, string $email): bool`, or overrides this method.
     * Without either, nothing is refused. A throwing check FAILS CLOSED: the caller answers a retryable 503
     * (invitation_check_failed) and creates nothing.
     *
     * @throws \Throwable when the check cannot be answered
     */
    protected function hasPendingInvitation(string $identityId, string $email): bool
    {
        $hook = $this->hooks['pending_invitation'] ?? null;
        if (!is_callable($hook)) {
            return false;
        }
        return (bool) $hook($identityId, $email);
    }

    /**
     * Take the per-(platform, identity) provisioning lock without waiting. Returns the release callable, or null when
     * another build holds it. It is a host-local file lock (php-fpm on one host); across hosts the derived key and the
     * idempotent steps still prevent a second tenant. A lock file that cannot be opened fails OPEN (logged).
     * Protected: a platform with several hosts may substitute a shared lock.
     *
     * @return (callable():void)|null
     */
    protected function acquireProvisionLock(string $identityId): ?callable
    {
        $path = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ss-provision-' . hash('sha256', $this->config->platformCode . '|' . $identityId) . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            log_warning('ProvisionTenantRoute: provisioning lock file could not be opened; continuing without it');
            return static function (): void {
            };
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return static function () use ($handle): void {
            flock($handle, LOCK_UN);
            fclose($handle);
        };
    }

    /** An error response carrying the machine code both in data.error and in error_code. */
    private function codedError(string $code, string $message, int $status, array $extra = []): ApiResponse
    {
        $r = new ApiResponse('error', $message, array_merge(['error' => $code], $extra), $status);
        $r->errorCode = $code;
        return $r;
    }

    private function runTenancySequence(string $identityId, ?string $bearer, string $tenantName, string $displayName, string $email, string $phone): ApiResponse
    {
        try {
            $result = $this->buildTenancySequence()->provision(new ProvisionRequest(
                $tenantName,
                $this->identityTenantKey($identityId),
                $identityId,
                $bearer,
                $displayName !== '' ? $displayName : null,
                null,
                [
                    'email' => $email, 'phone' => $phone, 'address' => $this->address, 'city' => $this->city,
                    'state' => $this->state, 'pincode' => $this->pincode, 'country' => $this->country,
                ],
                !$this->allow_additional_tenant,
            ));
        } catch (ProvisioningException $e) {
            // Answers the caller can act on are 409s with a distinct code, never a 500.
            $conflicts = [
                ProvisioningException::REASON_TENANT_REMOVED => 'Your previous organization on this platform was removed. Send allow_additional_tenant=true to create a new one.',
                ProvisioningException::REASON_KEY_OTHER_IDENTITY => 'This idempotency_key was already used by another account. Use a key of your own.',
                ProvisioningException::REASON_KEY_REUSED => 'This idempotency_key was already used for a different request.',
                ProvisioningException::REASON_MEMBERSHIP_INACTIVE => 'Your membership of this organization is not active.',
            ];
            if ($e->reason !== null && isset($conflicts[$e->reason])) {
                return $this->codedError($e->reason, $conflicts[$e->reason], 409);
            }
            $correlationId = bin2hex(random_bytes(6));
            log_error("Tenant provisioning stopped at step {$e->step} [correlation_id=$correlationId]: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return new ApiResponse('error', 'Tenant provisioning failed (reference ' . $correlationId . '). Retry with the same idempotency_key to resume.', [
                'step' => $e->step,
                'correlation_id' => $correlationId,
            ], 500);
        } catch (\Throwable $e) {
            $correlationId = bin2hex(random_bytes(6));
            log_error("Tenant provisioning failed [correlation_id=$correlationId]: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return res_error('Tenant provisioning failed (reference ' . $correlationId . ')');
        }

        // The tenant is provisioned: answer exactly as select-tenant does (all known roles read from the tenant
        // database, roles[] + platform_code on the token, privilege union in the body). A replay is a 200.
        $replay = $result->alreadyProvisioned || $result->replay;
        $membership = ['membership_id' => $result->membershipId, 'tenant_id' => $result->tenantId, 'tenant_name' => $tenantName, 'tenant_slug' => null, 'tenant_db_name' => $result->tenantDbName];
        if ($replay) {
            // A replayed (derived-key) reservation may belong to a creator whose membership was since removed or
            // suspended: never turn that into an owner token. Use the verified row (it carries the stored name).
            try {
                $active = $this->membershipAuthority()->verifyMembership($identityId, $bearer, $result->tenantId);
            } catch (\Throwable $e) {
                log_error('ProvisionTenantRoute: membership verification failed (refusing, retryable): ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                return $this->retryableError('tenant_lookup_failed', 'Could not verify your membership. Retry shortly with the same idempotency_key.');
            }
            if ($active === null) {
                return $this->codedError('membership_inactive', 'Your membership of this organization is not active.', 409);
            }
            $membership = $active;
        }
        $response = $this->tenantSessionResponse(
            $identityId,
            $membership,
            ['email' => $email, 'display_name' => $displayName],
            $result->alreadyProvisioned ? 'Tenant already provisioned' : 'Tenant provisioned',
            $replay ? 200 : 201
        );
        if ($response->status === 'ok' && is_array($response->data)) {
            $response->data['identity'] = ['id' => $identityId, 'email' => $email ?: null, 'display_name' => $displayName ?: null];
        }
        return $response;
    }

    /**
     * Commit the Google sign-up (oauth_pending -> oauth_connections) and return [access token, identity id], or an
     * error response. The access token is read from auth's promote response; its identity_id claim is taken from the
     * payload (the token comes straight from auth over the configured, authenticated channel and is verified by auth
     * again on every later call that carries it).
     *
     * @return array{0:string,1:string}|ApiResponse
     */
    private function promoteOAuth(string $pendingToken): array|ApiResponse
    {
        try {
            $r = $this->client->promoteOAuthConnection($this->oauth_state, $pendingToken);
        } catch (\StoneScriptPHP\Auth\Client\AuthServiceException $e) {
            log_error('ProvisionTenantRoute: OAuth promote refused by auth: ' . $e->getMessage());
            // Only auth's specific "already used" answer means the single-use pending session was consumed by an
            // earlier attempt ("OAuth session not found or already used"). Any other 400 (expired, malformed) is a
            // plain promote failure: sign in with Google again.
            if ($e->getCode() === 400 && stripos($e->getMessage(), 'already used') !== false) {
                return new ApiResponse('error', 'This Google sign-in was already completed. Sign in again, then retry with the same idempotency_key.', ['error' => 'oauth_session_used'], 409);
            }
            if ($e->getCode() === 400) {
                return new ApiResponse('error', 'Google sign-in could not be completed. Please sign in with Google again.', ['error' => 'oauth_promote_failed'], 400);
            }
            return res_error('Failed to complete OAuth sign-in. Please try again.', 502);
        } catch (\Throwable $e) {
            log_error('ProvisionTenantRoute: OAuth promote failed: ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return res_error('Failed to complete OAuth sign-in. Please try again.', 502);
        }

        $r = is_array($r['data'] ?? null) ? $r['data'] : $r;
        $token = $r['access_token'] ?? null;
        if (($r['success'] ?? true) === false || !is_string($token) || $token === '') {
            log_error('ProvisionTenantRoute: OAuth promote returned no usable access token');
            return res_error('Failed to complete OAuth sign-in. Please try again.', 502);
        }
        // The promoted token is verified like every other identity token (signature, expiry, issuer via the JWKS
        // validator) before its identity is trusted.
        try {
            $claims = $this->validatePromotedToken($token);
        } catch (\Throwable $e) {
            log_error('ProvisionTenantRoute: the promoted access token did not validate: ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return res_error('Failed to complete OAuth sign-in. Please try again.', 502);
        }
        $identity = (string) ($claims['identity_id'] ?? $claims['sub'] ?? '');
        if ($identity === '') {
            log_error('ProvisionTenantRoute: the promoted access token names no identity');
            return res_error('Failed to complete OAuth sign-in. Please try again.', 502);
        }
        return [$token, $identity];
    }

    /**
     * Validate the promoted access token against the auth service's JWKS (the same validator ExchangeRoute uses).
     * Protected: tests and platforms may override.
     *
     * @return array<string,mixed> the verified claims
     * @throws \Throwable when the token does not validate
     */
    protected function validatePromotedToken(string $token): array
    {
        return (new TokenExchangeService())->validateIdentityToken($token, $this->config->jwksUrl, $this->config->authIssuer);
    }

    /**
     * The tenants this identity already OWNS on this platform (provisioned, active).
     *
     * @return list<array{membership_id:string,tenant_id:string,tenant_name:string,tenant_slug:?string,tenant_db_name:string,is_tenant_owner:bool}>
     * @throws \Throwable when the lookup fails: the caller must NOT treat that as "owns nothing" (fail closed)
     */
    private function findOwnedTenants(string $identityId, ?string $bearer): array
    {
        $owned = [];
        foreach ($this->membershipAuthority()->listMemberships($identityId, $bearer) as $row) {
            if ($row['is_tenant_owner']) {
                $owned[] = $row;
            }
        }
        return $owned;
    }

    /**
     * Best-effort check: does this identity already have ANY membership for
     * this platform? Used by the existing-tenant guard in process() (see its
     * comment for the real, confirmed bug this fixes — orphaned tenant
     * databases from unconditional provisioning on retry, and for the
     * same-name-replay-vs-different-name-409 distinction added 2026-08-12).
     *
     * Returns `['tenant_id' => string, 'tenant_name' => string]` for the
     * first membership found (both fields are always present on
     * MembershipObject per the auth contract — no extra lookup needed for the name),
     * or null if none found, no Bearer token is present, or the lookup
     * itself failed — every null case is treated as fail-open by process()
     * (proceed to provision), never fail-closed, since this guard is a
     * best-effort optimization, not the dedup authority (createMembership()'s
     * idempotency_key handling is).
     *
     * Protected — override seam for a platform wanting different
     * existing-tenant resolution (e.g. filtering by membership status, or by
     * a specific tenant_id rather than "the first one found").
     *
     * @return array{tenant_id: string, tenant_name: string}|null
     * @throws \UnexpectedValueException lookup failed or a row lacks is_tenant_owner (fail closed: caller answers 503)
     */
    protected function findExistingMembership(): ?array
    {
        $rawToken = $this->getBearerToken();
        if ($rawToken === null) {
            return null;
        }

        try {
            $response = $this->client->getMemberships($rawToken);
        } catch (\Throwable $e) {
            throw new \UnexpectedValueException('membership lookup failed: ' . $e->getMessage(), 0, $e);
        }

        // Only the identity's OWN owner membership may be replayed as the owner of a tenant. A staff membership
        // (is_tenant_owner false or absent) or a non-active one must never become an owner token, so it is skipped
        // (fail closed): without an owner membership the request falls through to a normal provision.
        $membership = null;
        $anyActive = false;
        foreach ((array) ($response['memberships'] ?? []) as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            if (!array_key_exists('is_tenant_owner', $candidate) || $candidate['is_tenant_owner'] === null) {
                // Auth (>= #10949) always sends the field. Missing = cannot tell: neither replay nor build.
                throw new \UnexpectedValueException('membership row has no is_tenant_owner field');
            }
            $isOwner = filter_var($candidate['is_tenant_owner'], FILTER_VALIDATE_BOOLEAN);
            $status = $candidate['status'] ?? 'active';
            if ($status === 'active') {
                $anyActive = true;
            }
            if ($isOwner && $status === 'active') {
                $membership = $candidate;
                break;
            }
        }
        if ($membership === null && $anyActive) {
            // Legacy creators predate the owner flag (default false, never backfilled) and look like staff.
            // Never build a new tenant for an identity that already belongs to one: send it to select-tenant.
            throw new \DomainException('identity already has an active membership on this platform but none is marked owner');
        }
        $tenantId = $membership['tenant_id'] ?? null;
        if ($tenantId === null || $tenantId === '') {
            return null;
        }

        return [
            'tenant_id'   => (string) $tenantId,
            'tenant_name' => (string) ($membership['tenant_name'] ?? ''),
        ];
    }

    /**
     * Mint a platform API token immediately after provisioning.
     *
     * This gives the client a usable API token without requiring a separate exchange call.
     * Per framework-spec.md §6: "provision-tenant grants owner and mints the same
     * API token that exchange would mint."
     *
     * Returns null if the signing key is not configured or signing fails; the caller
     * then answers 500 `api_token_unavailable` (the auth service's access_token is an
     * identity token and is never relayed in its place: it carries no tenant here).
     *
     * Protected (not private) — a platform substituted via
     * `provision_tenant_route_class` (see ExternalAuthConfig::$provisionTenantRouteClass)
     * can override just this customization point (e.g. to mint a different
     * token shape) without reimplementing all of process(). Was private until
     * 2026-08-12; confirmed via `git log --all -p` that no downstream platform
     * ever attempted `extends ProvisionTenantRoute` before this fix — real
     * platforms instead reimplemented the entire route from scratch as
     * a standalone IRouteHandler, in part because this and the two methods
     * below were unreachable from a subclass either way.
     */
    protected function mintProvisionApiToken(
        string $identityId,
        string $tenantId,
        string $role,
        array $data
    ): ?string {
        if (empty($this->config->signingPrivateKeyPath)) {
            return null;
        }

        $claims = [
            'sub'          => $identityId,
            'identity_id'  => $identityId,
            'tenant_id'    => $tenantId,
            'email'        => ($data['email'] ?: null) ?: null,
            'display_name' => ($data['display_name'] ?: null) ?: null,
            'platform_code' => $this->config->platformCode,
        ];

        try {
            $service = new TokenExchangeService();
            return $service->exchangeApiToken($claims, $role, [
                'private_key_path'       => $this->config->signingPrivateKeyPath,
                'private_key_passphrase' => $this->config->signingPrivateKeyPassphrase,
                'issuer'                 => $this->config->signingIssuer,
                'ttl'                    => $this->config->exchangeTtl,
                // platform_code is not an identity claim the minter copies from $claims: carry it explicitly so
                // the token is bound to this platform (TenantClaimPolicy compares it with this same value).
                'custom_claims'          => ['platform_code' => $this->config->platformCode],
            ]);
        } catch (TokenExchangeException $e) {
            log_error('ProvisionTenantRoute: API token minting failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Generate a URL-safe slug from a store name.
     *
     * Protected (not private) — same override-seam rationale as
     * mintProvisionApiToken() above.
     */
    protected function slugify(string $name): string
    {
        $slug = mb_strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
        $slug = preg_replace('/[\s-]+/', '-', $slug);
        $slug = trim($slug, '-');
        return $slug ?: 'store-' . substr($this->generateUuid(), 0, 8);
    }

    /**
     * Generate a UUID v4 string.
     *
     * Protected (not private) — same override-seam rationale as
     * mintProvisionApiToken() above (e.g. a platform needing deterministic
     * UUIDs in tests, or a different generation strategy).
     */
    protected function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
