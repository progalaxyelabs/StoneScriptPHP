<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use App\Lib\DataExport\CsvStreamExporter;
use App\Lib\DataExport\ExportRowBudget;
use App\Lib\DataExport\ExportRowCapExceededException;
use App\Lib\DataExport\ExportWorker;
use App\Lib\DataExport\KeysetPager;
use PHPUnit\Framework\TestCase;
use StoneScriptDB\GatewayClient;
use StoneScriptPHP\Database;
use StoneScriptPHP\Db\GatewayTransport;
use StoneScriptPHP\Tests\Support\DirectSqlScanner;

/**
 * The generated data-export worker reads every table page by page through Database::fn() (keyset pagination):
 * no connection of its own, no SQL built in PHP. These tests run the generated worker files themselves.
 */
final class DataExportKeysetWorkerTest extends TestCase
{
    private const TEMPLATES = __DIR__ . '/../../src/Templates/DataExport';

    private static ?string $loadedDir = null;
    private ?string $artifactDir = null;
    /** @var list<array{0:string,1:array}> */
    private array $calls = [];

    public static function setUpBeforeClass(): void
    {
        if (self::$loadedDir !== null) {
            return;
        }
        require_once __DIR__ . '/../Support/DataExport/fn-stubs.php';
        self::$loadedDir = sys_get_temp_dir() . '/ssp-data-export-' . bin2hex(random_bytes(4));
        mkdir(self::$loadedDir, 0777, true);
        foreach (['ExportRowCapExceededException', 'ExportRowBudget', 'CellSanitizer', 'KeysetPager', 'CsvStreamExporter', 'ExportWorker'] as $class) {
            $file = self::$loadedDir . "/$class.php";
            copy(self::TEMPLATES . "/worker/$class.php.template", $file);
            require_once $file;
        }
    }

