<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

use StoneScriptPHP\Database;
use StoneScriptPHP\Persistence\LogSanitizer;

/**
 * Turns a person off (or back on) in BOTH databases: the membership in the platform main database and the user in the
 * tenant database. Nothing is deleted; each change writes a history row with reason and actor.
 *
 * Order: membership first (it carries the last-owner rule, so a refusal changes nothing), then the tenant user. The
 * tenant-user mark is written to the pending list before it is tried and cleared only when applied, so a failure is
 * retried by {@see retryPending()} until it succeeds. The pending list keeps the LAST word per person: a queued
 * "active" can never undo a later "removed".
 *
 * A person with no tenant user (never entered the tenant) has nothing to turn off there: that counts as done.
 *
 * @since 19.0.0
 */
final class TenantAccessMarker
{
    /** @var callable(string,string,string,string,string):void */
    private $tenantUserSetter;

    /**
     * @param (callable(string,string,string,string,string):void)|null $tenantUserSetter (tenantId, identityId, status, reason, actor);
     *        throws on failure. Default: tenant_user_set_status in the routed tenant database.
     */
    public function __construct(
        private readonly MainTenantStore $main,
        private readonly PendingMarkStore $pending,
        ?callable $tenantUserSetter = null,
    ) {
        $this->tenantUserSetter = $tenantUserSetter ?? static function (string $tenantId, string $identityId, string $status, string $reason, string $actor): void {
            TenantDbScope::run($tenantId, static fn (): array => Database::fn('tenant_user_set_status', [$identityId, $status, $reason, $actor], \StoneScriptPHP\Auth\Actor::platform()));
        };
    }

    /**
     * @return bool true when both databases carry the mark now; false when the tenant-user step is queued for retry
     * @throws \RuntimeException when the membership step is refused or fails (nothing was changed)
     */
    public function mark(string $tenantId, string $identityId, string $status, string $reason, string $actor, bool $ownerLoginDead = false): bool
    {
        if (!in_array($status, ['active', 'suspended', 'removed'], true)) {
            throw new \InvalidArgumentException('status must be active, suspended or removed');
        }
        if (trim($reason) === '' || trim($actor) === '') {
            throw new \InvalidArgumentException('reason and actor are required');
        }
        $membership = $this->main->findMembership($tenantId, $identityId);
        if ($membership !== null && $membership['status'] !== $status) {
            $this->main->setMembershipStatus($membership['id'], $status, $reason, $actor, $ownerLoginDead);
        }
        $this->pending->savePending($tenantId, $identityId, $status, $reason, $actor);
        return $this->drain($tenantId, $identityId) === 0;
    }

    /** Apply every queued mark. @return int how many are still queued afterwards */
    public function retryPending(int $limit = 100): int
    {
        $left = 0;
        foreach ($this->pending->listPending($limit) as $row) {
            if (!$this->apply($row)) {
                $left++;
            }
        }
        return $left;
    }

    private function drain(string $tenantId, string $identityId): int
    {
        $left = 0;
        foreach ($this->pending->listPending(1000) as $row) {
            if ($row['tenant_id'] === $tenantId && $row['identity_id'] === $identityId && !$this->apply($row)) {
                $left++;
            }
        }
        return $left;
    }

    /** @param array{tenant_id:string,identity_id:string,status:string,reason:string,actor:string,recorded_at:string} $row */
    private function apply(array $row): bool
    {
        try {
            ($this->tenantUserSetter)($row['tenant_id'], $row['identity_id'], $row['status'], $row['reason'], $row['actor']);
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), 'user_not_found')) {
                log_error('TenantAccessMarker: tenant user mark not applied yet, will retry: ' . LogSanitizer::describe($e));
                return false;
            }
        }
        $this->pending->pendingDone($row['tenant_id'], $row['identity_id'], $row['recorded_at']);
        return true;
    }
}
