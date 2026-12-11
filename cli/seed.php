<?php

/**
 * Database Seeder CLI
 *
 * Usage:
 *   php stone seed rbac   - Stage the default RBAC roles/permissions into the schema tree, then apply them with
 *                           `php stone gateway:migrate-main`
 *
 * Since 17.0 this command never connects to PostgreSQL itself: the framework has one database API
 * (Database::fn through the gateway) and schema/data changes reach the database only through the gateway.
 */

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
$rootPath = rtrim(ROOT_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if (!defined('SRC_PATH')) {
    define('SRC_PATH', $rootPath . 'src' . DIRECTORY_SEPARATOR);
}

require_once $rootPath . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . '/helpers/cli-guard.php';
cli_install_guard();
require_once __DIR__ . '/helpers/rbac-seed.php';

$argv = $_SERVER['argv'];
$command = $argv[1] ?? 'help';

// The framework templates live next to this script (vendor/progalaxyelabs/stonescriptphp/cli/..).
$frameworkPath = dirname(__DIR__) . DIRECTORY_SEPARATOR;

switch ($command) {
    case 'rbac':
        try {
            $result = sspStageRbacSeed($rootPath, SRC_PATH, $frameworkPath);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            exit(1);
        }
        foreach ($result['created'] as $file) {
            echo "  ✓ Created: $file\n";
        }
        foreach ($result['skipped'] as $file) {
            echo "  → Skipped (already exists): $file\n";
        }
        echo "\nNext: apply it through the gateway:\n";
        echo "  php stone gateway:migrate-main\n\n";
        echo "The RBAC tables reference users(user_id): run `php stone generate auth:email-password` first if the\n";
        echo "project has no users table yet. Then create the first administrator with `php stone create:admin`.\n";
        exit(0);

    case 'help':
    default:
        echo "Database Seeder\n";
        echo "===============\n\n";
        echo "Usage: php stone seed <command>\n\n";
        echo "Available commands:\n";
        echo "  rbac     Stage the default RBAC roles and permissions (applied by gateway:migrate-main)\n";
        echo "  help     Show this help message\n\n";
        exit(0);
}
