<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\Auth\AuthService;
use StoneScriptPHP\Auth\UserLoader;
use StoneScriptPHP\Database;
use StoneScriptPHP\Tenancy\TenantResolver;

/**
 * The code paths that used SQL built in PHP on a raw PDO connection, now on Database::fn() (17.0):
 * AuthService standalone mode, TenantResolver, UserLoader / auth_load*().
 */
final class OneDatabaseApiReplacementsTest extends TestCase
{
    private const SECRET = 'test-secret-test-secret-test-secret-0123';

    /** @var list<array{string, array}> every Database::fn call, in order */
    private array $calls = [];

    protected function setUp(): void
    {
        putenv('AUTH_MODE');
        AuthContext::clear();
        // StandaloneAuth reads optional JWT keys through Env. Give every test a fresh Env that does not depend on
        // gateway settings left behind (or missing) from other tests; no transport is used (Database::fake).
        putenv('DB_MODE=pgandroid');
        $_ENV['DB_MODE'] = 'pgandroid';
        $this->resetEnv();
    }

    protected function tearDown(): void
    {
        Database::clearFakeMode();
        AuthContext::clear();
        putenv('AUTH_MODE');
        putenv('DB_MODE');
        unset($_ENV['DB_MODE']);
        $this->resetEnv();
    }

    private function resetEnv(): void
    {
        (new \ReflectionProperty(\StoneScriptPHP\Env::class, '_instance'))->setValue(null, null);
    }

    /** @param array<string, array|\Closure> $responses */
    private function fake(array $responses): void
    {
        $recorded = [];
        foreach ($responses as $fn => $response) {
            $recorded[$fn] = function (array $params) use ($fn, $response) {
                $this->calls[] = [$fn, $params];
                return $response instanceof \Closure ? $response($params) : $response;
            };
        }
        Database::fake($recorded);
    }

    private function auth(): AuthService
    {
        return new AuthService(['jwt_secret' => self::SECRET]);
    }

    // ------------------------------------------------------------------ AuthService standalone

    public function test_constructor_no_longer_takes_a_database_connection(): void
    {
        $this->expectException(\TypeError::class);
        /** @phpstan-ignore-next-line deliberately the pre-17.0 call shape */
        new AuthService(new \stdClass(), ['jwt_secret' => self::SECRET]);
    }

    public function test_building_the_service_runs_no_sql(): void
    {
        $this->fake([]);   // any Database::fn call would throw "no fake registered"
        $this->assertSame('standalone', $this->auth()->getMode());
        $this->assertSame([], $this->calls);
    }

    public function test_register_creates_through_one_function_and_stores_only_the_token_hash(): void
    {
        $this->fake([
            'auth_sa_create_user' => [['o_id' => 7]],
            'auth_sa_store_refresh_token' => [['o_stored' => 1]],
        ]);

        $result = $this->auth()->register('ann@example.test', 'pw-123456', 'Ann');

        $this->assertArrayHasKey('access_token', $result);
        [$fn, $params] = $this->calls[0];
        $this->assertSame('auth_sa_create_user', $fn);
        $this->assertSame('ann@example.test', $params[0]);
        $this->assertTrue(password_verify('pw-123456', $params[1]), 'the password is stored as a bcrypt hash');
        $this->assertSame('Ann', $params[2]);

        [$fn, $params] = $this->calls[1];
        $this->assertSame('auth_sa_store_refresh_token', $fn);
        $this->assertSame(7, $params[0]);
        $this->assertSame(hash('sha256', $result['refresh_token']), $params[1], 'only the hash reaches the database');
        $this->assertNotSame($result['refresh_token'], $params[1]);

        $claims = (array) JWT::decode($result['access_token'], new Key(self::SECRET, 'HS256'));
        $this->assertSame('7', $claims['sub']);
    }

    public function test_register_of_an_existing_email_is_refused_without_issuing_tokens(): void
    {
        $this->fake(['auth_sa_create_user' => []]);

        $this->assertSame(['error' => 'Email already registered'], $this->auth()->register('ann@example.test', 'pw-123456'));
        $this->assertCount(1, $this->calls, 'no refresh token stored');
    }

    public function test_login_checks_the_password_hash_returned_by_the_function(): void
    {
        $hash = password_hash('right-password', PASSWORD_BCRYPT);
        $this->fake([
            'auth_sa_find_user_by_email' => [['o_id' => 3, 'o_email' => 'bo@example.test', 'o_password_hash' => $hash, 'o_name' => 'Bo']],
            'auth_sa_store_refresh_token' => [['o_stored' => 1]],
        ]);

        $this->assertSame(['error' => 'Invalid credentials'], $this->auth()->login('bo@example.test', 'wrong'));
        $ok = $this->auth()->login('bo@example.test', 'right-password');

        $this->assertArrayHasKey('refresh_token', $ok);
        $this->assertSame(['bo@example.test'], $this->calls[0][1]);
        $claims = (array) JWT::decode($ok['access_token'], new Key(self::SECRET, 'HS256'));
        $this->assertSame('bo@example.test', $claims['email']);
    }

