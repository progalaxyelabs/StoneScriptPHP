<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\E2E;

use StoneScriptDB\GatewayClient;
use StoneScriptPHP\AuditTrail\AuditActor;
use StoneScriptPHP\AuditTrail\AuditQuery;
use StoneScriptPHP\AuditTrail\TenancyAuditOwnerVerifier;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\AuditTrail\AuditTrail;
use StoneScriptPHP\AuditTrail\AuditTrailException;
use StoneScriptPHP\RequestLogging\RequestLogger;
use StoneScriptPHP\Tenancy\Provisioning\GatewayTenantDatabaseCreator;

/**
 * The framework audit trail through a REAL gateway in its real deploy order, for the main database AND a tenant
 * database: register (functions, then the partitioned table declaration), use it (create / update / retrieve, delete
 * with children, restore), then migrate AGAIN twice with partitions and data present (the gateway's schema diff must
 * neither choke on PARTITION BY nor see the partitions as undeclared tables), and measure the per-request flush.
 */
final class RealGatewayAuditTrailTest extends RealGatewayTestCase
{
    private const TENANT = '7a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    /** App tables used to exercise delete-with-children (same for main and tenant). */
    private const APP_TABLES = [
        'tables/e2e_shops.pgsql' => "CREATE TABLE IF NOT EXISTS e2e_shops (\n    id UUID PRIMARY KEY,\n    name TEXT NOT NULL,\n    opened_on DATE\n);\n",
        'tables/e2e_bills.pgsql' => "CREATE TABLE IF NOT EXISTS e2e_bills (\n    id BIGSERIAL PRIMARY KEY,\n    shop_id UUID NOT NULL REFERENCES e2e_shops(id),\n    total NUMERIC(12,2) NOT NULL,\n    meta JSONB\n);\n",
        'tables/e2e_bill_lines.pgsql' => "CREATE TABLE IF NOT EXISTS e2e_bill_lines (\n    bill_id BIGINT NOT NULL REFERENCES e2e_bills(id),\n    line_no INT NOT NULL,\n    item TEXT NOT NULL,\n    PRIMARY KEY (bill_id, line_no)\n);\n",
        'functions/e2e_audit_seed.pgsql' => "CREATE OR REPLACE FUNCTION e2e_audit_seed(p_shop UUID)\nRETURNS INTEGER LANGUAGE plpgsql AS \$\$\nDECLARE v_bill BIGINT;\nBEGIN\n    INSERT INTO e2e_shops (id, name, opened_on) VALUES (p_shop, 'Shop', '2026-01-05');\n    INSERT INTO e2e_bills (shop_id, total, meta) VALUES (p_shop, 120.50, '{\"k\": [1, 2]}') RETURNING id INTO v_bill;\n    INSERT INTO e2e_bill_lines VALUES (v_bill, 1, 'pen'), (v_bill, 2, 'book');\n    INSERT INTO e2e_bills (shop_id, total) VALUES (p_shop, 0);\n    RETURN 5;\nEND;\n\$\$;\n",
        'functions/e2e_audit_snapshot.pgsql' => "CREATE OR REPLACE FUNCTION e2e_audit_snapshot(p_shop UUID)\nRETURNS TEXT LANGUAGE plpgsql AS \$\$\nBEGIN\n    RETURN (SELECT md5(string_agg(j, '|' ORDER BY j)) FROM (\n        SELECT to_jsonb(s)::text j FROM e2e_shops s WHERE s.id = p_shop\n        UNION ALL SELECT to_jsonb(b)::text FROM e2e_bills b WHERE b.shop_id = p_shop\n        UNION ALL SELECT to_jsonb(l)::text FROM e2e_bill_lines l JOIN e2e_bills b ON b.id = l.bill_id WHERE b.shop_id = p_shop) x);\nEND;\n\$\$;\n",
        'functions/e2e_audit_count.pgsql' => "CREATE OR REPLACE FUNCTION e2e_audit_count(p_action TEXT)\nRETURNS BIGINT LANGUAGE plpgsql AS \$\$\nBEGIN\n    RETURN (SELECT count(*) FROM framework_audit_records WHERE action = p_action);\nEND;\n\$\$;\n",
        'functions/e2e_audit_partitions.pgsql' => "CREATE OR REPLACE FUNCTION e2e_audit_partitions()\nRETURNS TEXT LANGUAGE plpgsql AS \$\$\nBEGIN\n    RETURN (SELECT string_agg(n.nspname, ',' ORDER BY c.relname) FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE i.inhparent = 'framework_audit_records'::regclass);\nEND;\n\$\$;\n",
    ];

