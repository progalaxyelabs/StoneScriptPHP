<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\AuditTrail;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Persistence\PublicRaiseLint;
use StoneScriptPHP\Tests\Unit\CliProjectHarness;

/**
 * `php stone generate audit-trail` through the real `stone` binary, plus static checks on the SQL templates
 * (no destructive DDL, plpgsql only, the RAISE lint, the gateway-parser layout of the table declaration).
 */
final class GenerateAuditTrailCommandTest extends TestCase
{
    private const TEMPLATES = __DIR__ . '/../../../src/Templates/AuditTrail';
    private const FUNCTIONS = ['_framework_audit_ensure_partition', '_framework_audit_attach_month', '_framework_audit_pk_columns', '_framework_audit_is_secret', '_framework_audit_blank_row', 'framework_audit_append', 'framework_audit_delete', 'framework_audit_restore', 'framework_audit_query', 'framework_audit_erase_expired'];

    private CliProjectHarness $project;

    protected function setUp(): void
    {
        $this->project = new CliProjectHarness();
    }

    protected function tearDown(): void
    {
        $this->project->cleanup();
    }

    public function test_writes_main_and_tenant_files_when_the_project_has_a_tenant_schema(): void
    {
        $this->project->write('src/postgresql/tenant/postgresql/tables/things.pgsql', "CREATE TABLE things (id INT PRIMARY KEY);\n");
        [$status, $out] = $this->project->stone(['generate', 'audit-trail']);

        $this->assertSame(0, $status, $out);
        foreach (['main', 'tenant'] as $scope) {
            $base = $this->project->dir . "/src/postgresql/$scope/postgresql";
            $this->assertFileEquals(self::TEMPLATES . '/tables/framework_audit_records.pgsql.template', "$base/tables/framework_audit_records.pgsql");
            foreach (self::FUNCTIONS as $fn) {
                $this->assertFileExists("$base/functions/$fn.pgsql");
            }
        }
        $this->assertFileExists($this->project->dir . '/src/postgresql/main/postgresql/functions/framework_audit_is_tenant_owner.pgsql');
        $this->assertFileDoesNotExist($this->project->dir . '/src/postgresql/tenant/postgresql/functions/framework_audit_is_tenant_owner.pgsql', 'the owner check reads the main database');
        foreach (['main', 'tenant'] as $scope) {
            $migrations = glob($this->project->dir . "/src/postgresql/$scope/postgresql/migrations/*_framework_audit_erase_after.pgsql") ?: [];
            $this->assertCount(1, $migrations, "$scope: the one forward-only erase_after migration");
            $this->assertFileEquals(self::TEMPLATES . '/migrations/framework_audit_erase_after.pgsql.template', $migrations[0]);
        }
        $this->assertStringContainsString('gateway:migrate-tenant', $out);

        // a second run (and --update) never writes a second migration
        $this->project->stone(['generate', 'audit-trail', '--update']);
        $this->assertCount(1, glob($this->project->dir . '/src/postgresql/main/postgresql/migrations/*_framework_audit_erase_after.pgsql') ?: []);
    }

    public function test_the_erase_after_migration_is_forward_only_and_idempotent(): void
    {
        $sql = (string) file_get_contents(self::TEMPLATES . '/migrations/framework_audit_erase_after.pgsql.template');
        $this->assertStringContainsString('ADD COLUMN IF NOT EXISTS erase_after', $sql);
        $this->assertStringContainsString('CREATE INDEX IF NOT EXISTS', $sql);
        $this->assertDoesNotMatchRegularExpression('/\b(DROP\s+(TABLE|SCHEMA|DATABASE|COLUMN)|TRUNCATE|ALTER\s+COLUMN|DELETE\s+FROM|UPDATE\s)/i', $sql);
        $this->assertStringContainsString('DROP FUNCTION IF EXISTS framework_audit_delete(', $sql, 'only the superseded 11-argument function is dropped');
    }

    public function test_main_only_without_a_tenant_schema_or_with_no_tenant(): void
    {
        [$status, $out] = $this->project->stone(['generate', 'audit-trail']);
        $this->assertSame(0, $status, $out);
        $this->assertFileExists($this->project->dir . '/src/postgresql/main/postgresql/tables/framework_audit_records.pgsql');
        $this->assertDirectoryDoesNotExist($this->project->dir . '/src/postgresql/tenant');

        $this->project->write('src/postgresql/tenant/postgresql/tables/things.pgsql', "CREATE TABLE things (id INT PRIMARY KEY);\n");
        [$status, $out] = $this->project->stone(['generate', 'audit-trail', '--no-tenant']);
        $this->assertSame(0, $status, $out);
        $this->assertFileDoesNotExist($this->project->dir . '/src/postgresql/tenant/postgresql/tables/framework_audit_records.pgsql');
    }

    public function test_a_second_run_changes_nothing_and_never_overwrites(): void
    {
        $this->project->stone(['generate', 'audit-trail']);
        $fn = $this->project->dir . '/src/postgresql/main/postgresql/functions/framework_audit_delete.pgsql';
        file_put_contents($fn, "-- edited\n");
        [$status, $out] = $this->project->stone(['generate', 'audit-trail']);
        $this->assertSame(0, $status, $out);
        $this->assertStringContainsString('Skipped (already exists)', $out);
        $this->assertSame("-- edited\n", file_get_contents($fn));
    }

