<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

use StoneScriptPHP\AuditTrail\AuditActor;
use StoneScriptPHP\AuditTrail\AuditTrail;
use StoneScriptPHP\AuditTrail\AuditTrailException;

/**
 * {@see RowArchiver} over the framework audit trail: each row (with the rows that reference it) is moved into
 * `framework_audit_records` of the MAIN database, in one transaction per call, stamped with the request's actor and
 * reason, grouped under the request id (so `AuditTrail::restore($requestId, ...)` brings the whole removal back) and
 * given the request's erase-after date. A row that is not there any more (archived by an earlier attempt of the same
 * request) counts as 0 rows, which makes every step safe to repeat.
 */
final class AuditTrailRowArchiver implements RowArchiver
{
    public function __construct(
        private readonly DeprovisionRequest $request,
        private readonly ?AuditTrail $trail = null,
        private readonly ?MainDbScope $scope = null,
    ) {
    }

    public function archive(string $table, array $pk): int
    {
        $trail = ($this->trail ?? new AuditTrail())
            ->actingAs(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $this->request->actorId) === 1
                ? AuditActor::user($this->request->actorId)
                : AuditActor::service($this->request->actorId))
            ->withRequestId($this->request->requestId)
            ->withSource('deprovision');
        $work = function () use ($trail, $table, $pk): int {
            try {
                return $trail->delete($table, $pk, $this->request->reason, $this->request->sourceTask, 1000, $this->request->requestId, $this->request->eraseAfter)->rows;
            } catch (AuditTrailException $e) {
                if ($e->reason() === 'framework_audit_not_found') {
                    return 0;
                }
                throw $e;
            }
        };
        return (int) ($this->scope ?? new MainDbScope())->run($work);
    }
}