    private static function auditFiles(bool $main): array
    {
        $t = self::frameworkRoot() . '/src/Templates/AuditTrail';
        $files = ['tables/framework_audit_records.pgsql' => (string) file_get_contents("$t/tables/framework_audit_records.pgsql.template")];
        foreach (glob("$t/functions/*.template") ?: [] as $f) {
            $files['functions/' . basename($f, '.template')] = (string) file_get_contents($f);
        }
        if ($main) {
            $files['functions/framework_audit_is_tenant_owner.pgsql'] = (string) file_get_contents("$t/main/functions/framework_audit_is_tenant_owner.pgsql.template");
            // the framework tenancy membership table (what the default owner check reads) + a seed function
            $files['tables/tenant_memberships.pgsql'] = "CREATE TABLE IF NOT EXISTS tenant_memberships (\n    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),\n    identity_id UUID NOT NULL,\n    tenant_id UUID NOT NULL,\n    is_tenant_owner BOOLEAN NOT NULL DEFAULT FALSE,\n    status TEXT NOT NULL DEFAULT 'active'\n);\n";
            $files['functions/e2e_add_member.pgsql'] = "CREATE OR REPLACE FUNCTION e2e_add_member(p_tenant UUID, p_identity UUID, p_owner BOOLEAN)\nRETURNS VOID LANGUAGE plpgsql AS \$\$\nBEGIN\n    INSERT INTO tenant_memberships (identity_id, tenant_id, is_tenant_owner) VALUES (p_identity, p_tenant, p_owner);\nEND;\n\$\$;\n";
        }
        return $files + self::APP_TABLES;
    }

    private function trailFor(GatewayClient $client): AuditTrail
    {
        return (new AuditTrail(
            static function (?string $tenant, string $fn, array $args) use ($client): array {
                $client->setTenantId($tenant);
                return $client->callFunction($fn, $args);
            },
            static fn (): ?string => $client->getTenantId()
        ))->actingAs(AuditActor::service('svc-e2e'))->withSource('e2e')->withRequestId('req-e2e');
    }

    public function testAuditTrailThroughTheRealGatewayMainAndTenant(): void
    {
        RequestLogger::reset();
        $platform = $this->newPlatformName('e2eaud');
        $project = $this->makeProject(self::auditFiles(true));
        foreach (self::auditFiles(false) as $rel => $content) {
            $path = "$project/src/postgresql/tenant/postgresql/$rel";
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }
            file_put_contents($path, $content);
        }
        $env = ['DB_GATEWAY_TENANT_SCHEMA_NAME' => 'tenant'];

        // A new platform: issue its deploy token into a private file (gateway 4.10+ token scopes); later runs use it.
        $tokenDir = sys_get_temp_dir() . '/ssp-e2e-deploy-' . bin2hex(random_bytes(4));
        mkdir($tokenDir, 0700);
        $tokenFile = "$tokenDir/deploy.token";
        [$out, $err, $code] = $this->runCli('gateway-register-main.php', $project, $platform, ['--retry=1', '--delay=0', "--issue-deploy-token=$tokenFile"], $env);
        $this->assertSame(0, $code, "register-main:\n$out\n$err");
        $env['DB_GATEWAY_DEPLOY_TOKEN_FILE'] = $tokenFile;
        [$out, $err, $code] = $this->runCli('gateway-register-tenant.php', $project, $platform, [], $env);
        $this->assertSame(0, $code, "register-tenant:\n$out\n$err");

