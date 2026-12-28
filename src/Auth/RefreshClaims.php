<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

/**
 * Which claims of an old refresh token may travel into a new token.
 *
 * Only WHO the person is travels: identity fields and the original sign-in time. WHAT the person may do (tenant,
 * role, roles, privileges) never travels: a refresh token is kept for months, and a member who was removed or
 * demoted in between would keep the old access through every rotation. Tenant and role are read again from the
 * database by a claims provider (see RefreshTokenIssuer and RefreshRoute); with no provider, or when the provider
 * cannot read them, the new token carries none and the person selects a tenant again.
 *
 * @since 19.0.0
 */
final class RefreshClaims
{
    /** Claims that say who the person is. Never a tenant, a role or a privilege. */
    public const IDENTITY_FIELDS = ['user_id', 'sub', 'identity_id', 'auth_time', 'platform_code', 'email', 'name', 'display_name'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed> only the identity fields that are present
     */
    public static function identityOnly(array $claims): array
    {
        return array_intersect_key($claims, array_flip(self::IDENTITY_FIELDS));
    }
}
