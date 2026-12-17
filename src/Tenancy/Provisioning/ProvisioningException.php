<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * A provisioning (or staff-invite) step failed. $step names the step so a caller and the logs say
 * exactly where the sequence stopped; the message never contains secrets or response bodies.
 */
final class ProvisioningException extends \RuntimeException
{
    public const STEP_RESERVE = 'reserve_tenant';
    public const STEP_MAIN_TENANT = 'main_tenant_row';
    public const STEP_DATABASE = 'create_database';
    public const STEP_SEED_PRIVILEGES = 'seed_privileges';
    public const STEP_OWNER_USER = 'owner_user';
    public const STEP_MAIN_MEMBERSHIP = 'main_membership';
    public const STEP_AUTH_PROVISIONED = 'auth_provisioned';
    public const STEP_MAIN_PROVISIONED = 'main_provisioned';
    public const STEP_ADD_MEMBER = 'add_member';

    /** Machine-readable reason a route may map to a specific answer (the step alone is too coarse). */
    public const REASON_TENANT_REMOVED = 'tenant_removed';
    /** The idempotency key was first used by ANOTHER identity (never a new tenant, never that identity's tenant). */
    public const REASON_KEY_OTHER_IDENTITY = 'idempotency_key_other_identity';
    /** The key was used for a different request (e.g. another slug). */
    public const REASON_KEY_REUSED = 'idempotency_key_reused';
    /** The owner membership of the replayed tenant is removed, suspended or missing. */
    public const REASON_MEMBERSHIP_INACTIVE = 'membership_inactive';

    public function __construct(public readonly string $step, string $message, ?\Throwable $previous = null, public readonly ?string $reason = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
