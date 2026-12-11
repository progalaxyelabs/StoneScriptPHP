<?php

/**
 * Create Admin User CLI
 *
 * Creates a system administrator user with the super_admin role, through Database::fn('rbac_create_super_admin')
 * (the gateway; since 17.0 the framework never opens its own PostgreSQL connection). The function is staged by
 * `php stone seed rbac` and applied with `php stone gateway:migrate-main`.
 *
 * Usage:
 *   php stone create:admin                                         - Interactive mode
 *   php stone create:admin --email=... --password=... --name=...   - Non-interactive
 */

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
$rootPath = rtrim(ROOT_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

require_once $rootPath . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . '/helpers/cli-guard.php';
cli_install_guard();

use StoneScriptPHP\Database;

$argv = $_SERVER['argv'];
$argc = $_SERVER['argc'];

$options = [];
for ($i = 1; $i < $argc; $i++) {
    if (preg_match('/^--([^=]+)=(.*)$/', $argv[$i], $matches)) {
        $options[$matches[1]] = $matches[2];
    }
}

/** Read one line without echoing it (Unix-like terminals). */
function createAdminReadSecret(string $prompt): string
{
    echo $prompt;
    $silent = strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN';
    if ($silent) {
        system('stty -echo');
    }
    $value = trim((string) fgets(STDIN));
    if ($silent) {
        system('stty echo');
    }
    echo "\n";
    return $value;
}

if (empty($options)) {
    echo "Create System Administrator\n";
    echo "============================\n\n";

    echo "Enter admin email: ";
    $email = trim((string) fgets(STDIN));

    echo "Enter admin name: ";
    $name = trim((string) fgets(STDIN));

    $password = createAdminReadSecret('Enter password: ');
    $passwordConfirm = createAdminReadSecret('Confirm password: ');
    echo "\n";

    if ($password !== $passwordConfirm) {
        echo "Error: Passwords do not match.\n";
        exit(1);
    }
} else {
    $email = $options['email'] ?? '';
    $name = $options['name'] ?? '';
    $password = $options['password'] ?? '';
}

if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo "Error: Valid email is required.\n";
    exit(1);
}

if (empty($name)) {
    echo "Error: Name is required.\n";
    exit(1);
}

if (empty($password) || strlen($password) < 8) {
    echo "Error: Password must be at least 8 characters.\n";
    exit(1);
}

if (!file_exists($rootPath . '.env')) {
    echo "Error: .env file not found. Run: php stone setup\n";
    exit(1);
}

$passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

try {
    $row = Database::fn('rbac_create_super_admin', [$email, $name, $passwordHash])[0] ?? null;
} catch (\Throwable $e) {
    echo "Error: " . \StoneScriptPHP\Persistence\SafeDbContext::message($e) . "\n";
    echo "If the function does not exist yet, stage and apply it first:\n";
    echo "  php stone seed rbac\n";
    echo "  php stone gateway:migrate-main\n";
    exit(1);
}

switch ($row['o_status'] ?? null) {
    case 'created':
        echo "✅ System administrator created successfully!\n\n";
        echo "Details:\n";
        echo "  User ID: {$row['o_user_id']}\n";
        echo "  Email: $email\n";
        echo "  Name: $name\n";
        echo "  Role: super_admin\n\n";
        exit(0);
    case 'exists':
        echo "Error: User with email '$email' already exists.\n";
        exit(1);
    case 'no_role':
        echo "Error: super_admin role not found. Stage and apply the RBAC seed first:\n";
        echo "  php stone seed rbac\n";
        echo "  php stone gateway:migrate-main\n";
        exit(1);
    default:
        echo "Error: rbac_create_super_admin returned no status.\n";
        exit(1);
}
