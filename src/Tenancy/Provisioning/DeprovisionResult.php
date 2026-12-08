<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * Outcome of {@see TenantDeprovisioningSequence::deprovision()}. Ids, counts and statuses only: no personal data.
 */
final class DeprovisionResult
{
    /**
     * @param list<array{step:string,status:string,detail:array<string,mixed>}> $steps in execution order; status done|skipped
     * @param string|null $databaseRemovalId the gateway's removal id (null: the database was already gone)
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $requestId,
        public readonly bool $alreadyCompleted,
        public readonly array $steps,
        public readonly ?string $databaseRemovalId,
        public readonly int $archivedRows,
    ) {
    }
}
