<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

/**
 * Decides whether a verified identity is the OWNER of a tenant: the only person who may view audit records.
 *
 * This is the platform's owner DEFINITION, not a grant: there is no role, privilege or setting that lets anyone else
 * read. The default ({@see TenancyAuditOwnerVerifier}) reads the framework tenancy table (an active membership with
 * is_tenant_owner). A platform whose owner lives elsewhere implements this interface once and registers it with
 * {@see AuditTrail::useOwnerVerifier()}. Implementations must fail closed: any doubt or error is `false`.
 */
interface AuditOwnerVerifier
{
    public function isOwner(string $identityId, string $tenantId): bool;
}
