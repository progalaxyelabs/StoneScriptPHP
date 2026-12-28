<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\Access\AccessCheck;
use StoneScriptPHP\Auth\Access\AccessReader;
use StoneScriptPHP\Auth\Access\AccessVerdict;
use StoneScriptPHP\Auth\Middleware\TenantAccessMiddleware;
use StoneScriptPHP\Tenancy\Provisioning\MainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\PendingMarkStore;
use StoneScriptPHP\Tenancy\Provisioning\TenantAccessMarker;

/**
 * The one access rule: tenant usable + membership active + tenant user active; anything else, or an unreadable
 * answer, refuses. Plus the two-database mark with retry and last-word-wins.
 */
final class TenantAccessRuleTest extends TestCase
{
    private const T = '11111111-1111-4111-8111-111111111111';
    private const I = '22222222-2222-4222-8222-222222222222';

    private function reader(?array $main, ?string $user, bool $mainThrows = false, bool $userThrows = false): AccessReader
    {
        return new class($main, $user, $mainThrows, $userThrows) implements AccessReader {
            public int $reads = 0;
            public function __construct(public ?array $main, public ?string $user, private bool $mt, private bool $ut)
            {
            }
            public function mainState(string $tenantId, string $identityId): ?array
            {
                $this->reads++;
                if ($this->mt) {
                    throw new \RuntimeException('main down');
                }
                return $this->main;
            }
            public array $roles = ['owner'];
            public function roles(string $tenantId, string $identityId): array
            {
                if ($this->ut) {
                    throw new \RuntimeException('tenant down');
                }
                return $this->roles;
            }
            public function userStatus(string $tenantId, string $identityId): ?string
            {
                if ($this->ut) {
                    throw new \RuntimeException('tenant down');
                }
                return $this->user;
            }
        };
    }

    /** @return iterable<string, array{?array, ?string, bool, bool, AccessVerdict}> */
    public static function cases(): iterable
    {
        $ok = ['tenant_status' => 'provisioned', 'membership_status' => 'active'];
        yield 'active passes' => [$ok, 'active', false, false, AccessVerdict::ALLOWED];
        yield 'user suspended' => [$ok, 'suspended', false, false, AccessVerdict::USER_INACTIVE];
        yield 'user removed (dead login)' => [$ok, 'removed', false, false, AccessVerdict::USER_INACTIVE];
        yield 'user missing' => [$ok, null, false, false, AccessVerdict::USER_INACTIVE];
        yield 'membership removed' => [['tenant_status' => 'provisioned', 'membership_status' => 'removed'], 'active', false, false, AccessVerdict::MEMBERSHIP_INACTIVE];
        yield 'membership suspended' => [['tenant_status' => 'provisioned', 'membership_status' => 'suspended'], 'active', false, false, AccessVerdict::MEMBERSHIP_INACTIVE];
        yield 'no membership' => [['tenant_status' => 'provisioned', 'membership_status' => null], 'active', false, false, AccessVerdict::NOT_A_MEMBER];
        yield 'unknown tenant' => [null, 'active', false, false, AccessVerdict::TENANT_UNUSABLE];
        yield 'tenant deprovisioning' => [['tenant_status' => 'deprovisioning', 'membership_status' => 'active'], 'active', false, false, AccessVerdict::TENANT_UNUSABLE];
        yield 'main unreadable' => [$ok, 'active', true, false, AccessVerdict::UNAVAILABLE];
        yield 'tenant db unreadable' => [$ok, 'active', false, true, AccessVerdict::UNAVAILABLE];
    }

    /** @dataProvider cases */
    public function testVerdict(?array $main, ?string $user, bool $mt, bool $ut, AccessVerdict $expected): void
    {
        $check = new AccessCheck($this->reader($main, $user, $mt, $ut), 0);
        self::assertSame($expected, $check->verdict(self::T, self::I));
    }

    public function testAnswerIsKeptOnlyForTheTtlAndUnavailableNeverKept(): void
    {
        $now = 1000;
        $reader = $this->reader(['tenant_status' => 'provisioned', 'membership_status' => 'active'], 'active');
        $check = new AccessCheck($reader, 5, static function () use (&$now): int {
            return $now;
        });
        $check->verdict(self::T, self::I);
        $check->verdict(self::T, self::I);
        self::assertSame(1, $reader->reads, 'second call inside the ttl is served from the kept answer');
        $reader->main = ['tenant_status' => 'provisioned', 'membership_status' => 'removed'];
        $now = 1006;
        self::assertSame(AccessVerdict::MEMBERSHIP_INACTIVE, $check->verdict(self::T, self::I), 'turn-off seen after the ttl');

        $down = $this->reader(null, null, true);
        $c2 = new AccessCheck($down, 5, static fn (): int => 1);
        $c2->verdict(self::T, self::I);
        $c2->verdict(self::T, self::I);
        self::assertSame(2, $down->reads);
    }

