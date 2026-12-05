<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseMainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\MainDbScope;

/**
 * 16.0.1: main-database writes of the tenancy flow reach the MAIN database even when the request is routed to a tenant database
 * (an invitation accepted in the inviting tenant's context). Found by a platform dress rehearsal: the accept answered 502 after the
 * authority membership and the tenant-DB role were already written.
 *
 * @covers \StoneScriptPHP\Tenancy\Provisioning\MainDbScope
 */
final class MainDbScopeTest extends TestCase
{
    public function testTheCallSeesNoTenantRoutedAndTheRoutingIsRestored(): void
    {
        $routed = 'tenant-a';
        $seen = [];
        $scope = new MainDbScope(
            function () use (&$routed) { return $routed; },
            function (?string $id) use (&$routed) { $routed = $id; },
            static fn () => false
        );
        $rows = ($scope->caller(function (string $fn, array $args) use (&$routed, &$seen) {
            $seen[] = [$fn, $routed, $args];
            return [['o_id' => 'm1']];
        }))('tenancy_create_membership', ['m1', 't1']);

        self::assertSame([['o_id' => 'm1']], $rows);
        self::assertSame([['tenancy_create_membership', null, ['m1', 't1']]], $seen, 'ran with NO tenant routed');
        self::assertSame('tenant-a', $routed, 'routing put back');
    }

    public function testTheRoutingIsRestoredWhenTheCallThrows(): void
    {
        $routed = 'tenant-a';
        $scope = new MainDbScope(
            function () use (&$routed) { return $routed; },
            function (?string $id) use (&$routed) { $routed = $id; },
            static fn () => false
        );
        try {
            ($scope->caller(static fn () => throw new \RuntimeException('gateway down')))('fn', []);
            self::fail('expected the exception');
        } catch (\RuntimeException) {
            self::assertSame('tenant-a', $routed);
        }
    }

    public function testNoRoutingAndFakedDatabaseTouchNothing(): void
    {
        $sets = 0;
        $none = new MainDbScope(static fn () => null, function () use (&$sets) { $sets++; }, static fn () => false);
        self::assertSame(1, $none->run(static fn () => 1));
        $faked = new MainDbScope(static fn () => throw new \LogicException('no gateway under fake'), function () use (&$sets) { $sets++; }, static fn () => true);
        self::assertSame(2, $faked->run(static fn () => 2));
        self::assertSame(0, $sets);
    }

    public function testTheDefaultScopeRunsOutsideGatewayModeWithoutTouchingTheGatewayClient(): void
    {
        // Under Database::fake() (as here) isGatewayMode() is false: the default scope must not call getGatewayClient(), which throws
        // outside gateway mode (direct / pgandroid); the same branch covers those modes.
        \StoneScriptPHP\Database::fake([]);
        try {
            self::assertSame('ran', (new MainDbScope())->run(static fn () => 'ran'));
        } finally {
            \StoneScriptPHP\Database::clearFakeMode();
        }
    }

    public function testTheStoreDefaultCallerIsMainScoped(): void
    {
        $store = new DatabaseMainTenantStore();
        $fn = (new \ReflectionObject($store))->getProperty('fn')->getValue($store);
        self::assertInstanceOf(\Closure::class, $fn);
        self::assertSame(MainDbScope::class, (new \ReflectionFunction($fn))->getClosureScopeClass()?->getName());
    }
}
