<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/** Reverse of {@see TenantDatabaseCreator}: takes the tenant database out of service with a dump first. */
interface TenantDatabaseRemover
{
    /**
     * Dump (one snapshot), test-restore, verify, then drop the tenant's database; the dump is kept.
     * Repeating the call after success must be harmless.
     *
     * @param string|null $storedDatabaseName the `tenant_db_name` the platform recorded for this tenant; when given it
     *        MUST equal the name derived from the tenant id (a legacy name needs a person, not a guess) and "not found"
     *        is then believed; null = the tenant row recorded no database
     * @return string|null the removal id (the key to restore it), or null when the database was already gone
     * @throws DeprovisioningException when it could not be done (nothing was dropped unless the dump is verified)
     */
    public function remove(string $platformTenantId, string $actorId, string $reason, ?string $storedDatabaseName = null): ?string;
}
