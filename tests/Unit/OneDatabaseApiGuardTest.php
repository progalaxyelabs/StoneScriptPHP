<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Tests\Support\DirectSqlScanner;

/**
 * The framework has ONE database API: Database::fn('<postgres_function>', [params]), dispatched by the
 * transports in src/Db/ (gateway, pgandroid). No other class may open a PostgreSQL connection, execute SQL on
 * one, or build SQL text in PHP. This test fails the build if such a side door appears anywhere else.
 *
 * One named exception, a deploy-time CLI that is never reachable from a request and does not live under src/:
 *  - `php stone validate schema-contract` (cli/validate-schema-contract.php): a developer deploy gate that reads
 *    only the system catalog of a database named with explicit credentials.
 * The exception must still contain direct access (so the list cannot rot) and nothing else may. src/ has none:
 * even the generated data-export worker pages through Database::fn().
 */
final class OneDatabaseApiGuardTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** The transport layer: the only place allowed to talk to PostgreSQL. */
    private const TRANSPORT_LAYER = ['Db/GatewayTransport.php', 'Db/PgandroidTransport.php'];

    private const SRC_EXCEPTIONS = [];

    private const CLI_EXCEPTIONS = [
        'validate-schema-contract.php',
    ];

    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->tmp);
        }
        parent::tearDown();
    }

    /**
     * The guard itself, shared by the real-tree tests and the planted-side-door test.
     *
     * @param list<string> $exceptions
     */
    private static function assertNoSideDoors(string $root, array $exceptions, bool $checkSqlText): void
    {
        $findings = DirectSqlScanner::scanTree($root, array_merge(self::TRANSPORT_LAYER, $exceptions), $checkSqlText);
        $report = '';
        foreach ($findings as $file => $lines) {
            $report .= "\n  $file\n    " . implode("\n    ", $lines);
        }
        self::assertSame(
            [],
            $findings,
            "Direct database access outside the transport layer (src/Db/). The framework has one database API, "
            . "Database::fn(): move the SQL into a PostgreSQL function and call it through Database::fn().$report"
        );
    }

    public function test_src_has_no_direct_database_access_outside_the_transport_layer(): void
    {
        self::assertNoSideDoors(self::ROOT . '/src', self::SRC_EXCEPTIONS, true);
    }

    public function test_cli_never_opens_its_own_database_connection(): void
    {
        // Generators write SQL files, so SQL text is allowed in cli/; connecting and executing are not.
        self::assertNoSideDoors(self::ROOT . '/cli', self::CLI_EXCEPTIONS, false);
        $this->assertSame([], DirectSqlScanner::scanSource((string) file_get_contents(self::ROOT . '/stone'), false));
    }

    public function test_each_named_exception_still_needs_to_be_one(): void
    {
        foreach (self::SRC_EXCEPTIONS as $rel) {
            $this->assertNotSame([], DirectSqlScanner::scanSource((string) file_get_contents(self::ROOT . '/src/' . $rel)), "src/$rel no longer needs its exception: remove it from the list");
        }
        foreach (self::CLI_EXCEPTIONS as $rel) {
            $this->assertNotSame([], DirectSqlScanner::scanSource((string) file_get_contents(self::ROOT . '/cli/' . $rel), false), "cli/$rel no longer needs its exception: remove it from the list");
        }
    }

    public function test_the_transport_layer_is_where_the_database_calls_live(): void
    {
        // Sanity check that the exclusion is not hiding the whole tree: the transports exist and are the only
        // DbTransport implementations.
        $transports = array_map('basename', glob(self::ROOT . '/src/Db/*Transport.php') ?: []);
        sort($transports);
        $this->assertSame(['DbTransport.php', 'GatewayTransport.php', 'PgandroidTransport.php'], $transports);
    }

    public function test_removed_side_doors_stay_removed(): void
    {
        foreach ([
            'StoneScriptPHP\\Db\\DirectTransport',
            'StoneScriptPHP\\Database\\DbConnectionPool',
            'StoneScriptPHP\\Tenancy\\TenantQueryBuilder',
            'StoneScriptPHP\\Tenancy\\TenantConnectionManager',
            'StoneScriptPHP\\Migrations',
        ] as $class) {
            $this->assertFalse(class_exists($class), "$class was removed in 17.0");
        }
        foreach (['tenant_db', 'db_connection', 'db_set_config', 'db_pool_stats'] as $fn) {
            $this->assertFalse(function_exists($fn), "$fn() was removed in 17.0");
        }
    }

    /**
     * Proves the guard catches each shape of side door: planted into a copy-shaped tree, the very same
     * assertion the real-tree test uses must fail and name every planted file.
     */
    public function test_the_guard_fails_on_a_planted_side_door(): void
    {
        $this->tmp = sys_get_temp_dir() . '/one-db-api-guard-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/Db', 0777, true);
        mkdir($this->tmp . '/Tenancy', 0777, true);
        mkdir($this->tmp . '/Templates/Auth', 0777, true);

        $planted = [
            'Tenancy/RawPdo.php' => '<?php function a() { $pdo = new \PDO("x"); return $pdo; }',
            'Tenancy/PreparedQuery.php' => '<?php function b($db, $t) { $s = $db->prepare("SELECT * FROM orders WHERE tenant_id = ?"); $s->execute([$t]); }',
            'Tenancy/PgCall.php' => '<?php function c($c) { return pg_query_params($c, "x", []); }',
            'Tenancy/BuiltSql.php' => '<?php function d(string $id) { return "DELETE FROM users WHERE id = " . $id; }',
            'Tenancy/Heredoc.php' => "<?php function e() { return <<<SQL\nUPDATE accounts SET balance = 0\nSQL;\n}",
            'Tenancy/TypeHint.php' => '<?php function f(\PDO $db) {}',
            'Templates/Auth/Route.php.template' => '<?php $db = new PDO("pgsql:host=x");',
            'Tenancy/LowerCase.php' => '<?php function i($t) { return "select * from orders where tenant_id = " . $t; }',
            'Tenancy/Concatenated.php' => '<?php function j($t) { $q = "SELECT id, name " . "FROM orders"; return $q; }',
            'Tenancy/LongSelect.php' => '<?php function k() { return "SELECT ' . str_repeat('col, ', 80) . 'id FROM orders"; }',
            'Tenancy/DynamicPg.php' => '<?php function l($c) { return call_user_func("pg_query", $c, "x"); }',
            'Tenancy/ShellPsql.php' => '<?php function m() { return shell_exec("psql -d app -c x"); }',
            'Db/RawQuery.php' => '<?php function n($c) { return pg_query($c, "x"); }',
            // starts with an exempt file's name, but is a different file
            'Db/GatewayTransport.php.template' => '<?php function p($c) { return pg_query($c, "x"); }',
        ];
        foreach ($planted as $rel => $code) {
            file_put_contents($this->tmp . '/' . $rel, $code);
        }

        // Things that are NOT side doors must stay clean: the one API, comments, the transport layer.
        file_put_contents($this->tmp . '/Tenancy/Clean.php', '<?php /* SELECT * FROM t; new PDO() */ function g($t) { return \StoneScriptPHP\Database::fn("orders_list", [$t]); }');
        // Only the named transport files are exempt, not anything else placed under Db/.
        file_put_contents($this->tmp . '/Db/GatewayTransport.php', '<?php function h($c) { return pg_query($c, "SELECT 1 FROM x"); }');
        // An English sentence and a SQL keyword alone are not SQL.
        file_put_contents($this->tmp . '/Tenancy/Prose.php', '<?php function o() { return "Please select a plan from the list. Update your settings."; }');

        try {
            self::assertNoSideDoors($this->tmp, [], true);
            $this->fail('The guard did not fail on planted side doors');
        } catch (AssertionFailedError $e) {
            if (str_contains($e->getMessage(), 'did not fail')) {
                throw $e;
            }
            foreach (array_keys($planted) as $rel) {
                $this->assertStringContainsString($rel, $e->getMessage(), "planted side door $rel was not reported");
            }
            $this->assertStringNotContainsString('Clean.php', $e->getMessage());
            $this->assertStringNotContainsString("Db/GatewayTransport.php\n", $e->getMessage());
            $this->assertStringNotContainsString('Prose.php', $e->getMessage());
        }
    }
}
