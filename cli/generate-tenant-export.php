<?php

/**
 * Data-download ("Download my data") generator
 *
 * Copies the SQL behind {@see \StoneScriptPHP\Tenancy\Export\TenantExportRoute} into the CONSUMING platform's tenant
 * schema: the framework_data_exports table and the framework_export_* functions. In a project without
 * src/postgresql/tenant (one database) they go into the main schema.
 *
 * Never overwrites a file, except with --update: then function files that still start with the framework header are
 * refreshed from this framework version.
 *
 * Usage:
 *   php stone generate tenant-export [--update]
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
    echo "Data-download generator\n";
    echo "Usage: php stone generate tenant-export [--update]\n\n";
    echo "  --update   refresh the framework-owned function files from this framework version\n";
    exit(0);
}

$unknown = array_values(array_filter($args, static fn (string $a): bool => $a !== '--update'));
if ($unknown !== []) {
    fwrite(STDERR, "Error: unknown argument '" . $unknown[0] . "'. Run 'php stone generate tenant-export --help'.\n");
    exit(1);
}
$update = in_array('--update', $args, true);

$templates = dirname(__DIR__) . '/src/Templates/TenantExport';
$sql = SRC_PATH . 'postgresql' . DIRECTORY_SEPARATOR;
require_once __DIR__ . '/helpers/schema-layout.php';
$hasTenant = is_dir($sql . 'tenant');
$base = match (true) {
    $hasTenant => $sql . 'tenant/postgresql/',
    sspUseNestedMainLayout(SRC_PATH) => $sql . 'main/postgresql/',
    default => $sql,
};

$files = ['tables/framework_data_exports'];
foreach (['start', 'finish', 'tables', 'rows', 'foreign_data'] as $name) {
    $files[] = "functions/framework_export_$name";
}

echo 'Generating the data download SQL (' . ($hasTenant ? 'tenant' : 'main') . " database)...\n";
foreach ($files as $file) {
    $from = "$templates/$file.pgsql.template";
    $to = $base . $file . '.pgsql';
    $shown = substr($to, strlen(ROOT_PATH));
    if (file_exists($to)) {
        $current = (string) file_get_contents($to);
        // The table declaration is never rewritten.
        if (!$update || str_starts_with($file, 'tables/') || !str_starts_with($current, '-- Framework data download')) {
            echo "  Skipped (already exists): $shown\n";
            continue;
        }
        if ($current === (string) file_get_contents($from)) {
            echo "  Up to date: $shown\n";
            continue;
        }
    }
    if ((!is_dir(dirname($to)) && !mkdir(dirname($to), 0755, true)) || !copy($from, $to)) {
        fwrite(STDERR, "Error: could not write $shown\n");
        exit(1);
    }
    echo "  Written: $shown\n";
}

echo "\nNext steps:\n";
echo $hasTenant
    ? "  1. every existing tenant database: php stone gateway:migrate-tenant --database-id=<uuid> (new tenants get it at provisioning)\n"
    : "  1. php stone gateway:migrate-main\n";
echo "  2. review what would be exported: php stone tenant-export:preview" . ($hasTenant ? ' --tenant=<uuid>' : '') . "\n";
echo "  3. add the route, owner only:\n";
echo "     '/portal/tenant/{tenantId}/export' => \\StoneScriptPHP\\Tenancy\\Export\\TenantExportRoute::class (or your subclass)\n";
