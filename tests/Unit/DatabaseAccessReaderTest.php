<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\Access\AccessCheck;
use StoneScriptPHP\Auth\Access\AccessVerdict;
use StoneScriptPHP\Auth\Access\DatabaseAccessReader;
use StoneScriptPHP\Database;

/** The REAL reader (not a hand-made one) over the framework's gateway test double: the way Application wires it. */
final class DatabaseAccessReaderTest extends TestCase
{
    private const T = '11111111-1111-4111-8111-111111111111';
    private const I = '22222222-2222-4222-8222-222222222222';

    protected function tearDown(): void
    {
        Database::clearFakeMode();
    }

    private function fake(string $tenant, ?string $member, ?string $user): void
    {
        Database::fake([
            'tenancy_access_state' => static fn (array $p): array => [['o_tenant_status' => $tenant, 'o_membership_status' => $member]],
            'tenant_user_get_status' => static fn (array $p): array => $user === null ? [] : [['o_status' => $user]],
        ]);
    }

    public function testBuildsWithDefaultsAndAllowsAnActivePerson(): void
    {
        $this->fake('provisioned', 'active', 'active');
        $check = new AccessCheck(new DatabaseAccessReader(), 0);
        $this->assertSame(AccessVerdict::ALLOWED, $check->verdict(self::T, self::I));
    }

    public function testRemovedUserAndRemovedMembershipAreRefused(): void
    {
        $this->fake('provisioned', 'active', 'removed');
        $this->assertSame(AccessVerdict::USER_INACTIVE, (new AccessCheck(new DatabaseAccessReader(), 0))->verdict(self::T, self::I));
        $this->fake('provisioned', 'removed', 'active');
        $this->assertSame(AccessVerdict::MEMBERSHIP_INACTIVE, (new AccessCheck(new DatabaseAccessReader(), 0))->verdict(self::T, self::I));
        $this->fake('provisioned', 'active', null);
        $this->assertSame(AccessVerdict::USER_INACTIVE, (new AccessCheck(new DatabaseAccessReader(), 0))->verdict(self::T, self::I));
    }
}