        // A new tenant database the way provisioning creates it: the runtime token + GatewayTenantDatabaseCreator.
        [$runtimeToken, $err, $code] = $this->runCli('gateway-provision-token.php', $project, $platform, ['--quiet'], $env);
        $this->assertSame(0, $code, "provision-token:\n$err");
        $created = (new GatewayTenantDatabaseCreator($platform, self::$url, trim($runtimeToken), 'tenant'))->create(self::TENANT);
        $this->assertNotNull($created, 'tenant database created');

        $client = new GatewayClient(self::$url, $platform, 'main', 'tenant', null, null, trim($runtimeToken));
        foreach ([null, self::TENANT] as $route) {
            $where = $route === null ? 'main' : 'tenant';
            $client->setTenantId($route);
            $shop = $route === null ? 'aaaaaaaa-1111-4111-8111-000000000001' : 'bbbbbbbb-2222-4222-8222-000000000002';
            $client->callFunction('e2e_audit_seed', [$shop]);
            $snapshot = $client->callFunction('e2e_audit_snapshot', [$shop])[0]['e2e_audit_snapshot'];

            $audit = $this->trailFor($client);
            $audit->created('e2e_shops', ['id' => $shop], 'seeded');
            $audit->updated('e2e_shops', ['id' => $shop], ['name' => 'Old', 'opened_on' => '2026-01-05'], ['name' => 'Shop', 'opened_on' => '2026-01-05']);
            $audit->retrieved('e2e_bills', [['id' => 1], ['id' => 2]]);
            $this->assertSame(3, $audit->flush(), "$where: one flush writes the three records");
            $this->assertSame('framework_audit_partitions,framework_audit_partitions', $client->callFunction('e2e_audit_partitions', [])[0]['e2e_audit_partitions'], "$where: partitions created on demand outside public");

            $removal = $audit->delete('e2e_shops', ['id' => $shop], 'e2e cleanup', 'T-E2E');
            $this->assertSame(5, $removal->rows, "$where: shop + 2 bills + 2 lines moved");
            $this->assertEquals(['public.e2e_shops' => 1, 'public.e2e_bills' => 2, 'public.e2e_bill_lines' => 2], $removal->tables);
            $this->assertNull($client->callFunction('e2e_audit_snapshot', [$shop])[0]['e2e_audit_snapshot'], "$where: rows gone");
            $this->assertSame(5, (int) $client->callFunction('e2e_audit_count', ['delete'])[0]['e2e_audit_count']);

            $restored = $audit->restore($removal->removalGroup, 'e2e restore');
            $this->assertSame(5, $restored->rows);
            $this->assertSame($snapshot, $client->callFunction('e2e_audit_snapshot', [$shop])[0]['e2e_audit_snapshot'], "$where: restored rows equal the originals");

            try {
                $audit->restore($removal->removalGroup, 'again');
                $this->fail("$where: second restore accepted");
            } catch (AuditTrailException $e) {
                $this->assertSame('framework_audit_already_restored', $e->reason(), "$where: the app code crossed the real gateway");
            }
            if ($route === null) {
                try {
                    // the fixture's `members` table has no primary key and references users
                    $uid = $client->callFunction('create_user', ['audit.e2e@example.test', 'A'])[0]['user_id'] ?? null;
                    $this->assertNotNull($uid);
                    $org = $client->callFunction('create_org', ['Org'])[0]['org_id'];
                    $client->callFunction('create_member', [$uid, $org]);
                    $audit->delete('orgs', ['id' => $org], 'x');
                    $this->fail('a referencing table without a primary key was accepted');
                } catch (AuditTrailException $e) {
                    $this->assertSame('framework_audit_refused', $e->reason());
                    $this->assertSame(422, $e->getHttpStatusCode());
                }
            }

            // overhead: one flush per request (1 retrieve + 1 update entry) through real HTTP + gateway
            $n = 30;
            $t0 = hrtime(true);
            for ($i = 0; $i < $n; $i++) {
                $audit->retrieved('e2e_bills', [['id' => $i + 1]]);
                $audit->updated('e2e_bills', ['id' => 1], ['total' => $i], ['total' => $i + 1]);
                $audit->flush();
            }
            $ms = (hrtime(true) - $t0) / 1e6 / $n;
            fwrite(STDERR, sprintf("\n[audit-trail e2e] %s: mean flush (1 request's records, real gateway) = %.2f ms\n", $where, $ms));
            $this->assertLessThan(50.0, $ms, 'the per-request flush stays cheap');
        }

