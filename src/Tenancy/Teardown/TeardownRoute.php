<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\IRouteHandler;

/**
 * Shared by the teardown endpoints: only the auth server may call them (`X-Internal-Secret`, constant-time compare), ids are
 * UUIDs normalised to lower case, and a refusal carries a stable `error_code`.
 *
 * The caller reads a 4xx as "refused, nothing happened" and gives the person their account back, and a 502 as "repeat the same
 * request". So once the fields are valid, EVERY unexpected failure is a 502: letting one reach the router could turn a database
 * outage in the middle of a removal into a 401.
 *
 * Body fields are `mixed` on purpose: they are filled before the secret is checked, so a wrong type must not fail there.
 *
 * @internal
 */
abstract class TeardownRoute implements IRouteHandler
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const RFC3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    /** Archives are kept at least this long, whatever date the caller sent. */
    private const MIN_RETENTION = '+1 year';

    /** An erase date closer than this is a mistake (a mis-parsed date), so it is refused, not raised. */
    private const MIN_DAYS_SENT = 30;

    /** @param \Closure():string $secret read on every call, so a rotated secret needs no new code */
    public function __construct(private readonly \Closure $secret)
    {
    }

    public function validation_rules(): array
    {
        return [];   // each field is checked after the secret: an unknown caller learns nothing about the contract
    }

    public function process(): ApiResponse
    {
        $refused = $this->refuseUnlessTrusted();
        if ($refused !== null) {
            return $refused;
        }
        try {
            $work = $this->checkRequest();
        } catch (\InvalidArgumentException $e) {
            return self::failure($e->getMessage(), 400, 'invalid_request');
        }
        try {
            return $work();
        } catch (\Throwable $e) {
            log_error('[Teardown] ' . static::class . ' failed: ' . get_class($e));
            return self::failure('A step failed; repeat the same request', 502, 'step_failed', 'unknown');
        }
    }

    /**
     * Check the fields and return the work. Changes nothing.
     *
     * @return \Closure():ApiResponse
     * @throws \InvalidArgumentException a field is malformed (400)
     */
    abstract protected function checkRequest(): \Closure;

    protected static function uuid(string $field, mixed $value): string
    {
        if (!is_string($value) || preg_match(self::UUID, $value) !== 1) {
            throw new \InvalidArgumentException("$field must be a UUID");
        }
        return strtolower($value);
    }

    protected static function date(string $field, mixed $value): \DateTimeImmutable
    {
        $date = is_string($value) && preg_match(self::RFC3339, $value) === 1 ? date_create_immutable($value) : false;
        if ($date === false) {
            throw new \InvalidArgumentException("$field must be an RFC 3339 date");
        }
        return $date;
    }

    /** The erase-after date to use: what was sent, but never less than a year after the request, nor (a back-dated request) from now. */
    protected static function eraseAfter(mixed $sent, \DateTimeImmutable $requestedAt): \DateTimeImmutable
    {
        $date = self::date('erase_after', $sent);
        if ($date < new \DateTimeImmutable('+' . self::MIN_DAYS_SENT . ' days')) {
            throw new \InvalidArgumentException('erase_after must be at least ' . self::MIN_DAYS_SENT . ' days in the future');
        }
        return max($date, $requestedAt->modify(self::MIN_RETENTION), new \DateTimeImmutable(self::MIN_RETENTION));
    }

    protected static function failure(string $message, int $status, string $code, ?string $step = null): ApiResponse
    {
        $response = new ApiResponse('error', $message, ['reason' => $code] + ($step === null ? [] : ['failed_step' => $step]), $status);
        $response->errorCode = $code;
        return $response;
    }

    private function refuseUnlessTrusted(): ?ApiResponse
    {
        $expected = ($this->secret)();
        if ($expected === '') {
            log_error('[Teardown] the internal secret is not configured');
            return self::failure('Teardown endpoint not configured', 503, 'not_configured');
        }
        $given = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
        if (!is_string($given) || !hash_equals($expected, $given)) {
            return self::failure('Unauthorized', 401, 'unauthorized');
        }
        return null;
    }
}