    protected function setUp(): void
    {
        $this->artifactDir = sys_get_temp_dir() . '/ssp-data-export-artifacts-' . bin2hex(random_bytes(4));
        mkdir($this->artifactDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Database::clearFakeMode();
        (new \ReflectionProperty(Database::class, '_instance'))->setValue(null, null);
        foreach (glob($this->artifactDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->artifactDir);
        parent::tearDown();
    }

    /** A page function over $rows (sorted by id), honouring the contract; records every call. */
    private function pageFunction(array $rows, string $scopeColumn = 'tenant_id'): \Closure
    {
        return function (array $params) use ($rows, $scopeColumn): array {
            $this->calls[] = ['page', $params];
            [$scope, $after, $limit] = $params;
            $out = array_values(array_filter($rows, fn($r) => (string) $r[$scopeColumn] === $scope
                && ($after === null || $r['id'] > (int) $after)));
            return array_slice($out, 0, $limit);
        };
    }

    private function rows(int $n, string $tenant = 't1', int $start = 1): array
    {
        $rows = [];
        for ($i = $start; $i < $start + $n; $i++) {
            $rows[] = ['id' => $i, 'tenant_id' => $tenant, 'note' => "n$i"];
        }
        return $rows;
    }

    private function table(string $fn = 'export_page_orders', ?string $scope = 'tenant_id'): array
    {
        return ['function' => $fn, 'key' => 'id', 'scope_column' => $scope, 'columns' => ['id', 'note']];
    }

    // ── KeysetPager ──────────────────────────────────────────────────────────

    public function test_pages_through_the_function_by_key_until_a_short_page(): void
    {
        $all = array_merge($this->rows(5, 't1'), $this->rows(3, 't2', 100));
        Database::fake(['export_page_orders' => $this->pageFunction($all)]);

        $batches = [];
        $total = KeysetPager::stream($this->table(), 't1', 2, new ExportRowBudget(100), function ($b) use (&$batches) {
            $batches[] = array_column($b, 'id');
        });

        $this->assertSame(5, $total);
        $this->assertSame([[1, 2], [3, 4], [5]], $batches);
        $this->assertSame(
            [['t1', null, 2], ['t1', '2', 2], ['t1', '4', 2]],
            array_column($this->calls, 1),
            'first page with NULL, then the last key of the previous page'
        );
    }

    public function test_an_exact_multiple_ends_on_an_empty_page(): void
    {
        Database::fake(['export_page_orders' => $this->pageFunction($this->rows(4))]);
        $total = KeysetPager::stream($this->table(), 't1', 2, new ExportRowBudget(100), fn() => null);
        $this->assertSame(4, $total);
        $this->assertCount(3, $this->calls);
    }

    public function test_a_row_outside_the_scope_fails_before_anything_is_written(): void
    {
        // A page function that forgot its WHERE clause.
        Database::fake(['export_page_orders' => fn() => [['id' => 1, 'tenant_id' => 't1', 'note' => 'a'], ['id' => 2, 'tenant_id' => 't2', 'note' => 'b']]]);
        $written = 0;
        try {
            KeysetPager::stream($this->table(), 't1', 10, new ExportRowBudget(100), function ($b) use (&$written) {
                $written += count($b);
            });
            $this->fail('expected a scope failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('outside the requested scope', $e->getMessage());
        }
        $this->assertSame(0, $written);
    }

    public function test_a_function_that_ignores_p_after_key_fails_instead_of_looping(): void
    {
        Database::fake(['export_page_orders' => fn() => $this->rows(2)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("previous page's last key '2' again");
        KeysetPager::stream($this->table(), 't1', 2, new ExportRowBudget(100), fn() => null);
    }

    public function test_a_function_using_greater_or_equal_fails_instead_of_repeating_the_boundary_row(): void
    {
        $rows = $this->rows(5);
        Database::fake(['export_page_orders' => fn(array $p) => array_slice(array_values(array_filter(
            $rows,
            fn($r) => $p[1] === null || $r['id'] >= (int) $p[1]
        )), 0, $p[2])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('strictly greater than p_after_key');
        KeysetPager::stream($this->table(), 't1', 2, new ExportRowBudget(100), fn() => null);
    }

    public function test_a_function_that_ignores_p_limit_fails(): void
    {
        Database::fake(['export_page_orders' => fn() => $this->rows(5)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must honour p_limit');
        KeysetPager::stream($this->table(), 't1', 2, new ExportRowBudget(100), fn() => null);
    }

    public function test_a_missing_exported_column_fails(): void
    {
        Database::fake(['export_page_orders' => fn() => [['id' => 1, 'tenant_id' => 't1']]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("no column 'note'");
        KeysetPager::stream($this->table(), 't1', 2, new ExportRowBudget(100), fn() => null);
    }

    public function test_config_identifiers_are_checked(): void
    {
        foreach ([
            ['function' => 'x; drop', 'key' => 'id', 'columns' => ['id']],
            ['function' => 'f', 'key' => 'id desc', 'columns' => ['id']],
            ['function' => 'f', 'key' => 'id', 'columns' => []],
            ['function' => 'f', 'key' => 'id', 'columns' => ['a b']],
            ['function' => 'f', 'key' => 'id', 'scope_column' => 'x-y', 'columns' => ['id']],
        ] as $bad) {
            try {
                KeysetPager::assertConfig($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_row_cap_is_shared_by_every_table_of_a_job(): void
    {
        Database::fake([
            'export_page_a' => $this->pageFunction($this->rows(3)),
            'export_page_b' => $this->pageFunction($this->rows(3)),
        ]);
        $budget = new ExportRowBudget(5);
        KeysetPager::stream($this->table('export_page_a'), 't1', 10, $budget, fn() => null);
        $this->expectException(ExportRowCapExceededException::class);
        KeysetPager::stream($this->table('export_page_b'), 't1', 10, $budget, fn() => null);
    }

    public function test_csv_follows_the_manifest_column_order_and_neutralises_formulas(): void
    {
        Database::fake(['export_page_orders' => fn() => [['note' => '=HYPERLINK("x")', 'tenant_id' => 't1', 'id' => 7]]]);
        $path = $this->artifactDir . '/out.csv';
        $csv = new CsvStreamExporter($path);
        $this->assertSame(1, $csv->exportTable('orders', $this->table(), 't1', 10, new ExportRowBudget(10)));
        $csv->close();
        $this->assertSame("# table: orders\nid,note\n7,\"'=HYPERLINK(\"\"x\"\")\"\n", file_get_contents($path));
    }

    // ── ExportWorker ─────────────────────────────────────────────────────────

    private function worker(array $overrides): ExportWorker
    {
        return new ExportWorker(array_merge([
            'account' => [],
            'tenants' => [],
            'tenancy_mode' => 'single',
            'artifact_dir' => $this->artifactDir,
            'batch_size' => 2,
            'row_cap' => 100,
            'concurrency' => 1,
            'download_ttl_hours' => 72,
        ], $overrides));
    }

    /** @return array{0:\Closure,1:\Closure,2:\Closure} claim, complete, fail recorders */
    private function queue(array $job): array
    {
        $claimed = false;
        return [
            function () use ($job, &$claimed) {
                $this->calls[] = ['claim_export_job', []];
                if ($claimed) {
                    return [];
                }
                $claimed = true;
                return [$job + ['format' => 'csv', 'tenant_id' => '', 'requested_by' => 'u1']];
            },
            function (array $p) {
                $this->calls[] = ['complete_export_job', $p];
                return [];
            },
            function (array $p) {
                $this->calls[] = ['fail_export_job', $p];
                return [];
            },
        ];
    }

    private function callsNamed(string $fn): array
    {
        return array_values(array_filter($this->calls, fn($c) => $c[0] === $fn));
    }

    public function test_a_tenant_job_exports_only_that_tenant_and_completes(): void
    {
        [$claim, $complete, $fail] = $this->queue(['job_uuid' => 'j1', 'export_scope' => 'tenant', 'tenant_id' => 't1']);
        Database::fake([
            'claim_export_job' => $claim, 'complete_export_job' => $complete, 'fail_export_job' => $fail,
            'export_page_orders' => $this->pageFunction(array_merge($this->rows(3, 't1'), $this->rows(2, 't2', 50))),
        ]);

        $this->assertSame(1, $this->worker(['tenants' => ['orders' => $this->table()]])->runOnce());

        $this->assertSame([], $this->callsNamed('fail_export_job'));
        $done = $this->callsNamed('complete_export_job');
        $this->assertCount(1, $done);
        $this->assertSame('j1', $done[0][1][0]);
        $this->assertSame("# table: orders\nid,note\n1,n1\n2,n2\n3,n3\n", file_get_contents($done[0][1][1]));
        foreach ($this->callsNamed('page') as $page) {
            $this->assertSame('t1', $page[1][0], 'the page function always gets the job tenant');
        }
    }

    public function test_a_table_without_scope_column_fails_the_job_and_leaves_no_file(): void
    {
        [$claim, $complete, $fail] = $this->queue(['job_uuid' => 'j2', 'export_scope' => 'account', 'requested_by' => 'u1']);
        Database::fake([
            'claim_export_job' => $claim, 'complete_export_job' => $complete, 'fail_export_job' => $fail,
            'export_page_identities' => fn() => [['id' => 'u1', 'note' => 'x']],
        ]);

        $this->worker(['account' => ['identities' => $this->table('export_page_identities', null)]])->runOnce();

        $this->assertSame([], $this->callsNamed('complete_export_job'));
        $failed = $this->callsNamed('fail_export_job');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString("'identities' has no 'scope_column'", $failed[0][1][1]);
        $this->assertSame([], $this->callsNamed('page'));
        $this->assertSame([], glob($this->artifactDir . '/*'));
    }

    public function test_a_scope_violation_mid_export_fails_the_job_and_deletes_the_partial_file(): void
    {
        [$claim, $complete, $fail] = $this->queue(['job_uuid' => 'j3', 'export_scope' => 'tenant', 'tenant_id' => 't1']);
        $page = 0;
        Database::fake([
            'claim_export_job' => $claim, 'complete_export_job' => $complete, 'fail_export_job' => $fail,
            'export_page_orders' => function () use (&$page) {
                return ++$page === 1 ? $this->rows(2, 't1') : $this->rows(2, 't2', 10);
            },
        ]);

        $this->worker(['tenants' => ['orders' => $this->table()]])->runOnce();

        $this->assertSame([], $this->callsNamed('complete_export_job'));
        $this->assertCount(1, $this->callsNamed('fail_export_job'));
        $this->assertSame([], glob($this->artifactDir . '/*'), 'the partial file with page 1 is gone');
    }

    public function test_db_per_tenant_without_the_gateway_refuses(): void
    {
        [$claim, $complete, $fail] = $this->queue(['job_uuid' => 'j4', 'export_scope' => 'tenant', 'tenant_id' => 't1']);
        Database::fake([
            'claim_export_job' => $claim, 'complete_export_job' => $complete, 'fail_export_job' => $fail,
            'export_page_orders' => $this->pageFunction($this->rows(1)),
        ]);

        $this->worker(['tenancy_mode' => 'db_per_tenant', 'tenants' => ['orders' => $this->table()]])->runOnce();

        $failed = $this->callsNamed('fail_export_job');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('needs DB_MODE=gateway', $failed[0][1][1]);
        $this->assertSame([], $this->callsNamed('page'));
    }

    public function test_an_unknown_tenancy_mode_refuses(): void
    {
        [$claim, $complete, $fail] = $this->queue(['job_uuid' => 'j5', 'export_scope' => 'tenant', 'tenant_id' => 't1']);
        Database::fake(['claim_export_job' => $claim, 'complete_export_job' => $complete, 'fail_export_job' => $fail]);
        $this->worker(['tenancy_mode' => 'guess', 'tenants' => ['orders' => $this->table()]])->runOnce();
        $this->assertStringContainsString("'tenancy_mode' must be explicitly", $this->callsNamed('fail_export_job')[0][1][1]);
    }

    /** A gateway client that records which database (tenant id) every call went to. */
    private function recordingGateway(bool $pageFails): GatewayClient
    {
        $client = new class ('http://gateway.invalid', 'p', 'main', 'tenant') extends GatewayClient {
            /** @var list<array{0:string,1:?string,2:array}> */
            public array $seen = [];
            public bool $pageFails = false;
            private bool $claimed = false;

            public function callFunction(string $function_name, #[\SensitiveParameter] array $params = []): array
            {
                $this->seen[] = [$function_name, $this->getTenantId(), $params];
                if ($function_name === 'claim_export_job') {
                    if ($this->claimed) {
                        return [];
                    }
                    $this->claimed = true;
                    return [['job_uuid' => 'j7', 'export_scope' => 'tenant', 'format' => 'csv', 'requested_by' => 'u1', 'tenant_id' => 't9']];
                }
                if ($function_name === 'export_page_orders') {
                    // a failing page function returns a row without the exported column
                    // wire: [actor, scope, scopeValue, afterKey, batch]
                    return ($params[3] ?? null) === null ? [$this->pageFails ? ['id' => 1] : ['id' => 1, 'note' => 'only row']] : [];
                }
                return [];
            }
        };
        $client->pageFails = $pageFails;
        $db = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Database::class, 'transport'))->setValue($db, new GatewayTransport($client));
        (new \ReflectionProperty(Database::class, '_instance'))->setValue(null, $db);
        return $client;
    }

    public function test_db_per_tenant_resets_the_routing_when_the_export_fails(): void
    {
        $client = $this->recordingGateway(pageFails: true);
        $this->worker(['tenancy_mode' => 'db_per_tenant', 'tenants' => ['orders' => $this->table('export_page_orders', null)]])->runOnce();

        $byFn = [];
        foreach ($client->seen as [$fn, $tenant]) {
            $byFn[$fn][] = $tenant;
        }
        $this->assertSame(['t9'], array_unique($byFn['export_page_orders']));
        $this->assertSame([null], $byFn['fail_export_job'] ?? ['missing'], 'the failure is recorded on the main database');
        $this->assertArrayNotHasKey('complete_export_job', $byFn);
        $this->assertNull($client->getTenantId(), 'routing is reset after the failed job');
        $this->assertSame([], glob($this->artifactDir . '/*'));
    }

    /**
     * db_per_tenant on the real gateway transport: only the page calls of the job are routed to the tenant
     * database; the job-queue calls stay on the main database, and the routing is reset afterwards.
     */
    public function test_db_per_tenant_routes_only_the_page_calls_to_the_tenant_database(): void
    {
        $client = new class ('http://gateway.invalid', 'p', 'main', 'tenant') extends GatewayClient {
            /** @var list<array{0:string,1:?string,2:array}> */
            public array $seen = [];
            private bool $claimed = false;

            public function callFunction(string $function_name, #[\SensitiveParameter] array $params = []): array
            {
                $this->seen[] = [$function_name, $this->getTenantId(), $params];
                if ($function_name === 'claim_export_job') {
                    if ($this->claimed) {
                        return [];
                    }
                    $this->claimed = true;
                    return [['job_uuid' => 'j6', 'export_scope' => 'tenant', 'format' => 'csv', 'requested_by' => 'u1', 'tenant_id' => 't9']];
                }
                if ($function_name === 'export_page_orders') {
                    return ($params[3] ?? null) === null ? [['id' => 1, 'note' => 'only row']] : [];
                }
                return [];
            }
        };
        $db = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Database::class, 'transport'))->setValue($db, new GatewayTransport($client));
        (new \ReflectionProperty(Database::class, '_instance'))->setValue(null, $db);

        // In a tenant's own database the table needs no tenant column.
        $this->worker(['tenancy_mode' => 'db_per_tenant', 'tenants' => ['orders' => $this->table('export_page_orders', null)]])->runOnce();

        $byFn = [];
        foreach ($client->seen as [$fn, $tenant]) {
            $byFn[$fn][] = $tenant;
        }
        $this->assertSame(['t9'], array_unique($byFn['export_page_orders']));
        $this->assertSame([null], array_unique($byFn['claim_export_job']));
        $this->assertSame([null], $byFn['complete_export_job'] ?? ['missing'], 'completed on the main database');
        $this->assertArrayNotHasKey('fail_export_job', $byFn);
        $this->assertNull($client->getTenantId(), 'routing is reset after the job');
    }

    // ── Generator + guard ────────────────────────────────────────────────────

    public function test_the_worker_files_hold_no_direct_database_access(): void
    {
        foreach (glob(self::TEMPLATES . '/worker/*.template') ?: [] as $file) {
            $this->assertSame([], DirectSqlScanner::scanSource((string) file_get_contents($file)), basename($file));
        }
        $this->assertFileDoesNotExist(self::TEMPLATES . '/worker/CursorStreamer.php.template');
        $this->assertFileDoesNotExist(self::TEMPLATES . '/worker/WorkerDbConnection.php.template');
    }

    public function test_the_generator_writes_the_keyset_worker(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $fixture = sys_get_temp_dir() . '/ssp-data-export-gen-' . bin2hex(random_bytes(4));
        $fw = "$fixture/vendor/progalaxyelabs/stonescriptphp";
        mkdir("$fw/src/Templates", 0777, true);
        exec('cp -r ' . escapeshellarg("$root/cli") . ' ' . escapeshellarg("$fw/cli"));
        exec('cp -r ' . escapeshellarg(self::TEMPLATES) . ' ' . escapeshellarg("$fw/src/Templates/DataExport"));
        copy("$root/stone", "$fw/stone");
        file_put_contents("$fixture/vendor/autoload.php", "<?php\n");

        try {
            exec('cd ' . escapeshellarg($fixture) . ' && php ' . escapeshellarg("$fw/stone") . ' generate data-export --skip-route 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $lib = "$fixture/src/App/Lib/DataExport";
            $this->assertFileExists("$lib/KeysetPager.php");
            $this->assertFileDoesNotExist("$lib/CursorStreamer.php");
            $this->assertFileDoesNotExist("$lib/WorkerDbConnection.php");
            foreach (glob("$lib/*.php") ?: [] as $file) {
                exec('php -l ' . escapeshellarg($file) . ' 2>&1', $lint, $lintCode);
                $this->assertSame(0, $lintCode, basename($file));
                $this->assertSame([], DirectSqlScanner::scanSource((string) file_get_contents($file)), basename($file));
            }
            $config = (string) file_get_contents("$fixture/src/config/data-export.php");
            $this->assertStringNotContainsString('resolve_tenant_database', $config);
            $this->assertStringNotContainsString("'where'", $config);
        } finally {
            exec('rm -rf ' . escapeshellarg($fixture));
        }
    }
}