        // Owner-only read through the real default owner check (main DB tenant_memberships) and the tenant database.
        $owner = '0a0a0a0a-1111-4111-8111-0000000000aa';
        $staff = '0b0b0b0b-2222-4222-8222-0000000000bb';
        $client->setTenantId(null);
        $client->callFunction('e2e_add_member', [self::TENANT, $owner, true]);
        $client->callFunction('e2e_add_member', [self::TENANT, $staff, false]);
        AuditTrail::resetForTests();
        AuditTrail::useOwnerVerifier(new TenancyAuditOwnerVerifier(static function (string $fn, array $args) use ($client): array {
            $client->setTenantId(null);
            return $client->callFunction($fn, $args);
        }));
        try {
            AuthContext::setUser(AuthenticatedUser::fromPayload(['identity_id' => $staff, 'tenant_id' => self::TENANT, 'roles' => ['owner', 'admin']]));
            try {
                $this->trailFor($client)->query(new AuditQuery(table: 'e2e_shops'));
                $this->fail('staff read the audit trail');
            } catch (AuditTrailException $e) {
                $this->assertSame(403, $e->getHttpStatusCode(), 'staff with an owner ROLE claim is still refused');
            }
            AuthContext::setUser(AuthenticatedUser::fromPayload(['identity_id' => $owner, 'tenant_id' => self::TENANT]));
            $audit = (new AuditTrail(
                static function (?string $tenant, string $fn, array $args) use ($client): array {
                    $client->setTenantId($tenant);
                    return $client->callFunction($fn, $args);
                },
                static fn (): ?string => $client->getTenantId()
            ))->withSource('GET /audit/records')->withRequestId('req-owner-read');
            $history = $audit->query(new AuditQuery(table: 'e2e_shops', rowPk: ['id' => 'bbbbbbbb-2222-4222-8222-000000000002'], limit: 50));
            $this->assertSame(['restore', 'delete', 'update', 'create'], array_values(array_unique(array_column($history, 'action'))), 'the tenant shop\'s history, newest first');
            $deleted = array_values(array_filter($history, static fn (array $r): bool => $r['action'] === 'delete'));
            $this->assertSame('Shop', $deleted[0]['record']['name'], 'the entire row is in the delete record');
            $client->setTenantId(self::TENANT);
            $this->assertSame(1, (int) $client->callFunction('e2e_audit_count', ['retrieve'])[0]['e2e_audit_count'] - 31, 'the owner\'s read was itself recorded (1 + 30 overhead reads + 1 seed read)');
        } finally {
            AuthContext::clear();
            AuditTrail::resetForTests();
        }

        // Re-migrate twice with partitions and data present: the declaration must not be seen as drift.
        for ($i = 1; $i <= 2; $i++) {
            [$out, $err, $code] = $this->runCli('gateway-migrate-main.php', $project, $platform, ['--retry=1', '--delay=0'], $env);
            $this->assertSame(0, $code, "migrate-main #$i:\n$out\n$err");
            [$out, $err, $code] = $this->runCli('gateway-migrate-tenant.php', $project, $platform, ['--database-id=' . str_replace('-', '_', self::TENANT), '--retry=1', '--delay=0'], $env);
            $this->assertSame(0, $code, "migrate-tenant #$i:\n$out\n$err");
        }
        foreach ([null, self::TENANT] as $route) {
            $client->setTenantId($route);
            $this->assertGreaterThanOrEqual(5, (int) $client->callFunction('e2e_audit_count', ['restore'])[0]['e2e_audit_count'], 'audit rows survive every migrate');
        }
    }
}
