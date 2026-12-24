<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\FileDownloadResponse;
use StoneScriptPHP\Http\ResponseEmitter;
use StoneScriptPHP\Tenancy\Export\TenantExportArchive;
use StoneScriptPHP\Tenancy\Export\TenantExportRoute;
use StoneScriptPHP\Tenancy\Export\TenantTableReader;
use StoneScriptPHP\Tests\Unit\CliProjectHarness;

/** "Download my data": the reader, the archive, the route's gates and the generator. SQL: tests/sql/run-tenant-export-sql.sh */
final class TenantExportTest extends TestCase
{
    private const TENANT = '11111111-1111-4111-8111-111111111111';
    private const OWNER = '22222222-2222-4222-8222-222222222222';

    /** @var list<array{0:string,1:array<int,mixed>}> */
    private array $calls = [];

    protected function tearDown(): void
    {
        AuthContext::clear();
    }

    private function signIn(): void
    {
        AuthContext::setUser(AuthenticatedUser::fromPayload(['identity_id' => self::OWNER, 'tenant_id' => self::TENANT]));
    }

    /** A fake database: two tables, `items` with 1001 rows so that it takes two pages. */
    private function database(array $start = ['o_export_id' => 7, 'o_retry_after' => 0], ?string $failOn = null, array $foreign = []): \Closure
    {
        return function (string $fn, array $args) use ($start, $failOn, $foreign): array {
            $this->calls[] = [$fn, $args];
            if ($fn === $failOn) {
                throw new \RuntimeException('database gone');
            }
            return match ($fn) {
                'framework_export_foreign_data' => $foreign,
                'framework_export_start' => [$start],
                'framework_export_finish' => [],
                'framework_export_tables' => [
                    ['o_table' => 'framework_audit_records', 'o_columns' => '[{"name":"id","type":"int8","scale":null}]'],
                    ['o_table' => 'items', 'o_columns' => [
                        ['name' => 'id', 'type' => 'int4', 'scale' => null],
                        ['name' => 'item_name', 'type' => 'text', 'scale' => null],
                        ['name' => 'balance', 'type' => 'numeric', 'scale' => 2],
                        ['name' => 'password_hash', 'type' => 'text', 'scale' => null],
                        ['name' => 'footprint', 'type' => 'text', 'scale' => null],
                        ['name' => 'api_key', 'type' => 'text', 'scale' => null],
                    ]],
                    ['o_table' => 'search_cache', 'o_columns' => '[{"name":"id","type":"int4","scale":null}]'],
                ],
                'framework_export_rows' => $this->page($args[1], $args[2]),
                default => throw new \LogicException($fn),
            };
        };
    }

    private function page(?string $after, int $limit): array
    {
        $from = $after === null ? 0 : (int) json_decode($after, true)['id'];
        $rows = [];
        for ($id = $from + 1; $id <= min($from + $limit, 1001); $id++) {
            $rows[] = [
                'o_row' => json_encode(['id' => (string) $id, 'item_name' => $id === 1 ? '=HYPERLINK("x")' : "Item $id", 'balance' => '-5.50', 'password_hash' => 'secret', 'footprint' => 'f', 'api_key' => 'k']),
                'o_key' => json_encode(['id' => $id]),
            ];
        }
        return $rows;
    }

    private function route(\Closure $db, bool $owner = true, ?string $routed = self::TENANT): TenantExportRoute
    {
        return new class ($db, $owner, $routed) extends TenantExportRoute {
            public function __construct(\Closure $db, private readonly bool $owner, private readonly ?string $routed)
            {
                parent::__construct($db);
            }

            protected function routedTenant(string $tenantId): ?string
            {
                return $this->routed;
            }

            protected function isOwner(string $identityId, string $tenantId): bool
            {
                return $this->owner;
            }

            protected function excludedTables(): array
            {
                return ['search_cache'];
            }

            protected function extraFiles(TenantExportArchive $archive): void
            {
                $archive->csv('summary.csv', [['key' => 'n', 'label' => 'Items']], [['n' => 1001]]);
            }

            protected function audit(int $exportId): void
            {
            }
        };
    }