    public function test_update_refreshes_framework_functions_but_never_the_table_or_project_edits(): void
    {
        $this->project->stone(['generate', 'audit-trail']);
        $base = $this->project->dir . '/src/postgresql/main/postgresql';
        file_put_contents("$base/functions/framework_audit_delete.pgsql", "-- Framework audit trail: an OLD version\nSELECT 1;\n");
        file_put_contents("$base/functions/framework_audit_query.pgsql", "-- my own edit\nSELECT 2;\n");
        file_put_contents("$base/tables/framework_audit_records.pgsql", "-- Framework audit trail: old table\n");

        [$status, $out] = $this->project->stone(['generate', 'audit-trail', '--update']);
        $this->assertSame(0, $status, $out);
        $this->assertFileEquals(self::TEMPLATES . '/functions/framework_audit_delete.pgsql.template', "$base/functions/framework_audit_delete.pgsql");
        $this->assertSame("-- my own edit\nSELECT 2;\n", file_get_contents("$base/functions/framework_audit_query.pgsql"), 'a project edit is kept');
        $this->assertSame("-- Framework audit trail: old table\n", file_get_contents("$base/tables/framework_audit_records.pgsql"), 'the table is never rewritten');
        $this->assertStringContainsString('Updated: ', $out);
        $this->assertStringContainsString('Kept (edited by the project', $out);
    }

    public function test_every_function_template_carries_the_framework_header(): void
    {
        foreach (glob(self::TEMPLATES . '/{functions,main/functions}/*.template', GLOB_BRACE) ?: [] as $file) {
            if (basename($file) === '_framework_audit_secret_overrides.pgsql.template') {
                continue; // platform-owned on purpose: no framework header, so --update never rewrites it
            }
            $this->assertStringStartsWith('-- Framework audit trail', (string) file_get_contents($file), basename($file) . ' (needed by --update)');
        }
    }

    public function test_the_secret_overrides_file_is_created_once_and_never_refreshed(): void
    {
        $this->project->stone(['generate', 'audit-trail']);
        $file = $this->project->dir . '/src/postgresql/main/postgresql/functions/_framework_audit_secret_overrides.pgsql';
        $this->assertFileExists($file);
        file_put_contents($file, "-- mine\nSELECT 1;\n");
        [$status, $out] = $this->project->stone(['generate', 'audit-trail', '--update']);
        $this->assertSame(0, $status, $out);
        $this->assertSame("-- mine\nSELECT 1;\n", file_get_contents($file), 'the platform override survives --update');
    }

    public function test_refuses_when_the_project_defines_the_table_elsewhere(): void
    {
        $this->project->write('src/postgresql/main/postgresql/tables/mine.pgsql', "CREATE TABLE IF NOT EXISTS public.framework_audit_records (id INT);\n");
        [$status, $out] = $this->project->stone(['generate', 'audit-trail']);
        $this->assertSame(2, $status, $out);
        $this->assertStringContainsString('Refused', $out);
        $this->assertFileDoesNotExist($this->project->dir . '/src/postgresql/main/postgresql/functions/framework_audit_delete.pgsql');
    }

    public function test_unknown_argument_is_an_error(): void
    {
        [$status] = $this->project->stone(['generate', 'audit-trail', '--force']);
        $this->assertSame(1, $status);
    }

    public function test_templates_have_no_destructive_ddl_and_only_plpgsql_functions(): void
    {
        $files = glob(self::TEMPLATES . '/{tables,functions,main/functions}/*.template', GLOB_BRACE) ?: [];
        $this->assertCount(16, $files);
        foreach ($files as $file) {
            $sql = (string) preg_replace('~--[^\n]*~', '', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('/\b(DROP\s+(TABLE|SCHEMA|DATABASE|COLUMN)|TRUNCATE|ALTER\s+COLUMN|DETACH\s+PARTITION)\b/i', $sql, basename($file));
            // the only ALTER TABLE allowed is attaching a new (empty) partition
            preg_match_all("/ALTER\s+TABLE\b[^;']*/i", $sql, $alters);
            foreach ($alters[0] as $alter) {
                $this->assertMatchesRegularExpression('/ATTACH\s+PARTITION/i', $alter, basename($file));
            }
            if (str_contains($file, '/functions/')) {
                $this->assertMatchesRegularExpression('/LANGUAGE\s+plpgsql/i', $sql, basename($file) . ' must be plpgsql (functions deploy before tables)');
                $this->assertSame([], PublicRaiseLint::scan($sql), basename($file) . ' RAISE lint');
            }
        }
    }

    public function test_the_table_declaration_keeps_the_layout_the_gateway_parser_needs(): void
    {
        $sql = (string) preg_replace('~--[^\n]*~', '', (string) file_get_contents(self::TEMPLATES . '/tables/framework_audit_records.pgsql.template'));
        // PRIMARY KEY must be the last element: the gateway reads `) PARTITION BY RANGE (occurred_at` as part of it.
        $this->assertMatchesRegularExpression('/PRIMARY KEY \(id, occurred_at\)\s*\)\s*PARTITION BY RANGE \(occurred_at\);/', $sql);
        $this->assertStringNotContainsString('framework_audit_partitions.', $sql, 'partitions are created by the function, never in the declaration');
    }
}
