<?php

/**
 * php stone actors:register
 *
 * Registers the service accounts named in server config (PLATFORM_ACTOR_ID, and PUBLIC_READER_ACTOR_ID when set) in
 * the MAIN database, through framework_register_service_actor. Run it once after `gateway:migrate-main`, and again
 * after every deploy: it is idempotent (an identical row is a no-op). A database that already holds a different
 * account under the same name refuses with service_actor_conflict and this command exits 1.
 *
 * Tenant databases are registered by the tenant provisioning seeder; for a tenant database that already exists, pass
 * --tenant=<uuid> (after gateway:migrate-tenant), one tenant per call.
 */

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
$rootPath = rtrim(ROOT_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

require_once $rootPath . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . '/helpers/cli-guard.php';
cli_install_guard();

use StoneScriptPHP\Auth\ServiceActorRegistry;

if (getenv('PLATFORM_ACTOR_ID') === false || trim((string) getenv('PLATFORM_ACTOR_ID')) === '') {
    fwrite(STDERR, "Error: PLATFORM_ACTOR_ID is not set. Set it in .env to the platform service account id (a UUID).\n");
    exit(1);
}

// --tenant=<platform tenant uuid>: register in ONE tenant database that already exists (run after gateway:migrate-tenant).
// New tenant databases are registered by the provisioning seeder.
// --all-provisioned: the same, for every tenant the main database lists as provisioned (what the fleet commands visit).
$tenant = null;
$allProvisioned = false;
foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--tenant=')) {
        $tenant = substr($arg, 9);
    }
    if ($arg === '--all-provisioned') {
        $allProvisioned = true;
    }
}
if ($allProvisioned && $tenant !== null) {
    fwrite(STDERR, "Error: use --tenant=<uuid> or --all-provisioned, not both.\n");
    exit(1);
}
if ($tenant !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $tenant) !== 1) {
    fwrite(STDERR, "Error: --tenant must be the tenant UUID.\n");
    exit(1);
}

if ($allProvisioned) {
    $failed = [];
    $done = 0;
    try {
        $tenants = (new \StoneScriptPHP\Tenancy\Maintenance\DatabaseTenantFleet())->provisionedTenants();
    } catch (\Throwable $e) {
        fwrite(STDERR, "Error: could not list the provisioned tenants: " . \StoneScriptPHP\Persistence\SafeDbContext::message($e) . "\n");
        exit(1);
    }
    foreach ($tenants as $t) {
        try {
            \StoneScriptPHP\Tenancy\Provisioning\TenantDbScope::run($t['id'], static fn () => (new ServiceActorRegistry())->ensure());
            $done++;
        } catch (\Throwable $e) {
            $failed[] = $t['id'] . ': ' . \StoneScriptPHP\Persistence\SafeDbContext::message($e);
        }
    }
    echo "Service accounts registered in $done of " . count($tenants) . " provisioned tenant database(s)\n";
    foreach ($failed as $f) {
        fwrite(STDERR, "FAILED $f\n");
    }
    exit($failed === [] ? 0 : 1);
}

try {
    $registry = new ServiceActorRegistry();
    if ($tenant === null) {
        $registry->ensure();
    } else {
        \StoneScriptPHP\Tenancy\Provisioning\TenantDbScope::run($tenant, static fn () => $registry->ensure());
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Error: " . \StoneScriptPHP\Persistence\SafeDbContext::message($e) . "\n");
    fwrite(STDERR, "If the function does not exist yet, run: php stone gateway:migrate-" . ($tenant === null ? 'main' : 'tenant') . "\n");
    exit(1);
}

echo "Service accounts registered in " . ($tenant === null ? 'the main database' : "tenant $tenant") . ": platform";
echo getenv('PUBLIC_READER_ACTOR_ID') !== false ? ", public-reader\n" : "\n";
exit(0);
