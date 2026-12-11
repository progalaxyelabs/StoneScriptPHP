<?php
/**
 * Tenant Management CLI - RETIRED in 17.0.
 *
 * `php stone tenant:<create|list|status|migrate|seed|suspend|activate|delete>` opened its own PDO connection to a
 * database configured in config/database.php and ran SQL built in PHP. The framework now has one database API
 * (Database::fn through the gateway), so every subcommand refuses, changes nothing, and names its replacement.
 *
 * `tenant:delete` was already retired in 16.2: a tenant is taken out of service by TenantDeprovisioningSequence.
 */

require_once __DIR__ . '/generate-common.php';
require_once __DIR__ . '/helpers/cli-guard.php';
cli_install_guard();

$subCommand = $args[0] ?? 'help';

if ($subCommand === 'delete') {
    fwrite(STDERR, Color::red("tenant:delete has been retired and does nothing.\n"));
    fwrite(STDERR, "A tenant is taken out of service by StoneScriptPHP\\Tenancy\\Provisioning\\TenantDeprovisioningSequence:\n");
    fwrite(STDERR, "tenant database dumped, test-restored and dropped through the gateway, every removed row archived with an\n");
    fwrite(STDERR, "erase-after date, journaled and resumable. See docs/guides/TENANT-DEPROVISIONING.md. Nothing was changed.\n");
    exit(2);
}

$replacements = [
    'create' => 'Tenants are provisioned by the provision-tenant route (TenantProvisioningSequence; `php stone generate tenancy`).',
    'list' => 'List tenants through your tenancy functions, e.g. Database::fn(\'tenancy_list_tenants\', [...]).',
    'status' => 'Read a tenant\'s state through Database::fn(\'tenancy_get_tenant_status\', [$tenantId]).',
    'migrate' => 'Migrate one tenant database with `php stone gateway:migrate-tenant --database-id=<id>`.',
    'seed' => 'Seed tenant data in your provisioner\'s seedData() through Database::fn().',
    'suspend' => 'Change a tenant\'s state through Database::fn(\'tenancy_set_tenant_status\', [...]).',
    'activate' => 'Change a tenant\'s state through Database::fn(\'tenancy_set_tenant_status\', [...]).',
];

if (isset($replacements[$subCommand])) {
    fwrite(STDERR, Color::red("tenant:{$subCommand} was removed in StoneScriptPHP 17.0 and does nothing.\n"));
    fwrite(STDERR, "It connected to PostgreSQL directly and built SQL in PHP; the framework now reaches the database only\n");
    fwrite(STDERR, "through Database::fn() and the gateway.\n");
    fwrite(STDERR, $replacements[$subCommand] . "\n");
    fwrite(STDERR, "See docs/upgrading/UPGRADE-17.md. Nothing was changed.\n");
    exit(2);
}

echo "php stone tenant:* was removed in StoneScriptPHP 17.0 (see docs/upgrading/UPGRADE-17.md).\n\n";
foreach ($replacements as $name => $text) {
    echo "  tenant:{$name}\n    {$text}\n";
}
echo "  tenant:delete\n    Retired in 16.2: use TenantDeprovisioningSequence (docs/guides/TENANT-DEPROVISIONING.md).\n";
exit(0);
