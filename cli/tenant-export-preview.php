<?php

/**
 * php stone tenant-export:preview [--tenant=<uuid>] [--route='App\Routes\ExportDataRoute']
 *
 * Prints the tables and columns the data download would hold, and the ones it leaves out, for the platform to review
 * before it adds the route. Reads the schema only, never a row. --route is the platform's TenantExportRoute subclass, so
 * that its hooks count. --tenant is required when tenants have databases of their own; any tenant will do.
 *
 * Exit codes: 0 = printed, 1 = could not run, or a hook names a table or column that has no effect.
 */

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
if (!defined('SRC_PATH')) {
    define('SRC_PATH', ROOT_PATH . 'src' . DIRECTORY_SEPARATOR);
}
require_once rtrim(ROOT_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . '/helpers/cli-guard.php';
cli_install_guard();
require_once __DIR__ . '/helpers/cli-env.php';

use StoneScriptPHP\Persistence\SafeDbContext;
use StoneScriptPHP\Tenancy\Export\TenantExportRoute;
use StoneScriptPHP\Tenancy\Provisioning\TenantDbScope;

$usage = "Usage: php stone tenant-export:preview [--tenant=<uuid>] [--route='App\\Routes\\ExportDataRoute']\n";
$tenant = null;
$class = TenantExportRoute::class;
foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
    if (in_array($arg, ['--help', '-h', 'help'], true)) {
        echo $usage;
        exit(0);
    }
    if (preg_match('/^--tenant=(.+)$/', $arg, $m) === 1) {
        $tenant = $m[1];
    } elseif (preg_match('/^--route=(.+)$/', $arg, $m) === 1) {
        $class = ltrim($m[1], '\\');
    } else {
        fwrite(STDERR, "Error: unknown argument '$arg'\n$usage");
        exit(1);
    }
}
if (!is_a($class, TenantExportRoute::class, true)) {
    fwrite(STDERR, "Error: $class is not a class that extends " . TenantExportRoute::class . "\n");
    exit(1);
}
if ($tenant === null && is_dir(SRC_PATH . 'postgresql' . DIRECTORY_SEPARATOR . 'tenant')) {
    fwrite(STDERR, "Error: --tenant=<uuid> is required: each tenant has its own database\n$usage");
    exit(1);
}

cliLoadEnv();
try {
    $read = static fn (): array => (new $class())->preview();
    $preview = $tenant === null ? $read() : TenantDbScope::run($tenant, $read);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . SafeDbContext::message($e) . "\n"
        . "Is the data download SQL in this database? (php stone generate tenant-export, then migrate)\n");
    exit(1);
}

echo "What $class would export" . ($tenant === null ? '' : " for tenant $tenant") . "\n\n";
echo 'EXPORTED: ' . count($preview['tables']) . " table(s)\n";
foreach ($preview['tables'] as $table) {
    echo "  {$table['table']}: " . implode(', ', array_column($table['columns'], 'key')) . "\n";
}
foreach (['tables', 'columns'] as $kind) {
    echo "\nLEFT OUT: " . count($preview['left_out'][$kind]) . " $kind\n";
    foreach ($preview['left_out'][$kind] as $name) {
        echo "  $name\n";
    }
}
echo "\nOnly names are checked. Read every exported column: a secret under another name, or inside a JSON column, needs\n"
    . "excludedColumns(); a table that is not the tenant's data needs excludedTables(). A session, token or settings\n"
    . "table that is the tenant's data goes into includedTables() (every value of a key/value table is then exported), a\n"
    . "column that only looks like a secret into includedColumns().\n";

if ($preview['unmatched'] !== []) {
    fwrite(STDERR, "\nError: these names in the route's hooks have no effect here: " . implode(', ', $preview['unmatched']) . "\n");
    exit(1);
}
exit(0);