    /** @return array{0: ?ApiResponse, 1: bool} */
    private function runMw(AccessCheck $check, array $request): array
    {
        $reached = false;
        $res = (new TenantAccessMiddleware($check))->handle($request, static function ($r) use (&$reached) {
            $reached = true;
            return null;
        });
        return [$res, $reached];
    }

    public function testMiddlewareAllowsActiveAndRefusesTheRest(): void
    {
        $claims = ['tenant_id' => self::T, 'identity_id' => self::I];
        [$res, $reached] = $this->runMw(new AccessCheck($this->reader(['tenant_status' => 'provisioned', 'membership_status' => 'active'], 'active'), 0), ['jwt_claims' => $claims]);
        self::assertTrue($reached);
        self::assertNull($res);

        foreach ([[['tenant_status' => 'provisioned', 'membership_status' => 'removed'], 'active'], [['tenant_status' => 'provisioned', 'membership_status' => 'active'], 'removed']] as [$main, $user]) {
            [$res, $reached] = $this->runMw(new AccessCheck($this->reader($main, $user), 0), ['jwt_claims' => $claims]);
            self::assertFalse($reached);
            self::assertSame('access_denied', $res->errorCode);
        }
    }

    public function testDemotedPersonLosesTheDroppedRoleAtOnce(): void
    {
        $reader = $this->reader(['tenant_status' => 'provisioned', 'membership_status' => 'active'], 'active');
        $claims = ['tenant_id' => self::T, 'identity_id' => self::I, 'roles' => ['owner', 'admin']];
        [$res, $reached] = $this->runMw(new AccessCheck($reader, 0), ['jwt_claims' => $claims]);
        self::assertFalse($reached, 'token says admin, the person holds owner only');
        self::assertSame('access_denied', $res->errorCode);
        $reader->roles = ['owner', 'admin'];
        self::assertTrue($this->runMw(new AccessCheck($reader, 0), ['jwt_claims' => $claims])[1]);
        $reader->roles = ['owner'];
        self::assertTrue($this->runMw(new AccessCheck($reader, 0), ['jwt_claims' => ['tenant_id' => self::T, 'identity_id' => self::I, 'roles' => ['owner']]])[1]);
    }

    public function testMiddlewareUnreadableIsRetryable503(): void
    {
        [$res, $reached] = $this->runMw(new AccessCheck($this->reader(null, null, true), 0), ['jwt_claims' => ['tenant_id' => self::T, 'identity_id' => self::I]]);
        self::assertFalse($reached);
        self::assertSame('access_check_unavailable', $res->errorCode);
    }

    public function testMiddlewareSkipsPublicAndTenantlessAndRefusesTenantTokenWithoutPerson(): void
    {
        $check = new AccessCheck($this->reader(null, null, true), 0);
        self::assertTrue($this->runMw($check, [])[1]);
        self::assertTrue($this->runMw($check, ['jwt_claims' => ['identity_id' => self::I]])[1]);
        [$res, $reached] = $this->runMw($check, ['jwt_claims' => ['tenant_id' => self::T]]);
        self::assertFalse($reached);
        self::assertSame('access_denied', $res->errorCode);
    }

    // ---- the two-database mark ------------------------------------------------------------------------------

    private function stores(?string $membershipStatus = 'active'): array
    {
        $main = new class($membershipStatus) implements MainTenantStore {
            public array $set = [];
            public function __construct(public ?string $status)
            {
            }
            public function getTenantStatus(string $tenantId): ?string { return null; }
            public function upsertTenant(string $tenantId, string $name, ?string $slug, string $tenantDbName, string $createdByIdentityId): void {}
            public function setTenantStatus(string $tenantId, string $status): void {}
            public function createMembership(string $membershipId, string $tenantId, string $identityId, bool $isTenantOwner, ?string $invitedByIdentityId): void {}
            public function findMembership(string $tenantId, string $identityId): ?array
            {
                return $this->status === null ? null : ['id' => 'm1', 'status' => $this->status];
            }
            public function setMembershipStatus(string $membershipId, string $status, string $reason = '', string $actor = '', bool $ownerLoginDead = false): void
            {
                if ($status !== 'active' && $this->status === 'active' && !$ownerLoginDead && $membershipId === 'm1' && ($GLOBALS['__last_owner'] ?? false)) {
                    throw new \RuntimeException('cannot_suspend_tenant_owner');
                }
                $this->set[] = [$status, $reason, $actor, $ownerLoginDead];
                $this->status = $status;
            }
            public function mirrorMembershipStatus(string $membershipId, string $status, string $reason = '', string $actor = ''): void {}
            public function recordMirrorDrift(string $membershipId, string $authStatus): void {}
            public function clearMirrorDrift(string $membershipId): void {}
            public function listIdentityMemberships(string $identityId): array { return []; }
        };
        $pending = new class implements PendingMarkStore {
            /** @var array<string, array<string,string>> */
            public array $rows = [];
            private int $n = 0;
            public function savePending(string $tenantId, string $identityId, string $status, string $reason, string $actor): void
            {
                $this->rows[$tenantId . $identityId] = ['tenant_id' => $tenantId, 'identity_id' => $identityId, 'status' => $status, 'reason' => $reason, 'actor' => $actor, 'recorded_at' => 't' . (++$this->n)];
            }
            public function listPending(int $limit = 100): array { return array_values($this->rows); }
            public function pendingDone(string $tenantId, string $identityId, string $recordedAt): void
            {
                $k = $tenantId . $identityId;
                if (($this->rows[$k]['recorded_at'] ?? null) === $recordedAt) {
                    unset($this->rows[$k]);
                }
            }
        };
        return [$main, $pending];
    }

