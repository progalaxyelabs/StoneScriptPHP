<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisioningException;
use StoneScriptPHP\Tenancy\Provisioning\TenantDeprovisioningSequence;

/**
 * POST /internal/tenant/deprovision: the reverse of provision-tenant. Runs {@see TenantDeprovisioningSequence} for one tenant
 * with the platform's {@see TenantTeardownHooks}. Repeating the SAME `request_id` resumes where it stopped.
 *
 * Errors: 400 invalid_request, 401 unauthorized, 409 shared_shop | request_conflict, 502 step_failed (`data.failed_step`;
 * repeat the same request), 503 not_configured.
 */
final class PostTenantDeprovisionRoute extends TeardownRoute
{
    public const STEP_BEFORE = 'before_teardown';
    public const STEP_DUMP = 'database_dump_recorded';

    private const REASONS = ['user_requested', 'stop_window_expired', 'admin'];

    public mixed $request_id = null;
    public mixed $tenant_id = null;
    public mixed $identity_id = null;
    public mixed $mode = null;
    public mixed $reason = null;
    public mixed $requested_at = null;
    public mixed $erase_after = null;

    /**
     * @param \Closure():string $secret
     * @param \Closure(DeprovisionRequest):TenantDeprovisioningSequence $sequence built per request: the archiver stamps the
     *        request's removal group and erase-after date on every row it moves
     */
    public function __construct(\Closure $secret, private readonly TenantTeardownHooks $hooks, private readonly \Closure $sequence)
    {
        parent::__construct($secret);
    }

    protected function checkRequest(): \Closure
    {
        $requestedAt = self::date('requested_at', $this->requested_at);
        if ($this->mode !== 'delete') {
            throw new \InvalidArgumentException("mode must be 'delete'");
        }
        if (!is_string($this->reason) || !in_array($this->reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('reason must be one of ' . implode(', ', self::REASONS));
        }
        $identity = self::uuid('identity_id', $this->identity_id);
        $request = new DeprovisionRequest(
            self::uuid('tenant_id', $this->tenant_id),
            self::uuid('request_id', $this->request_id),
            $identity,
            $this->reason,
            self::eraseAfter($this->erase_after, $requestedAt),
            null,
            $identity,
        );
        return fn (): ApiResponse => $this->deprovision($request, $requestedAt);
    }

    private function deprovision(DeprovisionRequest $request, \DateTimeImmutable $requestedAt): ApiResponse
    {
        try {
            $sequence = ($this->sequence)($request);
            $sequence->assertRemovable($request);   // a shared tenant is refused before billing or anything else is touched
            $before = self::hook(self::STEP_BEFORE, fn (): array => $this->hooks->beforeTeardown($request));
            $result = $sequence->deprovision($request);
            $removalId = $result->databaseRemovalId;
            if ($removalId !== null) {
                self::hook(self::STEP_DUMP, function () use ($removalId, $request): array {
                    $this->hooks->databaseRemoved($removalId, $request);
                    return [];
                });
            } else {
                log_error("[TenantTeardown] tenant={$request->tenantId} request={$request->requestId}: the database was already gone, so no dump could be recorded; if one exists it has no erase date");
            }
        } catch (TeardownNotConfiguredException $e) {
            log_error('[TenantTeardown] ' . $e->getMessage());
            return self::failure('Tenant deprovisioning is not configured', 503, 'not_configured');
        } catch (DeprovisioningException $e) {
            return self::refusal($request, $e);
        }

        $state = $result->alreadyCompleted ? 'already_completed' : 'completed';
        log_info("[TenantTeardown] tenant={$request->tenantId} request={$result->requestId} state=$state archived_rows={$result->archivedRows}");
        return new ApiResponse('ok', 'Tenant deprovisioned', [
            'request_id' => $result->requestId,
            'tenant_id' => $result->tenantId,
            'state' => $state,
            'steps' => [['step' => self::STEP_BEFORE, 'status' => 'done', 'detail' => $before], ...$result->steps],
            'database_removal_id' => $removalId,
            'archived_rows' => $result->archivedRows,
            'retained' => $this->retained($request, $requestedAt),
            'erase_after' => $request->eraseAfter->format(DATE_RFC3339),
        ]);
    }

    /**
     * Information only, asked for after the tenant is gone: failing here must not make a finished removal look unfinished.
     *
     * @return list<array{what:string,anonymised:bool,until:string}>
     */
    private function retained(DeprovisionRequest $request, \DateTimeImmutable $requestedAt): array
    {
        try {
            return $this->hooks->retained($request, $requestedAt);
        } catch (\Throwable $e) {
            log_error('[TenantTeardown] the list of retained records could not be built: ' . get_class($e));
            return [];
        }
    }

    /**
     * @param \Closure():array<string,int> $work
     * @return array<string,int>
     */
    private static function hook(string $step, \Closure $work): array
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            throw new DeprovisioningException($step, "Tenant deprovisioning failed at step $step", null, $e);
        }
    }

    private static function refusal(DeprovisionRequest $request, DeprovisioningException $e): ApiResponse
    {
        if ($e->reasonCode !== null) {
            return self::failure($e->getMessage(), 409, $e->reasonCode);
        }
        if ($e->step === DeprovisioningException::STEP_VALIDATE) {
            return self::failure($e->getMessage(), 400, 'invalid_request');
        }
        $cause = $e->getPrevious();
        log_error("[TenantTeardown] tenant={$request->tenantId} stopped at step {$e->step}" . ($cause === null ? '' : ' (' . get_class($cause) . ')'));
        return self::failure("Deprovisioning stopped at step {$e->step}", 502, 'step_failed', $e->step);
    }
}
