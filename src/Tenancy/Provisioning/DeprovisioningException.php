<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/** A deprovisioning step failed or the request was refused. Nothing after the named step ran; repeat the same request to resume. */
final class DeprovisioningException extends \RuntimeException
{
    public const STEP_VALIDATE = 'validate_request';
    public const STEP_STATUS = 'status_deprovisioning';
    public const STEP_MEMBERSHIPS = 'memberships_archived';
    public const STEP_TENANT_DATA = 'tenant_data_archived';
    public const STEP_DATABASE = 'database_removed';
    public const STEP_BUSINESS_ROWS = 'main_rows_archived';
    public const STEP_DONE = 'status_deprovisioned';

    /** Another request already took (or is taking) this tenant out of service. */
    public const REASON_CONFLICT = 'request_conflict';

    /** The tenant still has other active members: only the asking identity's own membership may be removed. */
    public const REASON_SHARED = 'shared_tenant';

    public function __construct(public readonly string $step, string $message, public readonly ?string $reasonCode = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
