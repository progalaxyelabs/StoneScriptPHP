<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * The membership authority's side of deprovisioning (reverse of markProvisioned / markProvisioningFailed).
 * Optional: when the caller IS the authority (the central auth service orchestrating a delete), it owns these
 * two steps itself and passes none; the sequence then records them as `skipped`.
 */
interface DeprovisionAuthority
{
    public function markDeprovisioning(string $tenantId, string $requestId): void;

    /** Called last, after the platform side is finished. */
    public function markDeprovisioned(string $tenantId, string $requestId): void;
}
