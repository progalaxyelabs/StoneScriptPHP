<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;

/**
 * POST /internal/account/{revoke,unrevoke,detach}: the person's side of closing (or reopening) an account, done by the
 * platform's {@see AccountTeardownHooks}.
 *
 * Errors: 400 invalid_request, 401 unauthorized, 409 owner_of_live_tenant (detach), 502 step_failed (repeat the same
 * request), 503 not_configured.
 */
final class PostAccountTeardownRoute extends TeardownRoute
{
    public const REVOKE = 'revoke';
    public const UNREVOKE = 'unrevoke';
    public const DETACH = 'detach';

    public mixed $identity_id = null;
    /** revoke: 'stop' (default) or 'delete' */
    public mixed $reason = null;
    /** detach only */
    public mixed $request_id = null;
    public mixed $requested_at = null;
    public mixed $erase_after = null;

    /**
     * @param \Closure():string $secret
     * @param self::REVOKE|self::UNREVOKE|self::DETACH $action
     */
    public function __construct(\Closure $secret, private readonly AccountTeardownHooks $hooks, private readonly string $action)
    {
        parent::__construct($secret);
    }

    protected function checkRequest(): \Closure
    {
        $identity = self::uuid('identity_id', $this->identity_id);
        $work = match ($this->action) {
            self::REVOKE => $this->revoke($identity),
            self::UNREVOKE => function () use ($identity): array {
                $this->hooks->unrevoke($identity);
                return [];
            },
            self::DETACH => $this->detach($identity),
        };
        return function () use ($work, $identity): ApiResponse {
            try {
                $counts = $work();
            } catch (OwnerOfLiveTenantException) {
                return self::failure('This person still owns a live tenant', 409, 'owner_of_live_tenant');
            } catch (\Throwable $e) {
                log_error("[AccountTeardown] {$this->action} failed for identity=$identity: " . get_class($e));
                return self::failure('A step failed; repeat the same request', 502, 'step_failed', $this->action);
            }
            log_info("[AccountTeardown] {$this->action} done for identity=$identity");
            return new ApiResponse('ok', 'Done', ['success' => true] + $counts);
        };
    }

    /** @return \Closure():array<string,int> */
    private function revoke(string $identity): \Closure
    {
        $reason = $this->reason ?? AccountTeardownHooks::REASON_STOP;
        if ($reason !== AccountTeardownHooks::REASON_STOP && $reason !== AccountTeardownHooks::REASON_DELETE) {
            throw new \InvalidArgumentException("reason must be 'stop' or 'delete'");
        }
        return function () use ($identity, $reason): array {
            $this->hooks->revoke($identity, $reason);
            return [];
        };
    }

    /** @return \Closure():array<string,int> */
    private function detach(string $identity): \Closure
    {
        $request = new DeprovisionRequest(
            '',
            self::uuid('request_id', $this->request_id),
            $identity,
            'user_requested',
            self::eraseAfter($this->erase_after, self::date('requested_at', $this->requested_at)),
            null,
            $identity,
        );
        return fn (): array => $this->hooks->detach($request);
    }
}
