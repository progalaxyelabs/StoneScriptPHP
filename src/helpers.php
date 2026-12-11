<?php

use StoneScriptPHP\Env;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Logger;
use StoneScriptPHP\CacheManager;

// ===========================
// Logging Functions (PSR-3 Compatible)
// ===========================

function log_debug(string $message, array $context = [])
{
    Logger::get_instance()->log_debug($message, $context);
}

function log_info(string $message, array $context = [])
{
    Logger::get_instance()->log_info($message, $context);
}

function log_notice(string $message, array $context = [])
{
    Logger::get_instance()->log_notice($message, $context);
}

function log_warning(string $message, array $context = [])
{
    Logger::get_instance()->log_warning($message, $context);
}

function log_error(string $message, array $context = [])
{
    Logger::get_instance()->log_error($message, $context);
}

function log_critical(string $message, array $context = [])
{
    Logger::get_instance()->log_critical($message, $context);
}

function log_alert(string $message, array $context = [])
{
    Logger::get_instance()->log_alert($message, $context);
}

function log_emergency(string $message, array $context = [])
{
    Logger::get_instance()->log_emergency($message, $context);
}

function log_request(string $method, string $uri, int $status_code, float $duration_ms)
{
    Logger::get_instance()->log_request($method, $uri, $status_code, $duration_ms);
}

function res_ok($data, $message = '') {
    return new ApiResponse('ok', $message, $data);
}

function res_not_ok($message, int $httpStatusCode = 400) {
    return new ApiResponse('not ok', $message, null, $httpStatusCode);
}

function res_error($message, int $httpStatusCode = 500) {
    // res_error() is called from global exception/error handlers (error_handler.php)
    // and route handlers, not exclusively within a populated HTTP request context.
    // A CLI-invoked code path (migrations, queue workers, `php stone` commands, or a
    // fatal error firing before the SAPI has populated $_SERVER) legitimately has no
    // REQUEST_METHOD/REQUEST_URI — mirrors the same '?? CLI' / '?? empty' fallback
    // bootstrap.php already uses for this exact log-line shape.
    // Path only: the query string is where personal data lives (and a newline in it must not forge a log line).
    $method_and_url = ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . \StoneScriptPHP\RequestLogging\FailureText::path($_SERVER['REQUEST_URI'] ?? '');
    log_error('res_error: ' . $method_and_url . ' - ' . $message);
    return new ApiResponse('error', $message, null, $httpStatusCode);
}


function init_env()
{
    $env_file_path = ROOT_PATH . '.env';
    if (!file_exists($env_file_path)) {
        $message = 'missing .env file';
        throw new \Exception($message);
    }

    $env_properties = array_keys(get_class_vars(Env::class));

    $missing_keys = [];

    $dotenv_settings = parse_ini_file($env_file_path);
    foreach ($env_properties as $key) {
        if (array_key_exists($key, $dotenv_settings)) {
            Env::$$key = $dotenv_settings[$key];
        } else {
            log_debug("missing setting in .env file [$key]");
            $missing_keys[] = $key;
        }
    }

    $num_missing_keys = count($missing_keys);
    if ($num_missing_keys > 0) {
        throw new \Exception($num_missing_keys . ' Settings missing in .env file');
    }
}

/**
 * Get the client IP address, safely.
 *
 * Returns REMOTE_ADDR unless that peer is a configured trusted proxy
 * (TRUSTED_PROXIES env / `trusted_proxies` config), in which case
 * X-Forwarded-For is walked right-to-left and the first untrusted hop is
 * returned. A client-supplied X-Forwarded-For / X-Real-IP can never change the
 * result on its own. See StoneScriptPHP\Http\ClientIp.
 *
 * @return string IP address, or 'unknown' if none is available.
 */
function client_ip(): string
{
    return \StoneScriptPHP\Http\ClientIp::current();
}

function cache(): \StoneScriptPHP\Cache
{
    return CacheManager::instance();
}

function cache_invalidator(): \StoneScriptPHP\CacheInvalidator
{
    return CacheManager::invalidator();
}

function cache_remember(string $key, callable $callback, ?int $ttl = null): mixed
{
    return cache()->remember($key, $callback, $ttl);
}

