<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

/** Result of {@see AuditTrail::delete()} / {@see AuditTrail::restore()}. */
final class AuditRemoval
{
    /**
     * @param array<string, int> $tables "schema.table" => rows
     * @param array<string, list<string>> $blankedColumns restore only: "schema.table" => secret columns that were NOT
     *        restored (the audit trail never kept their value) and are NULL / their default now, e.g. a password hash:
     *        have the user set it again
     * @param array<string, int> $skippedRows restore only: "schema.table" => rows NOT restored because their primary
     *        key is itself a secret (e.g. a token hash): the key was never kept, so the row cannot come back
     */
    public function __construct(
        public readonly string $removalGroup,
        public readonly int $rows,
        public readonly array $tables,
        public readonly array $blankedColumns = [],
        public readonly array $skippedRows = [],
    ) {
    }
}
