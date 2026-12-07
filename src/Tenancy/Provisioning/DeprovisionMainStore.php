<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/** What the deprovisioning sequence needs from the platform main database besides {@see MainTenantStore}. */
interface DeprovisionMainStore
{
    /** @return list<string> ids of EVERY membership row of the tenant (any status) */
    public function listMembershipIds(string $tenantId): array;

    /** @return list<string> identity ids of the ACTIVE members of the tenant (the sole-owner check) */
    public function listActiveMemberIdentities(string $tenantId): array;

    /** @return string|null the `tenant_db_name` recorded on the tenant row (null = none recorded) */
    public function getTenantDatabaseName(string $tenantId): ?string;
}
