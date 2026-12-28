<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Access;

/**
 * Reads the stored state a request depends on. The default implementation is {@see DatabaseAccessReader}.
 *
 * @since 19.0.0
 */
interface AccessReader
{
    /**
     * Tenant provisioning status and the person's membership status in the platform main database. Null when the
     * tenant is unknown. The membership status is null when the person has no membership.
     *
     * @return array{tenant_status: string, membership_status: ?string}|null
     * @throws \Throwable when the main database cannot be read
     */
    public function mainState(string $tenantId, string $identityId): ?array;

    /**
     * The mark of the person's user row in the tenant database (active, suspended, removed), or null when the person
     * has no user there.
     *
     * @throws \Throwable when the tenant database cannot be read
     */
    public function userStatus(string $tenantId, string $identityId): ?string;

    /**
     * Every role the person holds NOW in the tenant database (active user only).
     *
     * @return list<string>
     * @throws \Throwable when the tenant database cannot be read
     */
    public function roles(string $tenantId, string $identityId): array;
}
