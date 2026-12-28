<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Access;

use StoneScriptPHP\Database;
use StoneScriptPHP\Tenancy\Provisioning\MainDbScope;
use StoneScriptPHP\Tenancy\Provisioning\TenantDbScope;

/**
 * {@see AccessReader} over the `tenancy_access_state` (main) and `tenant_user_get_status` (tenant) functions that
 * `php stone generate tenancy` writes. Both are single-row reads on a primary key.
 *
 * @since 19.0.0
 */
final class DatabaseAccessReader implements AccessReader
{
    /** @var callable(string,array):array */
    private $mainFn;
    /** @var callable(string,array):array */
    private $tenantFn;

    /**
     * @param (callable(string,array):array)|null $mainFn   Database::fn-shaped caller for the MAIN database
     * @param (callable(string,array):array)|null $tenantFn Database::fn-shaped caller for the ROUTED tenant database
     */
    public function __construct(?callable $mainFn = null, ?callable $tenantFn = null)
    {
        $this->mainFn = $mainFn ?? (new MainDbScope())->caller();
        $this->tenantFn = $tenantFn ?? static fn (string $f, array $a): array => Database::fn($f, $a, \StoneScriptPHP\Auth\Actor::platform());
    }

    public function mainState(string $tenantId, string $identityId): ?array
    {
        $rows = ($this->mainFn)('tenancy_access_state', [$tenantId, $identityId]);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }
        $tenant = $row['o_tenant_status'] ?? $row['tenant_status'] ?? null;
        $member = $row['o_membership_status'] ?? $row['membership_status'] ?? null;
        return [
            'tenant_status' => is_string($tenant) ? $tenant : '',
            'membership_status' => is_string($member) ? $member : null,
        ];
    }

    public function roles(string $tenantId, string $identityId): array
    {
        return TenantDbScope::run($tenantId, static fn (): array => (new \StoneScriptPHP\Auth\TenantRoles\TenantRoleResolver(
            new \StoneScriptPHP\Auth\TenantRoles\DatabaseTenantRoleStore()
        ))->strictRolesFor($identityId));
    }

    public function userStatus(string $tenantId, string $identityId): ?string
    {
        $rows = TenantDbScope::run($tenantId, fn (): array => ($this->tenantFn)('tenant_user_get_status', [$identityId]));
        $status = ($rows[0] ?? [])['o_status'] ?? ($rows[0] ?? [])['status'] ?? null;
        return is_string($status) ? $status : null;
    }
}
