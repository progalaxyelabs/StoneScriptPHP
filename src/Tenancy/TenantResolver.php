<?php

namespace StoneScriptPHP\Tenancy;

use StoneScriptPHP\Auth\AuthContext;

/**
 * Tenant Resolver
 *
 * Resolves the current tenant for TenantMiddleware, which puts it in
 * TenantContext. Tenant-scoped database functions take their tenant id from
 * TenantContext, so the only source allowed here is the VERIFIED token:
 *
 * - jwt: the tenant claims (tenant_id/tid, tenant_uuid/tuid, tenant_slug/tslug,
 *   tenant_db/tdb) of the token the auth middleware already verified.
 *
 * Removed in 17.0: the `header` (X-Tenant-ID / X-Tenant-UUID / X-Tenant-Slug),
 * `subdomain`, `domain` and `route` strategies. They let the request itself
 * choose the tenant, and they looked the tenant up with SQL built in PHP on a
 * raw PDO connection that bypassed Database::fn(). A platform that serves
 * public pages per tenant host resolves the host in its own route through a
 * PostgreSQL function (Database::fn), and never puts that result in
 * TenantContext. See docs/upgrading/UPGRADE-17.md.
 */
class TenantResolver
{
    /** Strategies that no longer exist, with the reason shown to the developer. */
    private const REMOVED_STRATEGIES = [
        'header' => 'it let a request header choose the tenant',
        'subdomain' => 'it let the request host choose the tenant',
        'domain' => 'it let the request host choose the tenant',
        'route' => 'it let a route parameter choose the tenant',
    ];

    /**
     * @param list<string> $strategies Resolution strategies in priority order. Only 'jwt' exists.
     * @throws \InvalidArgumentException For a removed or unknown strategy, at construction (boot), not per request.
     */
    public function __construct(private array $strategies = ['jwt'])
    {
        foreach ($this->strategies as $strategy) {
            if (isset(self::REMOVED_STRATEGIES[$strategy])) {
                throw new \InvalidArgumentException(sprintf(
                    "TenantResolver strategy '%s' was removed in StoneScriptPHP 17.0: %s. Only 'jwt' (the verified "
                    . 'token) may select the tenant. See docs/upgrading/UPGRADE-17.md.',
                    $strategy,
                    self::REMOVED_STRATEGIES[$strategy]
                ));
            }
            if ($strategy !== 'jwt') {
                throw new \InvalidArgumentException(sprintf("Unknown TenantResolver strategy '%s'. Only 'jwt' exists.", $strategy));
            }
        }
    }

    /**
     * Resolve the tenant of the current request.
     *
     * @param array $request Request array (unused by the jwt strategy; kept for the middleware contract)
     * @return Tenant|null Resolved tenant or null if the verified token names none
     */
    public function resolve(array $request): ?Tenant
    {
        foreach ($this->strategies as $strategy) {
            $tenant = $strategy === 'jwt' ? $this->resolveFromJWT() : null;
            if ($tenant !== null) {
                return $tenant;
            }
        }

        return null;
    }

    /**
     * Resolve tenant from the verified token's claims.
     */
    private function resolveFromJWT(): ?Tenant
    {
        $user = AuthContext::getUser();
        if (!$user) {
            return null;
        }

        // The verifiers and auth middlewares have already applied TenantClaimPolicy: a token that may not
        // choose a tenant on this API carries none of the claims read below (TenantClaimPolicy::isTenantClaim()),
        // so it resolves to no tenant here.
        $customClaims = $user->customClaims ?? [];

        $tenantId = $customClaims['tenant_id'] ?? $customClaims['tid'] ?? $user->tenant_id ?? null;

        if ($tenantId === null) {
            return null;
        }

        try {
            $payload = [
                'tenant_id' => $tenantId,
                'tenant_uuid' => $customClaims['tenant_uuid'] ?? $customClaims['tuid'] ?? null,
                'tenant_slug' => $customClaims['tenant_slug'] ?? $customClaims['tslug'] ?? null,
                'tenant_db' => $customClaims['tenant_db'] ?? $customClaims['tdb'] ?? null,
            ];

            // Add any other tenant claims to payload. The set read here is exactly the set
            // TenantClaimPolicy removes from tokens that may not choose a tenant on this API.
            foreach ($customClaims as $key => $value) {
                if (\StoneScriptPHP\Auth\TenantClaimPolicy::isTenantClaim($key)
                    && !in_array($key, \StoneScriptPHP\Auth\TenantClaimPolicy::TENANT_CLAIM_ALIASES, true)) {
                    $payload[$key] = $value;
                }
            }

            return Tenant::fromJWT($payload);
        } catch (\Exception $e) {
            log_error('TenantResolver: Failed to resolve from JWT - ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }
}
