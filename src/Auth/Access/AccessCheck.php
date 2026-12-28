<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Access;

use StoneScriptPHP\Persistence\LogSanitizer;

/**
 * The one rule for a person in a tenant: tenant usable, membership active, tenant user active. Anything else, or a
 * read that fails, refuses. Answers are kept for a few seconds only (default 5), like the turned-off list; an
 * UNAVAILABLE answer is never kept at all.
 *
 * @since 19.0.0
 */
final class AccessCheck
{
    public const DEFAULT_TTL_SECONDS = 5;

    /** @var array<string, array{0: AccessVerdict, 1: int}> */
    private array $cache = [];

    /** @var array<string, array{0: list<string>, 1: int}> */
    private array $roleCache = [];

    /** @var callable():int */
    private $clock;

    public function __construct(
        private readonly AccessReader $reader,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function verdict(string $tenantId, string $identityId): AccessVerdict
    {
        $key = $tenantId . '|' . $identityId;
        $now = ($this->clock)();
        $hit = $this->cache[$key] ?? null;
        if ($hit !== null && $hit[1] > $now) {
            return $hit[0];
        }
        $verdict = $this->read($tenantId, $identityId);
        if ($verdict !== AccessVerdict::UNAVAILABLE && $this->ttlSeconds > 0) {
            $this->cache[$key] = [$verdict, $now + $this->ttlSeconds];
        } else {
            unset($this->cache[$key]);
        }
        return $verdict;
    }

    /**
     * True when every role the token carries is still held by the person (a demoted person loses the dropped role on the
     * next request). An unreadable answer is null: the caller refuses.
     *
     * @param list<string> $tokenRoles
     */
    public function rolesStillHeld(string $tenantId, string $identityId, array $tokenRoles): ?bool
    {
        $key = 'r|' . $tenantId . '|' . $identityId;
        $now = ($this->clock)();
        $hit = $this->roleCache[$key] ?? null;
        if ($hit === null || $hit[1] <= $now) {
            try {
                $held = $this->reader->roles($tenantId, $identityId);
            } catch (\Throwable $e) {
                log_error('AccessCheck: cannot read roles: ' . LogSanitizer::describe($e));
                unset($this->roleCache[$key]);
                return null;
            }
            $hit = [$held, $now + $this->ttlSeconds];
            if ($this->ttlSeconds > 0) {
                $this->roleCache[$key] = $hit;
            }
        }
        return array_diff($tokenRoles, $hit[0]) === [];
    }

    /** Forget kept answers (after this process itself changed a mark). */
    public function forget(): void
    {
        $this->cache = [];
    }

    private function read(string $tenantId, string $identityId): AccessVerdict
    {
        try {
            $main = $this->reader->mainState($tenantId, $identityId);
            if ($main === null || $main['tenant_status'] !== 'provisioned') {
                return AccessVerdict::TENANT_UNUSABLE;
            }
            if ($main['membership_status'] === null) {
                return AccessVerdict::NOT_A_MEMBER;
            }
            if ($main['membership_status'] !== 'active') {
                return AccessVerdict::MEMBERSHIP_INACTIVE;
            }
            return $this->reader->userStatus($tenantId, $identityId) === 'active'
                ? AccessVerdict::ALLOWED
                : AccessVerdict::USER_INACTIVE;
        } catch (\Throwable $e) {
            log_error('AccessCheck: cannot read access state: ' . LogSanitizer::describe($e));
            return AccessVerdict::UNAVAILABLE;
        }
    }
}
