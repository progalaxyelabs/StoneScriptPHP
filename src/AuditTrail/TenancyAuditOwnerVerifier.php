<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

use StoneScriptPHP\Database;
use StoneScriptPHP\Tenancy\Provisioning\MainDbScope;
use Throwable;

use function log_error;

/**
 * Default owner check: the main database's `framework_audit_is_tenant_owner(tenant, identity)` (an ACTIVE membership
 * with is_tenant_owner in the tenancy table). Any error (table or function missing, gateway down, malformed ids) is
 * "not an owner": the read is refused, never allowed.
 */
final class TenancyAuditOwnerVerifier implements AuditOwnerVerifier
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** @var callable(string, array<int,mixed>):array<mixed> */
    private $call;

    /**
     * @param (callable(string, array<int,mixed>):array<mixed>)|null $call test seam; default Database::fn on the MAIN
     *        database, asked as the person themselves (the SQL function answers only about the actor's own ownership)
     */
    public function __construct(?callable $call = null)
    {
        $this->call = $call ?? static fn (string $fn, array $args): array => (new MainDbScope())->run(
            static fn (): array => Database::fn($fn, $args, \StoneScriptPHP\Auth\Actor::identity((string) $args[1]))
        );
    }

    public function isOwner(string $identityId, string $tenantId): bool
    {
        if (preg_match(self::UUID, $identityId) !== 1 || preg_match(self::UUID, $tenantId) !== 1) {
            return false;
        }
        try {
            $rows = ($this->call)('framework_audit_is_tenant_owner', [$tenantId, $identityId]);
        } catch (Throwable $e) {
            log_error('AuditTrail: owner check failed, read refused: ' . get_class($e));
            return false;
        }
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return false;
        }
        $value = $row['framework_audit_is_tenant_owner'] ?? reset($row);
        return $value === true || $value === 't' || $value === 'true' || $value === 1;
    }
}
