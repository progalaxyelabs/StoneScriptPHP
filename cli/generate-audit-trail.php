<?php

/**
 * Audit-trail Generator
 *
 * Scaffolds the framework audit trail (framework_audit_records + its functions) into the CONSUMING platform's own repo,
 * for the main database AND (when the project has a tenant schema) every tenant database, so each database audits its
 * own records. See src/AuditTrail/AuditTrail.php for the PHP API.
 *
 *   main database    tables/framework_audit_records.pgsql, the framework_audit_* functions and
 *                    framework_audit_is_tenant_owner (the default owner check behind audit reads)
 *   tenant database  tables/framework_audit_records.pgsql and the framework_audit_* functions
 *
 * The gateway creates the table from its declaration (functions first, then tables) and the monthly partitions are
 * created on demand by the first write of each month. One forward-only migration (16.2, `erase_after`) is written to
 * each database's migrations folder: it adds the column to a table an earlier version created. Existing tenants get it with
 * `php stone gateway:migrate-tenant --database-id=<uuid>`.
 *
 * Never overwrites a file, except with --update: then the framework-owned FUNCTION files (those still starting with the
 * framework header) are refreshed from this framework version, so SQL fixes in a framework release reach the platform
 * (commit, then migrate). The table declaration is never rewritten. A framework_audit_records table defined anywhere
 * else in the project is refused (exit 2).
 *
 * Usage:
 *   php stone generate audit-trail [--no-tenant] [--update]
 */

if (!defined('ROOT_PATH')) {
    $cliDir = __DIR__;
    $frameworkDir = dirname($cliDir);
    $potentialApiDir = dirname(dirname(dirname($frameworkDir)));

    if (basename($potentialApiDir) === 'api' && file_exists($potentialApiDir . DIRECTORY_SEPARATOR . 'composer.json')) {
        define('ROOT_PATH', $potentialApiDir . DIRECTORY_SEPARATOR);
    } else {
        define('ROOT_PATH', dirname($frameworkDir) . DIRECTORY_SEPARATOR);
    }
}
if (!defined('SRC_PATH')) define('SRC_PATH', ROOT_PATH . 'src' . DIRECTORY_SEPARATOR);

$argv = $_SERVER['argv'] ?? $argv;
$args = array_slice($argv, 1);

if (in_array('--help', $args, true) || in_array('-h', $args, true) || in_array('help', $args, true)) {
    echo "Audit-trail Generator\n";
    echo "=====================\n\n";
    echo "Scaffolds framework_audit_records (create / retrieve / update / delete audit trail, kept forever,\n";
    echo "monthly partitions) and its functions into the main database and, when the project has a tenant\n";
    echo "schema (src/postgresql/tenant), into the tenant database.\n\n";
    echo "Usage: php stone generate audit-trail [--no-tenant] [--update]\n\n";
    echo "  --no-tenant   main database only, even if the project has a tenant schema\n";
    echo "  --update      refresh the framework-owned function files from this framework version\n";
    echo "                (after composer update; the table declaration is never rewritten)\n\n";
    echo "Without --update an existing file is never overwritten.\n";
    exit(0);
}

$unknown = array_values(array_filter($args, static fn (string $a): bool => !in_array($a, ['--no-tenant', '--update'], true)));
$update = in_array('--update', $args, true);
if ($unknown !== []) {
    fwrite(STDERR, "Error: unknown argument '" . $unknown[0] . "'. Run 'php stone generate audit-trail --help'.\n");
    exit(1);
}

$templatesPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Templates' . DIRECTORY_SEPARATOR . 'AuditTrail' . DIRECTORY_SEPARATOR;
if (!is_dir($templatesPath)) {
    fwrite(STDERR, "Error: audit-trail templates not found at $templatesPath\n");
    fwrite(STDERR, "Your progalaxyelabs/stonescriptphp version may be too old (needs 16.1+). Run: composer update progalaxyelabs/stonescriptphp\n");
    exit(1);
}

require_once __DIR__ . '/helpers/schema-layout.php';
if (sspUseNestedMainLayout(SRC_PATH)) {
    $nestedMain = SRC_PATH . 'postgresql' . DIRECTORY_SEPARATOR . 'main' . DIRECTORY_SEPARATOR . 'postgresql' . DIRECTORY_SEPARATOR;
    $targets = ['main' => [$nestedMain . 'tables', $nestedMain . 'functions']];
} else {
    $targets = ['main' => [SRC_PATH . 'postgresql' . DIRECTORY_SEPARATOR . 'tables', SRC_PATH . 'postgresql' . DIRECTORY_SEPARATOR . 'functions']];
}
$tenantRoot = SRC_PATH . 'postgresql' . DIRECTORY_SEPARATOR . 'tenant';
$withTenant = !in_array('--no-tenant', $args, true) && is_dir($tenantRoot);
if ($withTenant) {
    $tenantBase = $tenantRoot . DIRECTORY_SEPARATOR . 'postgresql' . DIRECTORY_SEPARATOR;
    $targets['tenant'] = [$tenantBase . 'tables', $tenantBase . 'functions'];
}

function auditTrailRel(string $path): string
{
    $root = rtrim(ROOT_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
}

/** Files under $dir (any depth) that define framework_audit_records, other than our own generated file. */
function auditTrailForeignDefinitions(string $dir, string $ours): array
{
    $hits = [];
    if (!is_dir($dir)) {
        return $hits;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || !preg_match('/\.(pgsql|sql|pssql)$/i', $f->getFilename()) || $f->getPathname() === $ours) {
            continue;
        }
        $sql = preg_replace(['~/\*.*?\*/~s', '~--[^\n]*~'], '', (string) file_get_contents($f->getPathname())) ?? '';
        if (preg_match('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:"?\w+"?\s*\.\s*)?"?framework_audit_records"?\b/i', $sql) === 1) {
            $hits[] = $f->getPathname();
        }
    }
    return $hits;
}

