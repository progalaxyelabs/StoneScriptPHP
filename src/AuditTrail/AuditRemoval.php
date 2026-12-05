<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

/** Result of {@see AuditTrail::delete()} / {@see AuditTrail::restore()}. */
final class AuditRemoval
{
    /** @param array<string, int> $tables "schema.table" => rows */
    public function __construct(
        public readonly string $removalGroup,
        public readonly int $rows,
        public readonly array $tables,
    ) {
    }
}
