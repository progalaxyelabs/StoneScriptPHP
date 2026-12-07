<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * {@see DeprovisionJournal} over the SQL functions `php stone generate tenancy` writes into the platform main database
 * (`framework_deprovision_*`). The journal table has no foreign key to the tenant row: it outlives it, and holds only
 * ids, step names, statuses and counts.
 */
final class DatabaseDeprovisionJournal implements DeprovisionJournal
{
    /** @var callable(string,array):array */
    private $fn;

    /** @param callable(string,array):array|null $fn Database::fn-shaped caller (injectable for tests); default always reaches the MAIN database */
    public function __construct(?callable $fn = null)
    {
        $this->fn = $fn ?? (new MainDbScope())->caller();
    }

    public function steps(string $tenantId, string $requestId): array
    {
        $out = [];
        foreach (($this->fn)('framework_deprovision_steps', [$tenantId, $requestId]) as $row) {
            $step = $row['o_step'] ?? $row['step'] ?? null;
            if (!is_string($step)) {
                continue;
            }
            $detail = $row['o_detail'] ?? $row['detail'] ?? [];
            $detail = is_string($detail) ? (json_decode($detail, true) ?? []) : $detail;
            $out[$step] = ['status' => (string) ($row['o_status'] ?? $row['status'] ?? ''), 'detail' => is_array($detail) ? $detail : []];
        }
        return $out;
    }

    public function record(string $tenantId, string $requestId, string $step, string $status, array $detail = []): void
    {
        ($this->fn)('framework_deprovision_record', [$tenantId, $requestId, $step, $status, json_encode($detail, JSON_THROW_ON_ERROR)]);
    }

    public function claim(string $tenantId, string $requestId): string
    {
        foreach (($this->fn)('framework_deprovision_claim', [$tenantId, $requestId]) as $row) {
            $holder = $row['o_holder'] ?? $row['holder'] ?? null;
            if (is_string($holder) && $holder !== '') {
                return $holder;
            }
        }
        throw new \RuntimeException('framework_deprovision_claim returned no holder');
    }

    public function requests(string $tenantId): array
    {
        $out = [];
        foreach (($this->fn)('framework_deprovision_requests', [$tenantId]) as $row) {
            $id = $row['o_request_id'] ?? $row['request_id'] ?? null;
            if (is_string($id) && $id !== '') {
                $out[] = $id;
            }
        }
        return $out;
    }
}