    /** @return array<string,string> */
    private static function unzip(string $path): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        return $files;
    }

    public function test_owner_gets_every_table_without_secrets_and_a_manifest(): void
    {
        $this->signIn();
        $response = $this->route($this->database())->process();

        self::assertInstanceOf(FileDownloadResponse::class, $response);
        $files = self::unzip($response->path);
        self::assertSame(['all-data/items.csv', 'summary.csv', 'manifest.json'], array_keys($files));

        $lines = explode("\r\n", rtrim($files['all-data/items.csv']));
        self::assertSame("\xEF\xBB\xBFID,Item name,Balance,Footprint", $lines[0]);
        self::assertCount(1002, $lines, 'one header and 1001 rows across two pages');
        self::assertSame('1,"\'=HYPERLINK(""x"")",-5.50,f', $lines[1], 'formula guarded, negative number left a number');
        self::assertStringStartsWith('1001,', $lines[1001]);

        $manifest = json_decode($files['manifest.json'], true);
        self::assertSame(self::TENANT, $manifest['tenant_id']);
        self::assertNotEmpty($manifest['exported_at']);
        self::assertSame([['file' => 'all-data/items.csv', 'rows' => 1001], ['file' => 'summary.csv', 'rows' => 1]], $manifest['files']);

        $finish = end($this->calls);
        self::assertSame('framework_export_finish', $finish[0]);
        self::assertSame([7, 'completed', 2, 1002], array_slice($finish[1], 0, 4));
        unlink($response->path);
    }

    public function test_non_owner_is_refused_before_the_database_is_read(): void
    {
        $this->signIn();
        $response = $this->route($this->database(), owner: false)->process();

        self::assertSame(403, $response->httpStatusCode);
        self::assertSame([], $this->calls);
    }

    public function test_another_tenants_database_is_never_read(): void
    {
        $this->signIn();
        $other = '33333333-3333-4333-8333-333333333333';

        // the URL names another tenant (store_access routes there)
        $route = $this->route($this->database(), routed: $other);
        $route->tenantId = $other;
        self::assertSame(403, $route->process()->httpStatusCode);
        // the database calls go elsewhere, or to no tenant database at all
        self::assertSame(403, $this->route($this->database(), routed: $other)->process()->httpStatusCode);
        self::assertSame(403, $this->route($this->database(), routed: null)->process()->httpStatusCode);
        self::assertSame([], $this->calls);
    }

    public function test_credential_stores_and_secret_columns_are_left_out_and_listed(): void
    {
        $column = static fn (string $n): array => ['name' => $n, 'type' => 'text', 'scale' => null];
        $reader = new TenantTableReader(static fn (): array => [
            ['o_table' => 'api_keys', 'o_columns' => [$column('id')]],
            ['o_table' => 'auth_refresh_tokens', 'o_columns' => [$column('id')]],
            ['o_table' => 'webhook_subscriptions', 'o_columns' => array_map($column, [
                'id', 'access_key', 'signing_key', 'credentials', 'pin', 'reset_token', 'token_number', 'pin_code', 'notes',
            ])],
        ]);
        $tables = $reader->tables([], ['webhook_subscriptions.notes']);

        self::assertSame(['webhook_subscriptions'], array_column($tables, 'table'));
        self::assertSame(['id', 'token_number', 'pin_code'], array_column($tables[0]['columns'], 'key'));
        self::assertSame(['api_keys', 'auth_refresh_tokens'], $reader->leftOut()['tables']);
        self::assertContains('webhook_subscriptions.notes', $reader->leftOut()['columns']);
    }

    public function test_discard_after_finish_removes_the_zip(): void
    {
        $archive = new TenantExportArchive();
        $archive->file('a.txt', 'x');
        $path = $archive->finish([]);
        $archive->discard();
        self::assertFileDoesNotExist($path);
    }

    public function test_signed_out_is_refused(): void
    {
        self::assertSame(401, $this->route($this->database())->process()->httpStatusCode);
    }

    public function test_over_the_limit_answers_429_with_the_wait(): void
    {
        $this->signIn();
        $response = $this->route($this->database(['o_export_id' => null, 'o_retry_after' => 130]))->process();

        self::assertSame(429, $response->httpStatusCode);
        self::assertStringContainsString('3 minute', $response->message);
        self::assertSame(['framework_export_foreign_data', 'framework_export_start'], array_column($this->calls, 0));
    }

    public function test_a_shared_database_is_refused_even_when_routing_says_it_is_the_tenants(): void
    {
        $this->signIn();
        // route() overrides routedTenant() to answer the signed-in tenant, as a single-database install would
        $response = $this->route($this->database(foreign: [['o_table' => 'items']]))->process();

        self::assertSame(403, $response->httpStatusCode);
        self::assertSame(['framework_export_foreign_data'], array_column($this->calls, 0));
    }

    public function test_nothing_is_read_when_the_shared_database_check_cannot_run(): void
    {
        $this->signIn();
        $response = $this->route($this->database(failOn: 'framework_export_foreign_data'))->process();

        self::assertSame(500, $response->httpStatusCode);
        self::assertSame(['framework_export_foreign_data'], array_column($this->calls, 0));
    }

    public function test_encrypted_and_token_columns_are_secrets(): void
    {
        $secrets = [
            'rzp_webhook_enc', 'google_refresh_enc', 'access_token_encrypted', 'refresh_token_encrypted',
            'device_token_plain', 'token_sha256', 'container_ciphertext', 'totp_pending_enc', 'otp_code', 'passcode',
            'accessToken', 'session_token_id',
        ];
        $data = ['token_number', 'pin_code', 'encoding', 'shipping_note', 'account_key_number'];
        $reader = new TenantTableReader(static fn (): array => [['o_table' => 't', 'o_columns' => array_map(
            static fn (string $n): array => ['name' => $n, 'type' => 'text'],
            [...$secrets, ...$data],
        )]]);

        self::assertSame($data, array_column($reader->tables()[0]['columns'], 'key'));
    }

    public function test_numbers_of_any_precision_are_written_exactly(): void
    {
        $values = ['n' => '-5.5', 'long' => '-12345678901234567890.000123', 'tiny' => '-1e-07', 'count' => '-3', 'nan' => 'NaN', 'note' => '-cmd'];
        $types = ['n' => 'numeric', 'long' => 'numeric', 'tiny' => 'float8', 'count' => 'int8', 'nan' => 'numeric', 'note' => 'text'];
        $reader = new TenantTableReader(static fn (string $fn): array => $fn === 'framework_export_tables'
            ? [['o_table' => 't', 'o_columns' => array_map(static fn (string $n, string $t): array => ['name' => $n, 'type' => $t], array_keys($types), $types)]]
            : [['o_row' => json_encode($values), 'o_key' => '{"id":"1"}']]);
        $table = $reader->tables()[0];
        $archive = new TenantExportArchive();
        $archive->csv('t.csv', $table['columns'], $reader->rows('t', $table['columns']));
        $path = $archive->finish([]);

        self::assertSame("-5.5,-12345678901234567890.000123,-1e-07,-3,NaN,'-cmd", explode("\r\n", self::unzip($path)['t.csv'])[1]);
        unlink($path);
    }

    public function test_a_failure_is_recorded_and_leaves_no_temporary_file(): void
    {
        $this->signIn();
        $before = glob(sys_get_temp_dir() . '/ssp_export_*');
        $response = $this->route($this->database(failOn: 'framework_export_rows'))->process();

        self::assertSame(500, $response->httpStatusCode);
        self::assertSame([7, 'failed', 0, 0, 0], end($this->calls)[1]);
        self::assertSame($before, glob(sys_get_temp_dir() . '/ssp_export_*'));
    }

    public function test_the_response_is_a_download(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 't');
        file_put_contents($path, 'PK12345');
        $rendered = ResponseEmitter::render(new FileDownloadResponse($path, "my data\r\n.zip", 'application/zip'), 'GET');

        self::assertSame(200, $rendered['status']);
        self::assertSame('application/zip', $rendered['headers']['Content-Type']);
        self::assertSame('7', $rendered['headers']['Content-Length']);
        self::assertSame('attachment; filename="my-data-.zip"', $rendered['headers']['Content-Disposition']);
        self::assertSame('', $rendered['body']);

        ob_start();
        ob_start();
        ResponseEmitter::emit(new FileDownloadResponse($path, 'a.zip'), 'GET');
        ob_end_clean();
        self::assertSame('PK12345', ob_get_clean());
        self::assertFileDoesNotExist($path);
    }

    public function test_two_files_cannot_share_a_name(): void
    {
        $archive = new TenantExportArchive();
        $archive->file('a.pdf', 'x');
        try {
            $this->expectException(\InvalidArgumentException::class);
            $archive->file('a.pdf', 'y');
        } finally {
            $archive->discard();
        }
    }

    public function test_labels(): void
    {
        self::assertSame('Customer ID', TenantTableReader::label('customer_id'));
        self::assertSame('GSTIN', TenantTableReader::label('gstin'));
    }

    public function test_generator_writes_into_the_tenant_schema_and_keeps_existing_files(): void
    {
        $project = new CliProjectHarness();
        try {
            $project->write('src/postgresql/tenant/postgresql/tables/things.pgsql', "CREATE TABLE things (id INT PRIMARY KEY);\n");
            [$status, $out] = $project->stone(['generate', 'tenant-export']);
            self::assertSame(0, $status, $out);
            $base = $project->dir . '/src/postgresql/tenant/postgresql';
            self::assertFileExists("$base/tables/framework_data_exports.pgsql");
            foreach (['start', 'finish', 'tables', 'rows', 'foreign_data'] as $name) {
                self::assertFileExists("$base/functions/framework_export_$name.pgsql");
            }

            file_put_contents("$base/functions/framework_export_rows.pgsql", "-- Framework data download: old\n");
            [, $out] = $project->stone(['generate', 'tenant-export']);
            self::assertStringContainsString('Skipped', $out);
            self::assertSame("-- Framework data download: old\n", file_get_contents("$base/functions/framework_export_rows.pgsql"));
            $project->stone(['generate', 'tenant-export', '--update']);
            self::assertStringContainsString('CREATE OR REPLACE FUNCTION', (string) file_get_contents("$base/functions/framework_export_rows.pgsql"));
        } finally {
            $project->cleanup();
        }
    }
}
