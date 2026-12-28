<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Middleware;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\Access\AccessCheck;
use StoneScriptPHP\Auth\Access\AccessVerdict;
use StoneScriptPHP\Routing\MiddlewareInterface;

/**
 * Every request with a tenant token passes the access rule: tenant usable, membership active, tenant user active.
 * A person who was removed, demoted out of the tenant, suspended or erased loses access on the next request (within
 * the check's few-seconds cache), whatever token they hold. When the check cannot be made the request is refused with
 * a retryable 503, never allowed.
 *
 * Runs after the token is verified. A request with no claims (public route) or no tenant (identity-only token) is not
 * ours: RequireApiTokenMiddleware decides those.
 *
 * @since 19.0.0
 */
final class TenantAccessMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly AccessCheck $check)
    {
    }

    public function handle(array $request, callable $next): ?ApiResponse
    {
        $claims = $request['jwt_claims'] ?? null;
        if (!is_array($claims) || $claims === []) {
            return $next($request);
        }
        $tenantId = $claims['tenant_id'] ?? null;
        if ($tenantId === null || $tenantId === '') {
            return $next($request);
        }
        $identityId = $claims['identity_id'] ?? $claims['user_id'] ?? $claims['sub'] ?? null;
        if (!is_string($tenantId) || !is_string($identityId) || $identityId === '') {
            return $this->refuse(403, 'Forbidden: this token names no person for the tenant', 'access_denied');
        }

        $verdict = $this->check->verdict($tenantId, $identityId);
        if ($verdict === AccessVerdict::ALLOWED) {
            // Current-flow tokens carry every role in roles[]: a role the person no longer holds is refused now,
            // not when the token expires.
            $roles = $claims['roles'] ?? null;
            if (is_array($roles) && $roles !== []) {
                $held = $this->check->rolesStillHeld($tenantId, $identityId, array_values(array_map('strval', $roles)));
                if ($held === null) {
                    return $this->refuse(503, 'Access check is temporarily unavailable. Try again shortly.', 'access_check_unavailable');
                }
                if ($held === false) {
                    return $this->refuse(403, 'Forbidden: a role of this token was taken away', 'access_denied');
                }
            }
            return $next($request);
        }
        if ($verdict === AccessVerdict::UNAVAILABLE) {
            return $this->refuse(503, 'Access check is temporarily unavailable. Try again shortly.', 'access_check_unavailable');
        }
        return $this->refuse(403, 'Forbidden: no access to this organization', 'access_denied');
    }

    private function refuse(int $code, string $message, string $error): ApiResponse
    {
        http_response_code($code);
        $response = new ApiResponse('error', $message, ['error' => $error], $code);
        $response->errorCode = $error;
        return $response;
    }
}
