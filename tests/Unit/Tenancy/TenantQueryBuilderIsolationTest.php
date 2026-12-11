<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PDO;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Tenancy\Tenant;
use StoneScriptPHP\Tenancy\TenantContext;
use StoneScriptPHP\Tenancy\TenantQueryBuilder;

/**
 * Tenant isolation of the shared-database TenantQueryBuilder.
 *
 * Up to 16.2.1 the tenant condition was added only while the WHERE list was empty, so find(), where(...)
 * reads, where(...)->update() and where(...)->delete() ran with no tenant scope and reached other tenants'
 * rows. Every read/write path below must stay inside the current tenant.
 *
 * @covers \StoneScriptPHP\Tenancy\TenantQueryBuilder
 */
final class TenantQueryBuilderIsolationTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite not available');
        }
        $this->db = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, tenant_id TEXT, name TEXT)');
        $this->db->exec("INSERT INTO products VALUES (1,'A','a1'),(2,'B','b1'),(3,'B','b2'),(4,'A','a2')");
        TenantContext::setTenant(new Tenant(id: 'A'));
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
    }

    private function q(): TenantQueryBuilder
    {
        return new TenantQueryBuilder($this->db, 'products');
    }

    private function row(int $id): array
    {
        return $this->db->query("SELECT * FROM products WHERE id = {$id}")->fetch();
    }

    public function testAllIsScoped(): void
    {
        self::assertSame([1, 4], array_map('intval', array_column($this->q()->all(), 'id')));
    }

    public function testFindDoesNotReturnAnotherTenantsRow(): void
    {
        self::assertNull($this->q()->find(2));
        self::assertSame('a1', $this->q()->find(1)['name']);
    }

    public function testWhereReadIsScoped(): void
    {
        self::assertSame([], $this->q()->where('name', 'b2')->get());
        self::assertSame([], $this->q()->whereIn('id', [2, 3])->get());
        self::assertSame(0, $this->q()->where('id', '>', 0)->where('name', 'b1')->count());
    }

    public function testWhereUpdateCannotTouchAnotherTenant(): void
    {
        self::assertSame(0, $this->q()->where('id', 2)->update(['name' => 'x']));
        self::assertSame('b1', $this->row(2)['name']);

        self::assertSame(1, $this->q()->where('id', 1)->update(['name' => 'a1x']));
        self::assertSame('a1x', $this->row(1)['name']);
    }

    public function testWhereDeleteCannotTouchAnotherTenant(): void
    {
        self::assertSame(0, $this->q()->where('id', 3)->delete());
        self::assertSame('b2', $this->row(3)['name']);
    }

    public function testUpdateCannotMoveARowToAnotherTenant(): void
    {
        $this->q()->where('id', 1)->update(['tenant_id' => 'B', 'name' => 'moved?']);
        self::assertSame('A', $this->row(1)['tenant_id']);
    }

    public function testTenantConditionIsAddedOnceWhenBuilderIsReused(): void
    {
        $b = $this->q()->where('name', 'a1');
        self::assertCount(1, $b->get());
        self::assertCount(1, $b->get());
        self::assertSame(1, $b->count());
    }

    public function testUpdateCannotMoveARowViaAnotherSpellingOfTheTenantColumn(): void
    {
        foreach (['TENANT_ID', 'Tenant_Id', 'products.tenant_id'] as $key) {
            $this->q()->where('id', 1)->update([$key => 'B']);
            self::assertSame('A', $this->row(1)['tenant_id'], $key);
        }
    }

    public function testTrailingNewlineKeysAreRejected(): void
    {
        foreach (["tenant_id\n", "TENANT_ID\n", "products.tenant_id\n"] as $key) {
            try {
                $this->q()->where('id', 1)->update([$key => 'B']);
                self::fail('update accepted ' . json_encode($key));
            } catch (\InvalidArgumentException) {
            }
            try {
                $this->q()->insert(['id' => 10, $key => 'B', 'name' => 'n']);
                self::fail('insert accepted ' . json_encode($key));
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame('A', $this->row(1)['tenant_id']);
        foreach (["id\n", "id\nOR"] as $col) {
            try {
                $this->q()->where($col, 1)->get();
                self::fail('where accepted ' . json_encode($col));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testEmptyTenantIdFailsClosed(): void
    {
        TenantContext::setTenant(new Tenant(id: ''));
        $this->expectException(\RuntimeException::class);
        $this->q()->all();
    }

    public function testQualifiedTenantColumnNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TenantQueryBuilder($this->db, 'products', tenantColumn: 'p.tenant_id');
    }

    public function testQuotedTenantColumnKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->q()->where('id', 1)->update(['"tenant_id"' => 'B']);
    }

    public function testOrInjectionThroughOperatorIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->q()->where('id', '= 2 OR 1 =', 1)->get();
    }

    public function testOrInjectionThroughColumnKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->q()->where(['id = 2 OR 1' => 1])->get();
    }

    public function testSubqueryInSelectIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->q()->select("(SELECT group_concat(name) FROM products) AS x")->get();
    }

    public function testExpressionInOrderByIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->q()->orderBy('(CASE WHEN 1=1 THEN id END)');
    }

    public function testPlainSelectAndOrderStillWork(): void
    {
        $rows = $this->q()->select(['id', 'products.name AS n'])->orderBy('id', 'desc')->get();
        self::assertSame([4, 1], array_map('intval', array_column($rows, 'id')));
        self::assertSame('a2', $rows[0]['n']);
    }

    public function testReusedBuilderFollowsATenantSwitch(): void
    {
        $b = $this->q()->where('name', 'b1');
        self::assertCount(0, $b->get());
        TenantContext::setTenant(new Tenant(id: 'B'));
        self::assertCount(1, $b->get());
    }

    public function testInsertWithoutTenantContextFailsClosed(): void
    {
        TenantContext::clear();
        $this->expectException(\RuntimeException::class);
        $this->q()->insert(['tenant_id' => 'B', 'name' => 'planted']);
    }

    public function testInsertAlwaysUsesTheCurrentTenant(): void
    {
        $this->q()->insert(['id' => 9, 'TENANT_ID' => 'B', 'name' => 'n']);
        self::assertSame('A', $this->row(9)['tenant_id']);
    }

    public function testFirstAndCountDoNotLimitALaterGet(): void
    {
        $b = $this->q();
        $b->first();
        $b->count();
        self::assertCount(2, $b->get());
    }

    public function testAutoFilterOffIsUnscoped(): void
    {
        $b = new TenantQueryBuilder($this->db, 'products', autoFilter: false);
        self::assertSame('b1', $b->find(2)['name']);
    }
}
