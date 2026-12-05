<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

/**
 * Filters for reading the audit trail (all optional). `scope` picks the database: `tenant` (the owner's tenant
 * database, the default) or `main` (the platform main database; only the owner's tenant's rows are returned).
 */
final class AuditQuery
{
    public const SCOPE_TENANT = 'tenant';
    public const SCOPE_MAIN = 'main';
    private const ACTIONS = ['create', 'retrieve', 'update', 'delete', 'restore'];

    /** @param array<mixed>|null $rowPk a map of primary-key column => value (validated) */
    public function __construct(
        public readonly string $scope = self::SCOPE_TENANT,
        public readonly ?string $table = null,
        public readonly ?array $rowPk = null,
        public readonly ?string $actorId = null,
        public readonly ?string $action = null,
        public readonly ?\DateTimeImmutable $from = null,
        public readonly ?\DateTimeImmutable $to = null,
        public readonly ?int $beforeId = null,
        public readonly int $limit = 50,
    ) {
        if (!in_array($scope, [self::SCOPE_TENANT, self::SCOPE_MAIN], true)) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        if ($action !== null && !in_array($action, self::ACTIONS, true)) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        if ($rowPk !== null && ($table === null || $rowPk === [] || array_is_list($rowPk))) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        if ($limit < 1 || $limit > 200 || ($beforeId !== null && $beforeId < 1)) {
            throw new AuditTrailException('framework_audit_invalid');
        }
    }
}
