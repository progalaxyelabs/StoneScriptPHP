<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * Moves a row (and every row that references it through foreign keys) out of its table into the archive, stamped
 * with the request's actor, reason, removal group (= request id) and erase-after date. Implemented over the
 * framework audit trail ({@see AuditTrailRowArchiver}). Platform hooks receive one to archive their own tables.
 */
interface RowArchiver
{
    /**
     * @param string $table e.g. 'tenant_memberships'
     * @param array<string,scalar> $pk all primary-key columns
     * @return int rows moved (0: the row was not there, e.g. archived by an earlier attempt of the same request)
     */
    public function archive(string $table, array $pk): int;
}