    public function testMarkChangesBothDatabasesAndClearsPending(): void
    {
        [$main, $pending] = $this->stores();
        $applied = [];
        $marker = new TenantAccessMarker($main, $pending, static function (...$a) use (&$applied): void {
            $applied[] = $a;
        });
        self::assertTrue($marker->mark(self::T, self::I, 'removed', 'identity erased', 'operator'));
        self::assertSame('removed', $main->status);
        self::assertSame([[self::T, self::I, 'removed', 'identity erased', 'operator']], $applied);
        self::assertSame([], $pending->rows);
    }

    public function testFailedTenantStepIsQueuedAndRetriedUntilDone(): void
    {
        [$main, $pending] = $this->stores();
        $fail = true;
        $marker = new TenantAccessMarker($main, $pending, static function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('tenant db down');
            }
        });
        self::assertFalse($marker->mark(self::T, self::I, 'removed', 'erased', 'op'));
        self::assertCount(1, $pending->rows);
        self::assertSame(1, $marker->retryPending());
        $fail = false;
        self::assertSame(0, $marker->retryPending());
        self::assertSame([], $pending->rows);
    }

    public function testQueuedRestoreCannotUndoALaterTurnOff(): void
    {
        [$main, $pending] = $this->stores('removed');
        $applied = [];
        $down = true;
        $marker = new TenantAccessMarker($main, $pending, static function (string $t, string $i, string $status) use (&$applied, &$down): void {
            if ($down) {
                throw new \RuntimeException('down');
            }
            $applied[] = $status;
        });
        $marker->mark(self::T, self::I, 'active', 'restore', 'op');   // queued, tenant step failed
        $marker->mark(self::T, self::I, 'removed', 'turned off after', 'op');   // later turn-off replaces it
        $down = false;
        $marker->retryPending();
        self::assertSame(['removed'], $applied, 'the older restore is gone; only the last word is applied');
    }

    public function testMembershipRefusalChangesNothing(): void
    {
        [$main, $pending] = $this->stores();
        $GLOBALS['__last_owner'] = true;
        try {
            $touched = false;
            $marker = new TenantAccessMarker($main, $pending, static function () use (&$touched): void {
                $touched = true;
            });
            try {
                $marker->mark(self::T, self::I, 'removed', 'r', 'op');
                self::fail('last-owner guard must refuse');
            } catch (\RuntimeException $e) {
                self::assertSame('cannot_suspend_tenant_owner', $e->getMessage());
            }
            self::assertFalse($touched);
            self::assertSame([], $pending->rows);
            // A dead owner login may be marked, with a reason.
            self::assertTrue($marker->mark(self::T, self::I, 'removed', 'identity erased in auth', 'op', true));
        } finally {
            unset($GLOBALS['__last_owner']);
        }
    }

    public function testPersonWithNoTenantUserCountsAsDone(): void
    {
        [$main, $pending] = $this->stores();
        $marker = new TenantAccessMarker($main, $pending, static function (): void {
            throw new \RuntimeException('user_not_found');
        });
        self::assertTrue($marker->mark(self::T, self::I, 'removed', 'r', 'op'));
        self::assertSame([], $pending->rows);
    }

    public function testReasonAndActorAreRequired(): void
    {
        [$main, $pending] = $this->stores();
        $marker = new TenantAccessMarker($main, $pending, static function (): void {
        });
        $this->expectException(\InvalidArgumentException::class);
        $marker->mark(self::T, self::I, 'removed', ' ', 'op');
    }
}
