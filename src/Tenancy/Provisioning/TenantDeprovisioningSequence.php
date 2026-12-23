<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * The framework's default tenant deprovisioning order: {@see TenantProvisioningSequence} run backwards, one reverse
 * step per forward step, in the reverse order. Platforms supply only the two hooks, never the order:
 *
 *   provisioning (forward)                             deprovisioning (this class)
 *   7. main tenant status `provisioned`                1. main tenant status `deprovisioning`   (then the authority's)
 *   6. authority marks the tenant provisioned          2.-
 *   5. main `tenant_memberships` row                   2. every main membership row -> archive
 *   4. tenant DB seeded (hook seed_tenant)             3. hook `unseed_tenant`: the platform archives what it holds
 *                                                         about the tenant outside the database (files, caches)
 *   3. gateway creates the tenant database             4. gateway removes it: dump, test-restore, verify, drop
 *   2. main `tenants` row (hook after_tenant_row)      5. hook `archive_business_rows`: the platform moves its
 *                                                         main-database rows about the tenant into the archive
 *   1. authority reserves tenant + owner membership    6. main status `deprovisioned`, then the authority's
 *
 * Nothing is destroyed on the spot: every removed row goes to the framework audit trail (see {@see RowArchiver}) with
 * the request's actor and reason, removal group = request id, and an erase-after date; the database goes to the
 * gateway's dump. A platform keeps what a law makes it keep by NOT archiving those tables in its hook.
 *
 * Every step is idempotent and journaled per (tenant, request id) ({@see DeprovisionJournal}). A failed step stops the
 * sequence and throws a {@see DeprovisioningException} naming it; repeating the SAME request resumes at that step, and
 * a request on a tenant that is already deprovisioned returns the original outcome without doing anything.
 *
 * Build one sequence (and one {@see AuditTrailRowArchiver}) PER REQUEST: the archiver stamps its request's removal group
 * and erase-after on every row, so a shared instance would file a later request's rows under an earlier one.
 *
 * Hooks (both optional, `callable(DeprovisionRequest, RowArchiver): ?array`, may return `['rows' => int]`) MUST be
 * idempotent: a resumed request that did not finish the hook's step runs it again.
 */
final class TenantDeprovisioningSequence
{
    public const HOOK_UNSEED = 'unseed_tenant';
    public const HOOK_BUSINESS_ROWS = 'archive_business_rows';

    /**
     * @param array{unseed_tenant?:callable,archive_business_rows?:callable} $hooks
     * @param DeprovisionAuthority|null $authority null when the caller is the authority and owns its two steps
     */
    public function __construct(
        private readonly MainTenantStore $main,
        private readonly DeprovisionMainStore $mainRows,
        private readonly TenantDatabaseRemover $databases,
        private readonly RowArchiver $archiver,
        private readonly DeprovisionJournal $journal,
        private readonly ?DeprovisionAuthority $authority = null,
        private readonly array $hooks = [],
        private readonly int $minRetentionDays = 30,
    ) {
    }

    /**
     * Would {@see deprovision()} accept this request? Changes nothing: a caller with work of its own to do first (cancelling
     * recurring billing) asks here, so a refused request leaves everything as it was.
     *
     * @throws DeprovisioningException step validate_request
     */
    public function assertRemovable(DeprovisionRequest $request): void
    {
        $why = $request->violation($this->minRetentionDays);
        if ($why !== null) {
            throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, $why);
        }
        if ($this->finishedRequest($request->tenantId, $request->requestId) !== null) {
            return;
        }
        if ($this->main->getTenantStatus($request->tenantId) === null) {
            throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, 'Unknown tenant');
        }
        $this->assertSoleOwner($request);
    }

    public function deprovision(DeprovisionRequest $request): DeprovisionResult
    {
        $why = $request->violation($this->minRetentionDays);
        if ($why !== null) {
            throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, $why);
        }
        $tenantId = $request->tenantId;

        $finished = $this->finishedRequest($tenantId, $request->requestId);
        if ($finished !== null) {
            // The removal id again: a caller that lost the first answer still has to record when its dump may be destroyed.
            return new DeprovisionResult($tenantId, $finished, true, [], $this->removalId($tenantId, $finished), 0);
        }

        $status = $this->main->getTenantStatus($tenantId);
        if ($status === null) {
            throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, 'Unknown tenant');
        }
        if ($status === MainTenantStore::STATUS_DEPROVISIONED && $this->journal->requests($tenantId) === []) {
            // Deprovisioned before the journal existed (or by hand): nothing to do, nothing to claim.
            return new DeprovisionResult($tenantId, $request->requestId, true, [], null, 0);
        }
        $this->assertSoleOwner($request);

        // Atomic claim: of two callers with different request ids only one starts (the check above is not atomic).
        if ($this->journal->claim($tenantId, $request->requestId) !== $request->requestId) {
            throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, 'Another removal of this tenant is in progress', DeprovisioningException::REASON_CONFLICT);
        }

        $steps = [];
        $rows = 0;

        $steps[] = $this->step($request, DeprovisioningException::STEP_STATUS, function () use ($request): array {
            $this->main->setTenantStatus($request->tenantId, MainTenantStore::STATUS_DEPROVISIONING);
            if ($this->authority === null) {
                return [DeprovisionJournal::STATUS_SKIPPED, ['authority' => 'caller_owned']];
            }
            $this->authority->markDeprovisioning($request->tenantId, $request->requestId);
            return [DeprovisionJournal::STATUS_DONE, ['authority' => 'marked']];
        });

        $steps[] = $this->step($request, DeprovisioningException::STEP_MEMBERSHIPS, function () use ($request): array {
            $moved = 0;
            foreach ($this->mainRows->listMembershipIds($request->tenantId) as $membershipId) {
                $moved += $this->archiver->archive('tenant_memberships', ['id' => $membershipId]);
            }
            return [DeprovisionJournal::STATUS_DONE, ['rows' => $moved]];
        });

        $steps[] = $this->hookStep($request, DeprovisioningException::STEP_TENANT_DATA, self::HOOK_UNSEED);

        $steps[] = $this->step($request, DeprovisioningException::STEP_DATABASE, function () use ($request): array {
            $id = $this->databases->remove($request->tenantId, $request->actorId, $request->reason, $this->mainRows->getTenantDatabaseName($request->tenantId));
            return [DeprovisionJournal::STATUS_DONE, ['removal_id' => $id]];
        });

        $steps[] = $this->hookStep($request, DeprovisioningException::STEP_BUSINESS_ROWS, self::HOOK_BUSINESS_ROWS);

        $steps[] = $this->step($request, DeprovisioningException::STEP_DONE, function () use ($request): array {
            $this->main->setTenantStatus($request->tenantId, MainTenantStore::STATUS_DEPROVISIONED);
            if ($this->authority === null) {
                return [DeprovisionJournal::STATUS_SKIPPED, ['authority' => 'caller_owned']];
            }
            $this->authority->markDeprovisioned($request->tenantId, $request->requestId);
            return [DeprovisionJournal::STATUS_DONE, ['authority' => 'marked']];
        });

        foreach ($steps as $s) {
            $rows += (int) ($s['detail']['rows'] ?? 0);
        }
        return new DeprovisionResult($tenantId, $request->requestId, false, $steps, $this->removalId($tenantId, $request->requestId), $rows);
    }

    /** Read from the journal, not from this run: an overlapping run of the same request may be the one that removed the database. */
    private function removalId(string $tenantId, string $requestId): ?string
    {
        $id = $this->journal->steps($tenantId, $requestId)[DeprovisioningException::STEP_DATABASE]['detail']['removal_id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The id of the request that finished this tenant's removal, or null when none did. Another UNFINISHED request
     * (a different id) is a conflict: two removals must never interleave.
     */
    private function finishedRequest(string $tenantId, string $requestId): ?string
    {
        foreach ($this->journal->requests($tenantId) as $other) {
            $done = $this->journal->steps($tenantId, $other)[DeprovisioningException::STEP_DONE]['status'] ?? null;
            if ($done === DeprovisionJournal::STATUS_DONE || $done === DeprovisionJournal::STATUS_SKIPPED) {
                return $other;
            }
            if ($other !== $requestId) {
                throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, 'Another removal of this tenant is in progress', DeprovisioningException::REASON_CONFLICT);
            }
        }
        return null;
    }

    private function assertSoleOwner(DeprovisionRequest $request): void
    {
        if ($request->identityId === null) {
            return;
        }
        foreach ($this->mainRows->listActiveMemberIdentities($request->tenantId) as $member) {
            if (strcasecmp($member, $request->identityId) !== 0) {
                throw new DeprovisioningException(DeprovisioningException::STEP_VALIDATE, 'The tenant has other active members; only the identity\'s own membership may be removed', DeprovisioningException::REASON_SHARED);
            }
        }
    }

    /** @return array{step:string,status:string,detail:array<string,mixed>} */
    private function hookStep(DeprovisionRequest $request, string $step, string $hookKey): array
    {
        return $this->step($request, $step, function () use ($request, $hookKey): array {
            $hook = $this->hooks[$hookKey] ?? null;
            if ($hook === null) {
                return [DeprovisionJournal::STATUS_SKIPPED, ['hook' => 'none']];
            }
            $out = $hook($request, $this->archiver);
            return [DeprovisionJournal::STATUS_DONE, ['rows' => is_array($out) ? (int) ($out['rows'] ?? 0) : 0]];
        });
    }

    /**
     * Run one step unless the journal says it is done; journal the outcome; turn any failure into a
     * DeprovisioningException naming the step (the cause stays in the exception chain, never in the journal).
     *
     * @param callable():array{0:string,1:array<string,mixed>} $work returns [status, detail]
     * @return array{step:string,status:string,detail:array<string,mixed>}
     */
    private function step(DeprovisionRequest $request, string $step, callable $work): array
    {
        $done = $this->journal->steps($request->tenantId, $request->requestId)[$step] ?? null;
        if ($done !== null && in_array($done['status'], [DeprovisionJournal::STATUS_DONE, DeprovisionJournal::STATUS_SKIPPED], true)) {
            return ['step' => $step, 'status' => $done['status'], 'detail' => $done['detail']];
        }
        try {
            [$status, $detail] = $work();
            $this->journal->record($request->tenantId, $request->requestId, $step, $status, $detail);
            return ['step' => $step, 'status' => $status, 'detail' => $detail];
        } catch (\Throwable $e) {
            $failure = $e instanceof DeprovisioningException ? $e : new DeprovisioningException($step, "Tenant deprovisioning failed at step $step", null, $e);
            try {
                $this->journal->record($request->tenantId, $request->requestId, $step, DeprovisionJournal::STATUS_FAILED, ['error' => (new \ReflectionClass($e))->getShortName()]);
            } catch (\Throwable) {
                // the journal itself is unreachable: the exception below still tells the caller to retry
            }
            if (function_exists('log_error')) {
                log_error("TenantDeprovisioningSequence: tenant {$request->tenantId} stopped at step $step");
            }
            throw $failure;
        }
    }
}