    public function test_login_of_an_unknown_email_is_invalid_credentials(): void
    {
        $this->fake(['auth_sa_find_user_by_email' => []]);
        $this->assertSame(['error' => 'Invalid credentials'], $this->auth()->login('nobody@example.test', 'x'));
    }

    public function test_refresh_and_logout_look_the_token_up_by_hash(): void
    {
        $this->fake([
            'auth_sa_find_refresh_token_user' => fn (array $p) => $p[0] === hash('sha256', 'raw-token')
                ? [['o_user_id' => 9, 'o_email' => 'cy@example.test', 'o_name' => 'Cy']]
                : [],
            'auth_sa_delete_refresh_token' => [['o_deleted' => 1]],
        ]);

        $this->assertArrayHasKey('access_token', $this->auth()->refresh('raw-token'));
        $this->assertSame(['error' => 'Invalid or expired refresh token'], $this->auth()->refresh('other-token'));
        $this->assertSame(['success' => true], $this->auth()->logout('raw-token'));
        $this->assertSame(['auth_sa_delete_refresh_token', [hash('sha256', 'raw-token')]], end($this->calls));
    }

    public function test_every_function_standalone_auth_calls_ships_in_its_schema(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Auth/AuthService.php');
        preg_match_all("/Database::fn\\('([a-z_]+)'/", $src, $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $fn) {
            $this->assertFileExists(dirname(__DIR__, 2) . "/src/Auth/StandaloneAuth/Schema/functions/$fn.pgsql");
        }
    }

    // ------------------------------------------------------------------ TenantResolver

    public function test_resolver_defaults_to_the_verified_token_only(): void
    {
        AuthContext::setUser(new AuthenticatedUser(user_id: 'u1', tenant_id: 'tenant-a', customClaims: ['tenant_slug' => 'acme']));

        $tenant = (new TenantResolver())->resolve(['headers' => ['X-Tenant-ID' => 'tenant-b', 'Host' => 'evil.example.com']]);

        $this->assertSame('tenant-a', $tenant?->id, 'the token wins; request input is ignored');
        $this->assertSame('acme', $tenant?->slug);
    }

    public function test_request_input_alone_never_selects_a_tenant(): void
    {
        $this->fake([]);   // and never touches the database

        $tenant = (new TenantResolver(['jwt']))->resolve([
            'headers' => ['X-Tenant-ID' => 'tenant-b', 'X-Tenant-Slug' => 'b', 'Host' => 'b.example.com'],
            'params' => ['tenant' => 'b'],
        ]);

        $this->assertNull($tenant);
        $this->assertSame([], $this->calls);
    }

    public function test_removed_strategies_fail_at_construction_with_the_reason(): void
    {
        foreach (['header', 'subdomain', 'domain', 'route'] as $strategy) {
            try {
                new TenantResolver(['jwt', $strategy]);
                $this->fail("strategy '$strategy' must be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("'$strategy' was removed in StoneScriptPHP 17.0", $e->getMessage());
                $this->assertStringContainsString('UPGRADE-17.md', $e->getMessage());
            }
        }
    }

    public function test_unknown_strategy_fails_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TenantResolver(['cookie']);
    }

    public function test_the_old_pdo_first_constructor_fails_loudly(): void
    {
        $this->expectException(\TypeError::class);
        /** @phpstan-ignore-next-line deliberately the pre-17.0 call shape */
        new TenantResolver(new \stdClass(), ['jwt']);
    }

    // ------------------------------------------------------------------ UserLoader / auth_load*()

    public function test_auth_load_takes_a_loader_without_a_connection(): void
    {
        $this->fake(['get_user_by_id' => fn (array $p) => [['id' => $p[0], 'plan' => 'pro']]]);
        AuthContext::setUser(new AuthenticatedUser(user_id: 'u42', email: 'jwt@example.test'));

        $row = auth_load(fn (AuthenticatedUser $u) => Database::fn('get_user_by_id', [$u->user_id], \StoneScriptPHP\Auth\Actor::platform())[0] ?? null);
        $merged = auth_load_merge(fn (AuthenticatedUser $u) => Database::fn('get_user_by_id', [$u->user_id], \StoneScriptPHP\Auth\Actor::platform())[0] ?? null);

        $this->assertSame(['id' => 'u42', 'plan' => 'pro'], $row);
        $this->assertSame('pro', $merged['plan']);
        $this->assertSame('jwt@example.test', $merged['email']);
    }

    public function test_auth_load_fn_calls_the_model_with_the_user_id(): void
    {
        AuthContext::setUser(new AuthenticatedUser(user_id: 'u7'));
        $this->assertSame(['loaded' => 'u7'], auth_load_fn(OneDatabaseApiFakeModel::class));
    }

    public function test_auth_load_returns_null_without_a_user_and_on_loader_failure(): void
    {
        $this->assertNull(auth_load(fn () => ['x' => 1]));
        AuthContext::setUser(new AuthenticatedUser(user_id: 'u1'));
        $this->assertNull(UserLoader::load(AuthContext::getUser(), function () {
            throw new \RuntimeException('boom');
        }));
    }
}

/** Stands in for a generated `Fn*` model. */
final class OneDatabaseApiFakeModel
{
    public static function run(string $userId): array
    {
        return ['loaded' => $userId];
    }
}
