<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Access;

/**
 * The answer of the access check for one person in one tenant. Only {@see self::ALLOWED} lets a request through;
 * every other value, including {@see self::UNAVAILABLE}, refuses.
 *
 * @since 19.0.0
 */
enum AccessVerdict: string
{
    /** Tenant usable, membership active, tenant user active. */
    case ALLOWED = 'allowed';
    /** The tenant is unknown or not provisioned (provisioning, failed, deprovisioned). */
    case TENANT_UNUSABLE = 'tenant_unusable';
    /** No membership row for this person in this tenant. */
    case NOT_A_MEMBER = 'not_a_member';
    /** The membership is suspended or removed. */
    case MEMBERSHIP_INACTIVE = 'membership_inactive';
    /** The tenant database has no user for this person, or the user is suspended or removed. */
    case USER_INACTIVE = 'user_inactive';
    /** The check could not be made (a database could not be read). Refused, retryable. */
    case UNAVAILABLE = 'unavailable';

    public function allowed(): bool
    {
        return $this === self::ALLOWED;
    }
}
