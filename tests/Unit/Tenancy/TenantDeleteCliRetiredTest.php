<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Tests\Unit\CliProjectHarness;

/**
 * `php stone tenant:delete` called methods that no longer exist and would have skipped the dump, the archive and the
 * journal. It must refuse before any database is contacted (no config file exists in this throwaway project, so any
 * attempt to connect would print a different error and exit 1).
 */
final class TenantDeleteCliRetiredTest extends TestCase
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

    public function test_tenant_delete_refuses_names_the_replacement_and_touches_nothing(): void
    {
        [$status, $out] = $this->project->stone(['tenant', 'delete', 'acme', '--drop-db']);

        $this->assertSame(2, $status, $out);
        $this->assertStringContainsString('retired', $out);
        $this->assertStringContainsString('TenantDeprovisioningSequence', $out);
        $this->assertStringContainsString('Nothing was changed', $out);
        $this->assertStringNotContainsString('Database configuration not found', $out, 'refused before any database work');
    }

    public function test_the_help_text_no_longer_offers_drop_db(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/cli/tenant.php');
        $this->assertStringNotContainsString('[--drop-db]', $src);
    }

    public function test_the_cli_source_no_longer_calls_the_removed_provisioner_methods(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/cli/tenant.php');
        $this->assertStringNotContainsString('->deleteTenant(', $src);
        $this->assertStringNotContainsString('->dropDatabase(', $src);
    }
}
