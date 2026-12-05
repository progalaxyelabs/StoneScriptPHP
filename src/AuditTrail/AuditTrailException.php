<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

use StoneScriptPHP\Db\DbTransportException;
use StoneScriptPHP\Exceptions\FrameworkException;
use StoneScriptPHP\Persistence\DbErrorMapper;
use StoneScriptDB\GatewayException;
use Throwable;

/**
 * A delete / restore / audit read the framework refused. The message is public (never holds row data); the reason
 * code (`framework_audit_refused`, ...) is stable for logs and tests.
 */
final class AuditTrailException extends FrameworkException
{
    /** @var array<string, array{0:int, 1:string}> reason => [HTTP status, public message] */
    private const REASONS = [
        'framework_audit_not_found' => [404, 'The record was not found.'],
        'framework_audit_refused' => [422, 'This record cannot be deleted this way (see the server log for why).'],
        'framework_audit_invalid' => [400, 'The audit-trail request is not valid.'],
        'framework_audit_unknown_table' => [400, 'Unknown table.'],
        'framework_audit_conflict' => [409, 'The records changed while they were being deleted. Try again.'],
        'framework_audit_restore_conflict' => [409, 'A record with the same key exists again; nothing was restored.'],
        'framework_audit_already_restored' => [409, 'This removal was already restored.'],
        'framework_audit_schema_drift' => [409, 'The table changed since the removal; nothing was restored.'],
        'framework_audit_forbidden' => [403, 'Only the owner can view audit records.'],
        'framework_audit_unavailable' => [503, 'The audit trail is unavailable. Try again later.'],
    ];

    private string $reason;

    public function __construct(string $reason, ?Throwable $previous = null)
    {
        [$status, $message] = self::REASONS[$reason] ?? [500, 'The audit trail is unavailable.'];
        parent::__construct($message, $status, $previous);
        $this->http_status_code = $status;
        $this->reason = $reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * Turn a database failure into an AuditTrailException when it carries one of the audit-trail reason codes;
     * otherwise return null (the caller rethrows the original).
     */
    public static function fromDatabaseFailure(Throwable $e): ?self
    {
        $code = null;
        $state = DbErrorMapper::sqlStateOf($e);
        if ($state === '40P01' || $state === '40001') {
            return new self('framework_audit_conflict', $e); // deadlock / serialization failure: retryable, 409
        }
        if ($state === '42883' && str_contains($e->getMessage() . ' ' . DbErrorMapper::rawCause($e), 'framework_audit_')) {
            // the audit-trail functions are not deployed in this database (generate audit-trail + migrate missing)
            return new self('framework_audit_unavailable', $e);
        }
        for ($cur = $e; $cur !== null && $code === null; $cur = $cur->getPrevious()) {
            if ($cur instanceof GatewayException || $cur instanceof DbTransportException) {
                // The gateway client keeps the separator of `RAISE 'code: text'` (`framework_audit_refused:`).
                $code = $cur->getAppErrorCode() !== null ? rtrim((string) $cur->getAppErrorCode(), ':') : null;
            }
        }
        if (($code === null || !isset(self::REASONS[$code]))
            && preg_match('/^(framework_audit_[a-z_]+)\b/', DbErrorMapper::rawCause($e), $m) === 1) {
            $code = $m[1];
        }
        return ($code !== null && isset(self::REASONS[$code])) ? new self($code, $e) : null;
    }
}
