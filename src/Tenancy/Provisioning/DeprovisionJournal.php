<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * The deprovisioning journal: one row per (tenant, request, step). It is what makes the sequence resumable and
 * idempotent: a repeat of the same request skips every step recorded `done` / `skipped`. Holds ids, step names,
 * statuses and counts only (no personal data), so it can be kept after the archives are erased.
 */
interface DeprovisionJournal
{
    public const STATUS_DONE = 'done';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_FAILED = 'failed';

    /** @return array<string,array{status:string,detail:array<string,mixed>}> the steps of this request, by step name */
    public function steps(string $tenantId, string $requestId): array;

    /** @param array<string,mixed> $detail ids and counts only */
    public function record(string $tenantId, string $requestId, string $step, string $status, array $detail = []): void;

    /** @return list<string> the ids of every request journaled for the tenant (oldest first) */
    public function requests(string $tenantId): array;
}
