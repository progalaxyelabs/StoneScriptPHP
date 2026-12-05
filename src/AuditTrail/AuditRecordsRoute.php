<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\IRouteHandler;

/**
 * GET {prefix}/records: the default audit-trail read endpoint. Owner only (hardcoded, see {@see AuditTrail::query()});
 * every read is itself audited.
 *
 * Query parameters (all optional): scope=tenant|main, table, pk (JSON object, needs table), actor, action
 * (create|retrieve|update|delete|restore), from / to (ISO-8601), before_id (pagination: the last id of the previous
 * page), limit (1..200, default 50). Answers {records: [...], next_before_id: int|null}.
 */
final class AuditRecordsRoute implements IRouteHandler
{
    public string $scope = AuditQuery::SCOPE_TENANT;
    public string $table = '';
    public string $pk = '';
    public string $actor = '';
    public string $action = '';
    public string $from = '';
    public string $to = '';
    public string $before_id = '';
    public string $limit = '';

    public function __construct(private readonly ?AuditTrail $audit = null)
    {
    }

    public function validation_rules(): array
    {
        return [
            'scope' => 'optional|string|max:10',
            'table' => 'optional|string|max:130',
            'pk' => 'optional|string|max:2000',
            'actor' => 'optional|string|max:200',
            'action' => 'optional|string|max:20',
            'from' => 'optional|string|max:40',
            'to' => 'optional|string|max:40',
            'before_id' => 'optional|string|max:20',
            'limit' => 'optional|string|max:5',
        ];
    }

    public function process(): ApiResponse
    {
        $query = new AuditQuery(
            scope: $this->scope !== '' ? $this->scope : AuditQuery::SCOPE_TENANT,
            table: self::nullable($this->table),
            rowPk: self::pkFilter($this->pk),
            actorId: self::nullable($this->actor),
            action: self::nullable($this->action),
            from: self::time($this->from),
            to: self::time($this->to),
            beforeId: self::positiveInt($this->before_id),
            limit: self::positiveInt($this->limit) ?? 50,
        );
        $records = ($this->audit ?? AuditTrail::current())->query($query);
        $last = $records === [] ? null : end($records);
        return new ApiResponse('ok', '', [
            'records' => $records,
            'next_before_id' => count($records) === $query->limit && is_array($last) ? (int) $last['id'] : null,
        ]);
    }

    private static function nullable(string $v): ?string
    {
        $v = trim($v);
        return $v === '' ? null : $v;
    }

    /** @return array<string, scalar>|null */
    private static function pkFilter(string $v): ?array
    {
        if (trim($v) === '') {
            return null;
        }
        $decoded = json_decode($v, true);
        if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        return $decoded;
    }

    private static function time(string $v): ?\DateTimeImmutable
    {
        if (trim($v) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($v);
        } catch (\Exception) {
            throw new AuditTrailException('framework_audit_invalid');
        }
    }

    private static function positiveInt(string $v): ?int
    {
        if (trim($v) === '') {
            return null;
        }
        if (preg_match('/^[1-9][0-9]{0,17}$/', trim($v)) !== 1) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        return (int) $v;
    }
}