function cache_tags(array $tags): \StoneScriptPHP\CacheTaggedStore
{
    return cache()->tags($tags);
}

function cache_get(string $key, mixed $default = null): mixed
{
    return cache()->get($key, $default);
}

function cache_set(string $key, mixed $value, ?int $ttl = null): bool
{
    return cache()->set($key, $value, $ttl);
}

function cache_forget(string $key): bool
{
    return cache()->forget($key);
}

function cache_flush(): bool
{
    return cache()->flush();
}

// ===========================
// Environment Helper
// ===========================

/**
 * Get environment variable from Env singleton
 *
 * @param string $key Environment variable key
 * @param mixed $default Default value if not set
 * @return mixed
 */
function env(string $key, mixed $default = null): mixed
{
    $env = \StoneScriptPHP\Env::get_instance();
    return $env->$key ?? $default;
}

// ===========================
// Authentication Functions
// ===========================

/**
 * Get the authenticated user
 *
 * Usage:
 *   $user = auth();          // Get authenticated user object
 *   $userId = auth()->user_id;
 *   $email = auth()->email;
 *
 * @return StoneScriptPHP\Auth\AuthenticatedUser|null
 */
function auth(): ?StoneScriptPHP\Auth\AuthenticatedUser
{
    return StoneScriptPHP\Auth\AuthContext::getUser();
}

/**
 * Get the authenticated user ID
 *
 * @return string|null
 */
function auth_id(): ?string
{
    return StoneScriptPHP\Auth\AuthContext::id();
}

/**
 * Check if user is authenticated
 *
 * @return bool
 */
function auth_check(): bool
{
    return StoneScriptPHP\Auth\AuthContext::check();
}

/**
 * Load full user data for the authenticated user.
 *
 * The loader reads through Database::fn() (the framework's one database API):
 *
 *   $dbUser = auth_load(fn ($user) => Database::fn('get_user_by_id', [$user->user_id])[0] ?? null);
 *
 *   // Or with a generated model class
 *   $dbUser = auth_load_fn(FnGetUserById::class);
 *
 * @param callable $loaderFn fn(AuthenticatedUser): array|object|null
 * @return array|object|null
 */
function auth_load(callable $loaderFn): array|object|null
{
    $user = auth();
    if (!$user) {
        return null;
    }

    return StoneScriptPHP\Auth\UserLoader::load($user, $loaderFn);
}

/**
 * Load user data using a generated database function class.
 *
 * @param string $functionClass Database function class (e.g., FnGetUserById::class)
 * @param string $method Static method to call with the user id (default: 'run')
 * @return mixed
 */
function auth_load_fn(string $functionClass, string $method = 'run'): mixed
{
    $user = auth();
    if (!$user) {
        return null;
    }

    return StoneScriptPHP\Auth\UserLoader::loadWithFunction($user, $functionClass, $method);
}

/**
 * Load user data and merge it over the JWT claims.
 *
 * @param callable $loaderFn fn(AuthenticatedUser): array|object|null
 * @return array Merged user data
 */
function auth_load_merge(callable $loaderFn): array
{
    $user = auth();
    if (!$user) {
        return [];
    }

    return StoneScriptPHP\Auth\UserLoader::loadAndMerge($user, $loaderFn);
}

// ===========================
// Multi-Tenancy Helper Functions
// ===========================

/**
 * Get current tenant
 *
 * @return StoneScriptPHP\Tenancy\Tenant|null
 */
function tenant(): ?StoneScriptPHP\Tenancy\Tenant
{
    return StoneScriptPHP\Tenancy\TenantContext::getTenant();
}

/**
 * Get current tenant ID
 *
 * @return string|null
 */
function tenant_id(): ?string
{
    return StoneScriptPHP\Tenancy\TenantContext::id();
}

/**
 * Get current tenant UUID
 *
 * @return string|null
 */
function tenant_uuid(): ?string
{
    return StoneScriptPHP\Tenancy\TenantContext::uuid();
}

/**
 * Get current tenant slug
 *
 * @return string|null
 */
function tenant_slug(): ?string
{
    return StoneScriptPHP\Tenancy\TenantContext::slug();
}

