<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Tests\Support\DirectSqlScanner;

/**
 * The CLI commands that used to open their own PostgreSQL connection (17.0: the framework has one database API,
 * Database::fn through the gateway):
 *  - `seed rbac` now stages the seed as gateway migrations + a function, and never connects;
 *  - `tenant:*` refuses and names each replacement;
 *  - `generate auth:email-password` scaffolds routes that call only the functions it also scaffolds.
 */
final class OneDatabaseApiCliTest extends TestCase
{
    private CliProjectHarness $project;

    protected function setUp(): void
    {
        $this->project = new CliProjectHarness();
    }

    protected function tearDown(): void
    {
        $this->project->cleanup();
    }

    private function mainTree(string $bucket): string
    {
        return $this->project->dir . '/src/postgresql/main/postgresql/' . $bucket;
    }

    public function test_seed_rbac_stages_files_for_the_gateway_and_never_connects(): void
    {
        // No .env and no database: the old command needed both and would fail here.
        [$status, $out] = $this->project->stone(['seed', 'rbac']);

        $this->assertSame(0, $status, $out);
        $this->assertFileExists($this->mainTree('migrations') . '/005_create_rbac_tables.sql');
        $this->assertFileExists($this->mainTree('migrations') . '/006_seed_rbac.sql');
        $this->assertFileExists($this->mainTree('functions') . '/rbac_create_super_admin.pgsql');
        $this->assertStringContainsString('php stone gateway:migrate-main', $out);
        $this->assertStringNotContainsString('Failed to connect', $out);
    }

    public function test_seed_rbac_never_overwrites_an_existing_file(): void
    {
        $this->project->write('src/postgresql/main/postgresql/migrations/006_seed_rbac.sql', '-- edited by the app');

        [$status, $out] = $this->project->stone(['seed', 'rbac']);

        $this->assertSame(0, $status, $out);
        $this->assertSame('-- edited by the app', file_get_contents($this->mainTree('migrations') . '/006_seed_rbac.sql'));
        $this->assertStringContainsString('Skipped (already exists)', $out);
    }

    public function test_seed_rbac_uses_the_flat_layout_of_a_project_that_already_has_one(): void
    {
        $this->project->write('src/postgresql/functions/existing.pgsql', '-- flat layout project');

        [$status, $out] = $this->project->stone(['seed', 'rbac']);

        $this->assertSame(0, $status, $out);
        $this->assertFileExists($this->project->dir . '/migrations/006_seed_rbac.sql');
        $this->assertFileExists($this->project->dir . '/src/postgresql/functions/rbac_create_super_admin.pgsql');
    }

    /** @return array<string, array{string}> */
    public static function tenantSubcommands(): array
    {
        return array_combine(
            ['create', 'list', 'status', 'migrate', 'seed', 'suspend', 'activate'],
            [['create'], ['list'], ['status'], ['migrate'], ['seed'], ['suspend'], ['activate']]
        );
    }

    #[DataProvider('tenantSubcommands')]
    public function test_tenant_subcommands_refuse_and_name_the_replacement(string $sub): void
    {
        [$status, $out] = $this->project->stone(['tenant', $sub, 'acme']);

        $this->assertSame(2, $status, $out);
        $this->assertStringContainsString("tenant:$sub was removed in StoneScriptPHP 17.0", $out);
        $this->assertStringContainsString('Nothing was changed', $out);
        $this->assertStringNotContainsString('Database configuration not found', $out, 'refused before any database work');

        // the documented colon form reaches the same refusal
        [$status, $out] = $this->project->stone(["tenant:$sub", 'acme']);
        $this->assertSame(2, $status, $out);
        $this->assertStringContainsString("tenant:$sub was removed in StoneScriptPHP 17.0", $out);
    }

    public function test_create_admin_validates_before_touching_anything(): void
    {
        [$status, $out] = $this->project->stone(['create:admin', '--email=not-an-email', '--name=A', '--password=longenough']);

        $this->assertSame(1, $status, $out);
        $this->assertStringContainsString('Valid email is required', $out);
    }

    public function test_create_admin_goes_through_database_fn_not_its_own_connection(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/cli/create-admin.php');
        $this->assertStringContainsString("Database::fn('rbac_create_super_admin'", $src);
        $this->assertSame([], DirectSqlScanner::scanSource($src));
    }

    public function test_generate_email_password_scaffolds_routes_that_call_only_scaffolded_functions(): void
    {
        [$status, $out] = $this->project->stone(['generate', 'auth:email-password']);
        $this->assertSame(0, $status, $out);

        $functions = array_map(
            static fn (string $f): string => basename($f, '.pgsql'),
            glob($this->mainTree('functions') . '/auth_ep_*.pgsql') ?: []
        );
        sort($functions);
        $this->assertSame([
            'auth_ep_find_login',
            'auth_ep_register',
            'auth_ep_reset_password',
            'auth_ep_save_password_reset_token',
            'auth_ep_save_verification_token',
            'auth_ep_verify_email',
        ], $functions);

        $routes = glob($this->project->dir . '/src/App/Routes/Auth/*.php') ?: [];
        $this->assertCount(6, $routes);
        $called = [];
        foreach ($routes as $route) {
            $src = (string) file_get_contents($route);
            $this->assertSame([], DirectSqlScanner::scanSource($src), basename($route) . ' must not reach the database directly');
            $this->assertStringNotContainsString('tenant_db(', $src);
            $this->assertStringNotContainsString('db_connection(', $src);
            preg_match_all("/Database::fn\\('([a-z_]+)'/", $src, $m);
            $called = array_merge($called, $m[1]);
            $lint = shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($route) . ' 2>&1');
            $this->assertStringContainsString('No syntax errors', (string) $lint);
        }
        $called = array_values(array_unique($called));
        sort($called);
        $this->assertSame($functions, $called, 'every scaffolded function is used, and every call has a scaffolded function');
    }

    public function test_the_reset_token_is_echoed_only_in_development(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Templates/Auth/email-password/PasswordResetRoute.php.template');
        $this->assertMatchesRegularExpression("/getenv\\('APP_ENV'\\) === 'development' \\? \\[\\s*'reset_token'/", $src);
    }
}
