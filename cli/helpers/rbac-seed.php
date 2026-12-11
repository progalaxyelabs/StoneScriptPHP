<?php
/**
 * StoneScriptPHP CLI Helper - stage the RBAC seed into the project's schema tree.
 *
 * The framework never runs SQL on its own connection. `php stone seed rbac` therefore does not execute the
 * seed: it copies it into the project's main-database tree, where `php stone gateway:migrate-main` applies it
 * through the gateway like every other schema change:
 *
 *   migrations/005_create_rbac_tables.sql   (only if missing) roles, permissions and their join tables
 *   migrations/006_seed_rbac.sql            the default roles and permissions (idempotent: ON CONFLICT DO NOTHING)
 *   functions/rbac_create_super_admin.pgsql used by `php stone create:admin`
 *
 * Filesystem only; no database access. Existing files are never overwritten.
 */

require_once __DIR__ . '/schema-layout.php';

/**
 * @param string $rootPath      Project root, trailing separator included.
 * @param string $srcPath       Project src/ directory, trailing separator included.
 * @param string $frameworkPath Framework root (the directory holding src/Templates), trailing separator included.
 * @return array{created: list<string>, skipped: list<string>}
 */
function sspStageRbacSeed(string $rootPath, string $srcPath, string $frameworkPath): array
{
    $sep = DIRECTORY_SEPARATOR;
    $nested = sspUseNestedMainLayout($srcPath);
    $mainTree = $srcPath . 'postgresql' . $sep . 'main' . $sep . 'postgresql' . $sep;
    $migrationsDir = $nested ? $mainTree . 'migrations' : $rootPath . 'migrations';
    $functionsDir = $nested ? $mainTree . 'functions' : $srcPath . 'postgresql' . $sep . 'functions';

    $templates = $frameworkPath . 'src' . $sep . 'Templates' . $sep;
    $files = [
        [$templates . 'Migrations' . $sep . 'rbac' . $sep . '005_create_rbac_tables.sql', $migrationsDir . $sep . '005_create_rbac_tables.sql'],
        [$templates . 'Seeders' . $sep . 'rbac_seed.sql', $migrationsDir . $sep . '006_seed_rbac.sql'],
        [$templates . 'Seeders' . $sep . 'rbac_create_super_admin.pgsql', $functionsDir . $sep . 'rbac_create_super_admin.pgsql'],
    ];

    $created = [];
    $skipped = [];
    foreach ($files as [$from, $to]) {
        if (!is_file($from)) {
            throw new \RuntimeException("Framework template not found: $from");
        }
        if (file_exists($to)) {
            $skipped[] = $to;
            continue;
        }
        $dir = dirname($to);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Could not create directory: $dir");
        }
        if (!copy($from, $to)) {
            throw new \RuntimeException("Could not write: $to");
        }
        $created[] = $to;
    }

    return ['created' => $created, 'skipped' => $skipped];
}