/**
 * Get current tenant database name
 *
 * @return string|null
 */
function tenant_db_name(): ?string
{
    return StoneScriptPHP\Tenancy\TenantContext::dbName();
}

/**
 * Check if tenant context is set
 *
 * @return bool
 */
function tenant_check(): bool
{
    return StoneScriptPHP\Tenancy\TenantContext::check();
}

/**
 * Get tenant metadata value
 *
 * @param string $key Metadata key
 * @param mixed $default Default value if key doesn't exist
 * @return mixed
 */
function tenant_get(string $key, mixed $default = null): mixed
{
    return StoneScriptPHP\Tenancy\TenantContext::get($key, $default);
}

// tenant_db(), db_connection(), db_set_config() and db_pool_stats() were removed in 17.0: they handed
// out raw PDO connections. Every database call goes through Database::fn(); the gateway routes a tenant's
// calls to that tenant's database. See docs/upgrading/UPGRADE-17.md.

// ===========================
// Service Container Functions
// ===========================

/**
 * Resolve the StoneScriptDB Gateway base URL used by the TokenValidator service
 * (kill the silent localhost auth-URL fallback).
 *
 * Precedence: explicit `$authConfig['gateway_url']` (legacy ROOT_PATH/config/auth.php
 * override, kept for backward compatibility) > `Env::$DB_GATEWAY_URL`. DB_GATEWAY_URL
 * is a framework-wide required secret — Env::__construct() already throws a clear
 * exception at boot if it's missing or empty — so by the time this function runs it
 * is guaranteed non-empty for any process that got this far. There is deliberately
 * NO 'http://localhost:9000' fallback: the old bootstrap.php default silently pointed
 * the gateway client at loopback for any platform without a root config/auth.php file
 * (most downstream platforms), a misconfiguration that should fail loud instead.
 *
 * Extracted as a standalone function (rather than inlined in the bootstrap.php
 * closure) so it is directly unit-testable without needing to re-run the
 * once-per-process composer autoload.files bootstrap sequence.
 *
 * @param array<string,mixed> $authConfig Legacy ROOT_PATH/config/auth.php contents (may be [])
 * @param Env $env Framework Env instance
 * @throws \RuntimeException When neither source yields a non-empty URL
 */
function stonescript_resolve_gateway_url(array $authConfig, Env $env): string
{
    $gatewayUrl = $authConfig['gateway_url'] ?? $env->DB_GATEWAY_URL;

    if (empty($gatewayUrl)) {
        throw new \RuntimeException(
            'Gateway URL is required for TokenValidator but resolved empty. '
            . 'Set DB_GATEWAY_URL (framework-required) or gateway_url in '
            . 'ROOT_PATH/config/auth.php. There is no localhost default.'
        );
    }

    return $gatewayUrl;
}

/**
 * Get a singleton service from the service registry
 *
 * @param string $name Service name
 * @return mixed
 * @throws Exception if service not found
 */
function service(string $name): mixed
{
    if (!isset($GLOBALS['__stonescript_services'][$name])) {
        throw new Exception("Service not found: $name");
    }

    $factory = $GLOBALS['__stonescript_services'][$name];
    return $factory();
}

/**
 * Register a singleton service
 *
 * @param string $name Service name
 * @param callable $factory Factory function that returns the service instance
 * @return void
 */
function register_service(string $name, callable $factory): void
{
    $GLOBALS['__stonescript_services'][$name] = $factory;
}

// ===========================
// Middleware Functions
// ===========================

/**
 * Get middleware class by alias
 *
 * @param string $alias Middleware alias
 * @return string Middleware class name
 * @throws Exception if middleware alias not found
 */
function middleware(string $alias): string
{
    if (!isset($GLOBALS['__stonescript_middleware_aliases'][$alias])) {
        throw new Exception("Middleware alias not found: $alias");
    }

    return $GLOBALS['__stonescript_middleware_aliases'][$alias];
}

/**
 * Register a middleware alias
 *
 * @param string $alias Middleware alias
 * @param string $className Middleware class name
 * @return void
 */
function register_middleware(string $alias, string $className): void
{
    $GLOBALS['__stonescript_middleware_aliases'][$alias] = $className;
}
