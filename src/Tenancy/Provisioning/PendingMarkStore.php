<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * Tenant-user marks that could not be applied yet. One row per (tenant, identity): a newer mark replaces an older one,
 * so a queued "active" can never undo a later "removed".
 *
 * @since 19.0.0
 */
interface PendingMarkStore
{
    public function savePending(string $tenantId, string $identityId, string $status, string $reason, string $actor): void;

    /** @return list<array{tenant_id:string,identity_id:string,status:string,reason:string,actor:string,recorded_at:string}> oldest first */
    public function listPending(int $limit = 100): array;

    /** Forget the mark recorded at $recordedAt; a newer mark for the same person stays. */
    public function pendingDone(string $tenantId, string $identityId, string $recordedAt): void;
}