function auditTrailCopy(string $src, string $dst, bool $refresh = false): void
{
    if (file_exists($dst)) {
        $current = (string) file_get_contents($dst);
        if (!$refresh) {
            echo '  Skipped (already exists): ' . auditTrailRel($dst) . "\n";
            return;
        }
        if ($current === (string) file_get_contents($src)) {
            echo '  Up to date: ' . auditTrailRel($dst) . "\n";
            return;
        }
        if (!str_starts_with($current, '-- Framework audit trail')) {
            echo '  Kept (edited by the project, no framework header): ' . auditTrailRel($dst) . "\n";
            return;
        }
        if (!copy($src, $dst)) {
            fwrite(STDERR, 'Error: could not write ' . auditTrailRel($dst) . "\n");
            exit(1);
        }
        echo '  Updated: ' . auditTrailRel($dst) . "\n";
        return;
    }
    if (!is_dir(dirname($dst)) && !mkdir(dirname($dst), 0755, true)) {
        fwrite(STDERR, 'Error: failed to create directory ' . dirname($dst) . "\n");
        exit(1);
    }
    if (!copy($src, $dst)) {
        fwrite(STDERR, 'Error: could not write ' . auditTrailRel($dst) . "\n");
        exit(1);
    }
    echo '  Created: ' . auditTrailRel($dst) . "\n";
}

/**
 * 16.2: the one forward-only migration (erase_after column on a table made by an earlier version). Written once
 * per database, named `<timestamp>_framework_audit_erase_after.pgsql`; an existing one (any timestamp) is kept.
 */
function auditTrailMigration(string $src, string $dir): void
{
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
        if (preg_match('/(^|_)framework_audit_erase_after\.(pgsql|sql)$/i', $entry) === 1) {
            echo '  Skipped (already exists): ' . auditTrailRel($dir . DIRECTORY_SEPARATOR . $entry) . "\n";
            return;
        }
    }
    auditTrailCopy($src, $dir . DIRECTORY_SEPARATOR . gmdate('Ymd_His') . '_framework_audit_erase_after.pgsql');
}

$functions = ['_framework_audit_ensure_partition', '_framework_audit_attach_month', '_framework_audit_pk_columns', '_framework_audit_is_secret', '_framework_audit_blank_row', '_framework_audit_append', '_framework_audit_delete', '_framework_audit_erase_expired', 'framework_audit_append', 'framework_audit_delete', 'framework_audit_restore', 'framework_audit_query', 'framework_audit_erase_expired'];
$refused = 0;
echo "Generating the framework audit trail...\n";
foreach ($targets as $scope => [$tables, $fns]) {
    echo "\n" . ucfirst($scope) . " database\n";
    $ours = $tables . DIRECTORY_SEPARATOR . 'framework_audit_records.pgsql';
    $foreign = auditTrailForeignDefinitions(dirname($tables), $ours);
    if ($foreign !== []) {
        echo '  Refused: framework_audit_records is already defined in ' . implode(', ', array_map('auditTrailRel', $foreign)) . "; nothing written for this database\n";
        $refused++;
        continue;
    }
    auditTrailCopy($templatesPath . 'tables/framework_audit_records.pgsql.template', $ours);
    // Platform-owned: where this platform adds / exempts secret columns. Created once, never refreshed.
    auditTrailCopy($templatesPath . 'functions/_framework_audit_secret_overrides.pgsql.template', $fns . DIRECTORY_SEPARATOR . '_framework_audit_secret_overrides.pgsql');
    foreach ($functions as $fn) {
        auditTrailCopy($templatesPath . "functions/{$fn}.pgsql.template", $fns . DIRECTORY_SEPARATOR . $fn . '.pgsql', $update);
    }
    auditTrailMigration($templatesPath . 'migrations/framework_audit_erase_after.pgsql.template', dirname($fns) . DIRECTORY_SEPARATOR . 'migrations');
    if ($scope === 'main') {
        auditTrailCopy($templatesPath . 'main/functions/framework_audit_is_tenant_owner.pgsql.template', $fns . DIRECTORY_SEPARATOR . 'framework_audit_is_tenant_owner.pgsql', $update);
    }
}
if (!$withTenant && !in_array('--no-tenant', $args, true)) {
    echo "\n(no src/postgresql/tenant in this project: main database only)\n";
}

echo "\nNext steps:\n";
echo "  1. php stone gateway:migrate-main\n";
if ($withTenant) {
    echo "  2. every existing tenant database: php stone gateway:migrate-tenant --database-id=<uuid>\n";
    echo "     (new tenants get it at provisioning)\n";
}
echo "  3. Delete through \\StoneScriptPHP\\AuditTrail\\AuditTrail::current()->delete(...), never a raw DELETE;\n";
echo "     record created / updated / retrieved in your routes (see the AuditTrail docblock).\n";
echo "  4. Optional read endpoint (owner only): AuditTrailRoutes::register(\$router);\n";
echo "     a platform whose owner is NOT tenant_memberships.is_tenant_owner registers its AuditOwnerVerifier.\n";

if ($refused > 0) {
    fwrite(STDERR, "\nRefused $refused database(s): framework_audit_records is defined elsewhere (exit status 2).\n");
    exit(2);
}
