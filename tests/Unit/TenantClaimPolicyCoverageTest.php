<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthConfig;
use StoneScriptPHP\Auth\InMemoryRefreshTokenStore;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\Auth\LocalSigningIdentity;
use StoneScriptPHP\Auth\Middleware\AccessTokenMiddleware;
use StoneScriptPHP\Auth\Middleware\RefreshTokenMiddleware;
use StoneScriptPHP\Auth\Middleware\ValidateJwtMiddleware;
use StoneScriptPHP\Auth\MultiAuthJwtAdapter;
use StoneScriptPHP\Auth\MultiAuthJwtValidator;
use StoneScriptPHP\Auth\TenantClaimPolicy;
use StoneScriptPHP\Auth\TokenClaims;
use StoneScriptPHP\Auth\TrustedIssuerVerifier;
use StoneScriptPHP\Database;
use StoneScriptPHP\Env;
use StoneScriptPHP\Routing\Middleware\GatewayTenantMiddleware;
use StoneScriptPHP\Routing\Middleware\JwtAuthMiddleware;
use StoneScriptPHP\Routing\RouteAccess;
use StoneScriptPHP\Tenancy\TenantResolver;

/**
 * TenantClaimPolicy on every path a verified token takes into a request: every tenant claim TenantResolver can
 * read is removed, every verifier / auth middleware applies it, the configured platform code is normalised once,
 * and a removed tenant never reaches the gateway.
 *
 * @covers \StoneScriptPHP\Auth\TenantClaimPolicy
 */
class TenantClaimPolicyCoverageTest extends TestCase
{
    private const LOCAL = 'https://api.platform-a.test';
    private const AUTH = 'https://auth.example.test';

    /** Every tenant claim a token can carry (named, aliases, other tenant_* claims). */
    private const ALL_TENANT_CLAIMS = [
        'tenant_id' => 'victim-tenant', 'tid' => 'victim-tenant',
        'tenant_uuid' => '11111111-2222-3333-4444-555555555555', 'tuid' => '11111111-2222-3333-4444-555555555555',
        'tenant_slug' => 'victim', 'tslug' => 'victim',
        'tenant_db' => 'victim_db', 'tdb' => 'victim_db',
        'tenant_plan' => 'pro',
    ];

    private \OpenSSLAsymmetricKey $localKey;
    private \OpenSSLAsymmetricKey $authKey;
    /** @var list<string> */
    private array $touchedEnvKeys = [];
    private string $cacheDir = '';

    protected function setUp(): void
    {
        $this->localKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->authKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        TenantClaimPolicy::configure('platform-a');
        AuthContext::clear();
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    protected function tearDown(): void
    {
        TenantClaimPolicy::configure(null);
        TenantClaimPolicy::setLogSink(null);
        LocalSigningIdentity::resetDefault();
        AuthContext::clear();
        unset($_SERVER['HTTP_AUTHORIZATION']);
        foreach ($this->touchedEnvKeys as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
        $this->touchedEnvKeys = [];
        Database::clearFakeMode();
        $this->resetSingleton(Env::class);
        $this->resetSingleton(Database::class);
        if ($this->cacheDir !== '') {
            foreach (glob($this->cacheDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->cacheDir);
        }
    }

    private function setEnv(string $key, string $value): void
    {
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $this->touchedEnvKeys[] = $key;
    }

    private function resetSingleton(string $class): void
    {
        (new \ReflectionProperty($class, '_instance'))->setValue(null, null);
    }

    private function mint(\OpenSSLAsymmetricKey $key, string $iss, array $claims, ?string $kid = null): string
    {
        return JWT::encode($claims + ['iss' => $iss, 'sub' => 'id-1', 'iat' => time(), 'exp' => time() + 600], $key, 'RS256', $kid);
    }

    private function verifier(): TrustedIssuerVerifier
    {
        return new TrustedIssuerVerifier([
            self::LOCAL => ['kind' => 'local', 'public_key' => openssl_pkey_get_details($this->localKey)['key']],
            self::AUTH  => ['kind' => 'jwks', 'jwks_url' => 'http://unused.invalid/jwks',
                            'jwks_keys' => ['k1' => new Key(openssl_pkey_get_details($this->authKey)['key'], 'RS256')]],
        ]);
    }

    private function assertNoTenantClaim(array $claims, string $msg = ''): void
    {
        foreach (array_keys($claims) as $k) {
            $this->assertFalse(TenantClaimPolicy::isTenantClaim($k), "$msg: claim '$k' must have been removed");
        }
    }

    private function useGatewayMode(): void
    {
        $this->setEnv('DB_MODE', 'gateway');
        $this->setEnv('DB_GATEWAY_URL', 'http://gateway.invalid:9000');
        $this->setEnv('DB_GATEWAY_PLATFORM', 'testplatform');
        $this->setEnv('DB_GATEWAY_SCHEMA_NAME', 'main');
        $this->setEnv('DB_GATEWAY_TENANT_SCHEMA_NAME', 'tenant');
        $this->resetSingleton(Env::class);
        $this->resetSingleton(Database::class);
    }

    /** @return list<array{level:string,message:string}> TenantClaimPolicy log lines written by $fn */
    private function policyLogLines(callable $fn): array
    {
        $lines = [];
        TenantClaimPolicy::setLogSink(function (string $level, string $message) use (&$lines): void {
            $lines[] = ['level' => $level, 'message' => $message];
        });
        try {
            $fn();
        } finally {
            TenantClaimPolicy::setLogSink(null);
        }
        return $lines;
    }

    // ── the claim set: everything TenantResolver can read ────────────────────

    public function test_every_tenant_claim_tenant_resolver_reads_is_a_tenant_claim(): void
    {
        foreach (array_merge(TenantClaimPolicy::TENANT_CLAIMS, ['tenant_anything']) as $claim) {
            $this->assertTrue(TenantClaimPolicy::isTenantClaim($claim), $claim);
        }
        foreach (['identity_id', 'sub', 'email', 'platform_code', 'role_id', 'roles', 'tenants', 'tidy'] as $claim) {
            $this->assertFalse(TenantClaimPolicy::isTenantClaim($claim), $claim);
        }
    }

    public function test_both_rules_strip_aliases_and_other_tenant_claims(): void
    {
        $c = ['identity_id' => 'i', 'email' => 'e@example.test'] + self::ALL_TENANT_CLAIMS;
        foreach ([
            'platform' => TenantClaimPolicy::forPlatform($c + ['platform_code' => 'platform-b']),
            'issuer'   => TenantClaimPolicy::forForeignIssuer($c + ['platform_code' => 'platform-a']),
        ] as $rule => $out) {
            $this->assertNoTenantClaim($out, $rule);
            $this->assertSame('i', $out['identity_id'], $rule);
            $this->assertSame('e@example.test', $out['email'], $rule);
        }
    }

    public function test_token_of_another_platform_is_refused_with_401_and_resolves_no_tenant(): void
    {
        $handler = $this->staticHandler(['identity_id' => 'id-1', 'platform_code' => 'other-platform']
            + array_diff_key(self::ALL_TENANT_CLAIMS, ['tenant_id' => 1]));
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $reached = false;
        $res = (new JwtAuthMiddleware($handler))->handle(['route' => ['is_public' => false]], function ($r) use (&$reached) {
            $reached = true;
            return null;
        });
        $this->assertFalse($reached);
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertNull(AuthContext::getUser());
        $this->assertNull((new TenantResolver(['jwt']))->resolve([]));

        // control: the same aliases on this platform's token do resolve
        AuthContext::clear();
        $own = $this->staticHandler(['identity_id' => 'id-1', 'platform_code' => 'platform-a', 'tid' => 't-7', 'tdb' => 'db_7']);
        (new JwtAuthMiddleware($own))->handle(['route' => ['is_public' => false]], fn ($r) => null);
        $tenant = (new TenantResolver(['jwt']))->resolve([]);
        $this->assertNotNull($tenant);
        $this->assertSame('t-7', $tenant->id);
    }

    // ── platform_code values ─────────────────────────────────────────────────

    public function test_non_string_platform_code_never_matches(): void
    {
        foreach ([123, ['platform-a'], true, 1.5] as $bad) {
            $out = TenantClaimPolicy::forPlatform(['identity_id' => 'i', 'tenant_id' => 't', 'platform_code' => $bad]);
            $this->assertArrayNotHasKey('tenant_id', $out, var_export($bad, true));
        }
        // a numeric configured code is still compared as a string, never by loose equality
        TenantClaimPolicy::configure('123');
        $this->assertArrayNotHasKey('tenant_id', TenantClaimPolicy::forPlatform(['tenant_id' => 't', 'platform_code' => 123]));
        $this->assertSame('t', TenantClaimPolicy::forPlatform(['tenant_id' => 't', 'platform_code' => '123'])['tenant_id']);
    }

    public function test_missing_or_empty_claim_keeps_the_tenant(): void
    {
        $this->assertSame('t', TenantClaimPolicy::forPlatform(['tenant_id' => 't'])['tenant_id']);
        $this->assertSame('t', TenantClaimPolicy::forPlatform(['tenant_id' => 't', 'platform_code' => null])['tenant_id']);
        $this->assertSame('t', TenantClaimPolicy::forPlatform(['tenant_id' => 't', 'platform_code' => ''])['tenant_id']);
    }

    // ── configuration: precedence + normalisation ────────────────────────────

    public function test_auth_platform_code_wins_over_platform_code_env(): void
    {
        $env = (object) ['PLATFORM_CODE' => 'from-env'];
        $this->assertSame('from-config', TenantClaimPolicy::resolvePlatformCode(['platform' => ['code' => 'from-config']], $env));
        $this->assertSame('from-env', TenantClaimPolicy::resolvePlatformCode([], $env));
        $this->assertSame('from-env', TenantClaimPolicy::resolvePlatformCode(['platform' => []], $env));
        $this->assertSame('', TenantClaimPolicy::resolvePlatformCode([], (object) []));
        $this->assertSame('', TenantClaimPolicy::resolvePlatformCode([], null));
    }

    public function test_whitespace_is_trimmed_with_a_warning(): void
    {
        $lines = $this->policyLogLines(function () use (&$code) {
            $code = TenantClaimPolicy::resolvePlatformCode(['platform' => ['code' => " platform-a\n"]], null, true);
        });
        $this->assertSame('platform-a', $code);
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame([],$this->policyLogLines(fn () => TenantClaimPolicy::resolvePlatformCode(['platform' => ['code' => 'platform-a']], null, true)));
    }

    public function test_minting_config_and_policy_use_the_same_trimmed_code(): void
    {
        // Regression: the policy trimmed the configured code, but tokens were minted with the untrimmed
        // ExternalAuthConfig value, so every token this API minted lost its tenant on this API.
        $this->setEnv('DB_GATEWAY_URL', 'http://gateway.invalid:9000');
        $this->setEnv('DB_GATEWAY_PLATFORM', 'testplatform');
        $this->setEnv('AUTH_SERVICE_URL', 'http://auth.invalid');
        $this->setEnv('AUTH_ISSUER', self::AUTH);
        $this->resetSingleton(Env::class);
        $config = new ExternalAuthConfig(['platform_code' => '  platform-a ']);
        $this->assertSame('platform-a', $config->platformCode);

        TenantClaimPolicy::configure(TenantClaimPolicy::resolvePlatformCode(['platform' => ['code' => '  platform-a ']], null));
        $minted = ['identity_id' => 'i', 'tenant_id' => 't-1', 'platform_code' => $config->platformCode];
        $this->assertSame('t-1', TenantClaimPolicy::forPlatform($minted)['tenant_id']);
    }

    // ── logging ──────────────────────────────────────────────────────────────

    public function test_foreign_issuer_strip_logs_debug_and_platform_mismatch_logs_warning(): void
    {
        $foreign = $this->policyLogLines(fn () => TenantClaimPolicy::forForeignIssuer(['tenant_id' => 't', 'platform_code' => 'platform-a']));
        $this->assertCount(1, $foreign);
        $this->assertSame('debug', $foreign[0]['level']);
        $this->assertStringContainsString('foreign_issuer', $foreign[0]['message']);

        $mismatch = $this->policyLogLines(fn () => TenantClaimPolicy::forPlatform(['tenant_id' => 't', 'platform_code' => 'platform-b']));
        $this->assertCount(1, $mismatch);
        $this->assertSame('warning', $mismatch[0]['level']);
        $this->assertStringContainsString('platform_mismatch', $mismatch[0]['message']);

        // nothing to strip: nothing logged
        $this->assertSame([], $this->policyLogLines(fn () => TenantClaimPolicy::forForeignIssuer(['identity_id' => 'i'])));
    }

    public function test_an_auth_service_token_through_access_token_middleware_logs_no_warning(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->mint($this->authKey, self::AUTH, [
            'type' => TokenClaims::TYPE_ACCESS, 'purpose' => TokenClaims::PURPOSE_AUTHENTICATION,
            'tenant_id' => 'victim-tenant', 'platform_code' => 'platform-a',
        ], 'k1');
        $lines = $this->policyLogLines(function () {
            (new AccessTokenMiddleware($this->verifier()))->handle(
                ['route' => ['access' => RouteAccess::AUTHENTICATION, 'token_type' => RouteAccess::TOKEN_ACCESS]],
                fn ($r) => null
            );
        });
        $this->assertCount(1, $lines, 'one strip, logged once (the middleware\'s own rule-1 pass finds nothing left)');
        foreach ($lines as $l) {
            $this->assertSame('debug', $l['level'], 'a normal identity token must not raise a warning');
        }
    }

    // ── end to end: the gateway never receives a stripped tenant ─────────────

    private function staticHandler(array $claims): JwtHandlerInterface
    {
        return new class ($claims) implements JwtHandlerInterface {
            public function __construct(private array $claims) {}
            public function generateToken(array $payload, int $expiryDays = 30): string { return ''; }
            public function verifyToken(string $token): array|false { return $this->claims; }
        };
    }

    private function runToGateway(callable $auth): ?string
    {
        $gw = new GatewayTenantMiddleware();
        $auth(fn ($req) => $gw->handle($req, fn ($r) => null));
        return Database::getGatewayClient()->getTenantId();
    }

    public function test_gateway_gets_no_tenant_from_a_foreign_platform_token(): void
    {
        $this->useGatewayMode();
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $tenant = $this->runToGateway(fn ($next) => (new JwtAuthMiddleware($this->staticHandler(
            ['identity_id' => 'id-1', 'tenant_id' => 'victim-tenant', 'platform_code' => 'other-platform']
        )))->handle(['route' => ['is_public' => false]], $next));
        $this->assertNull($tenant, 'setTenantId must not be called for another platform\'s token');
    }

    public function test_gateway_gets_no_tenant_from_a_jwks_accepted_token(): void
    {
        $this->useGatewayMode();
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->mint($this->authKey, self::AUTH, [
            'type' => TokenClaims::TYPE_ACCESS, 'purpose' => TokenClaims::PURPOSE_AUTHORIZATION,
            'tenant_id' => 'victim-tenant', 'platform_code' => 'platform-a',
        ], 'k1');
        $tenant = $this->runToGateway(fn ($next) => (new AccessTokenMiddleware($this->verifier()))->handle(
            ['route' => ['access' => RouteAccess::AUTHORIZATION, 'token_type' => RouteAccess::TOKEN_ACCESS]],
            $next
        ));
        $this->assertNull($tenant, 'setTenantId must not be called for a token accepted through JWKS');
    }

    public function test_gateway_gets_the_tenant_of_this_apis_own_token(): void
    {
        $this->useGatewayMode();
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->mint($this->localKey, self::LOCAL, [
            'type' => TokenClaims::TYPE_ACCESS, 'purpose' => TokenClaims::PURPOSE_AUTHORIZATION,
            'tenant_id' => 't-own', 'platform_code' => 'platform-a',
        ]);
        $tenant = $this->runToGateway(fn ($next) => (new AccessTokenMiddleware($this->verifier()))->handle(
            ['route' => ['access' => RouteAccess::AUTHORIZATION, 'token_type' => RouteAccess::TOKEN_ACCESS]],
            $next
        ));
        $this->assertSame('t-own', $tenant, 'control: the own token still routes to its tenant');
    }

    // ── RefreshTokenMiddleware ───────────────────────────────────────────────

    public function test_refresh_token_middleware_exposes_no_tenant_of_another_platform(): void
    {
        $store = new InMemoryRefreshTokenStore();
        $mw = new RefreshTokenMiddleware($this->verifier(), $store);
        $route = ['access' => RouteAccess::AUTHORIZATION, 'token_type' => RouteAccess::TOKEN_REFRESH];
        foreach (['other-platform' => false, 'platform-a' => true] as $pc => $keeps) {
            $token = $this->mint($this->localKey, self::LOCAL, [
                'type' => TokenClaims::TYPE_REFRESH, 'purpose' => TokenClaims::PURPOSE_AUTHORIZATION,
                'tenant_id' => 't-1', 'tid' => 't-1', 'platform_code' => $pc,
            ]);
            $store->store(hash('sha256', $token), 'id-1', TokenClaims::PURPOSE_AUTHORIZATION, time() + 600);
            $received = null;
            $mw->handle(['route' => $route, 'body' => ['refresh_token' => $token]], function ($r) use (&$received) {
                $received = $r;
                return null;
            });
            if ($keeps) {
                $this->assertIsArray($received, $pc);
                $this->assertSame('t-1', $received['refresh_claims']['tenant_id'], $pc);
            } else {
                // a refresh token of another platform never reaches the handler
                $this->assertNull($received, $pc);
            }
        }
    }

    // ── ValidateJwtMiddleware ────────────────────────────────────────────────

    public function test_validate_jwt_middleware_applies_the_platform_rule(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        foreach (['other-platform' => false, 'platform-a' => true] as $pc => $keeps) {
            $received = null;
            (new ValidateJwtMiddleware($this->staticHandler(['identity_id' => 'id-1', 'platform_code' => $pc] + self::ALL_TENANT_CLAIMS)))
                ->handle([], function ($r) use (&$received) {
                    $received = $r;
                    return null;
                });
            if ($keeps) {
                $this->assertIsArray($received, $pc);
                $this->assertSame('victim-tenant', $received['jwt_claims']['tenant_id']);
            } else {
                $this->assertNull($received, $pc . ': refused with 401, never reaches the handler');
            }
        }
    }

    // ── MultiAuthJwtValidator / MultiAuthJwtAdapter ──────────────────────────

    private function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** A validator for $issuer whose JWKS (the auth key) is served from a fresh persistent cache: no network. */
    private function multiAuthAdapter(string $issuer, ?\OpenSSLAsymmetricKey $jwksKey = null): MultiAuthJwtAdapter
    {
        $this->cacheDir = sys_get_temp_dir() . '/ssp-tcp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($this->cacheDir, 0700, true);
        $type = 'issuer-' . bin2hex(random_bytes(6));
        $d = openssl_pkey_get_details($jwksKey ?? $this->authKey);
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $this->b64url($d['rsa']['n']), 'e' => $this->b64url($d['rsa']['e'])]]];
        file_put_contents($this->cacheDir . '/stonescriptphp_jwks_' . md5($type) . '.json', json_encode(['jwks' => $jwks, 'time' => time()]));
        return new MultiAuthJwtAdapter(new MultiAuthJwtValidator([
            $type => ['issuer' => $issuer, 'jwks_url' => 'http://127.0.0.1:9/unreachable', 'cache_ttl' => 3600],
        ], $this->cacheDir));
    }

    public function test_multi_auth_adapter_strips_tenant_claims_of_a_foreign_issuer(): void
    {
        LocalSigningIdentity::setDefault(new LocalSigningIdentity(self::LOCAL, '', null, ''));
        $adapter = $this->multiAuthAdapter(self::AUTH);
        $token = $this->mint($this->authKey, self::AUTH, ['identity_id' => 'id-1', 'platform_code' => 'platform-a'] + self::ALL_TENANT_CLAIMS, 'k1');
        foreach (['verifyToken', 'verifyTokenStrict'] as $method) {
            $claims = $adapter->{$method}($token);
            $this->assertIsArray($claims, $method);
            $this->assertNoTenantClaim($claims, $method);
            $this->assertSame('id-1', $claims['identity_id'], $method);
        }
    }

    private function localIdentity(string $issuer): LocalSigningIdentity
    {
        return new LocalSigningIdentity($issuer, '', null, '', openssl_pkey_get_details($this->localKey)['key']);
    }

    public function test_multi_auth_adapter_keeps_tenant_only_of_a_token_this_apis_own_key_signed(): void
    {
        // An API that publishes its own JWKS (its local key) and lists itself among the validator's issuers.
        LocalSigningIdentity::setDefault($this->localIdentity(self::LOCAL));
        $adapter = $this->multiAuthAdapter(self::LOCAL, $this->localKey);
        $own = $adapter->verifyToken($this->mint($this->localKey, self::LOCAL, ['tenant_id' => 't-1', 'platform_code' => 'platform-a'], 'k1'));
        $this->assertSame('t-1', $own['tenant_id']);
        $other = $adapter->verifyToken($this->mint($this->localKey, self::LOCAL, ['tenant_id' => 't-1', 'platform_code' => 'platform-b'], 'k1'));
        $this->assertIsArray($other);
        $this->assertArrayNotHasKey('tenant_id', $other);
    }

    public function test_multi_auth_adapter_strips_a_jwks_token_whose_issuer_string_equals_this_apis_issuer(): void
    {
        // Misconfiguration: JWT_ISSUER is set to the auth service's issuer string. The token is verified through
        // the auth service's JWKS (a key this API does not hold), so it must still carry no tenant.
        $this->setEnv('JWT_ISSUER', self::AUTH);
        LocalSigningIdentity::setDefault($this->localIdentity(self::AUTH));
        $adapter = $this->multiAuthAdapter(self::AUTH);
        $token = $this->mint($this->authKey, self::AUTH, ['identity_id' => 'id-1', 'platform_code' => 'platform-a'] + self::ALL_TENANT_CLAIMS, 'k1');
        foreach (['verifyToken', 'verifyTokenStrict'] as $method) {
            $claims = $adapter->{$method}($token);
            $this->assertIsArray($claims, $method);
            $this->assertNoTenantClaim($claims, $method);
            $this->assertSame('id-1', $claims['identity_id'], $method);
        }
    }

    // ── CentralizedAuth (AuthService.php) / TokenExchangeService ─────────────

    public function test_centralized_auth_validate_jwt_single_issuer_path_strips_tenant_claims(): void
    {
        class_exists(\StoneScriptPHP\Auth\AuthService::class); // CentralizedAuth lives in AuthService.php
        $auth = new \StoneScriptPHP\Auth\CentralizedAuth(['auth_service_url' => 'http://127.0.0.1:9']);
        // Pre-load the auth service's JWKS (no network): the legacy single-issuer path decodes with it.
        (new \ReflectionProperty($auth, 'jwksCache'))->setValue($auth, ['k1' => new Key(openssl_pkey_get_details($this->authKey)['key'], 'RS256')]);
        (new \ReflectionProperty($auth, 'jwksCacheTime'))->setValue($auth, time());

        $claims = $auth->validateJWT($this->mint($this->authKey, self::AUTH,
            ['identity_id' => 'id-1', 'role_id' => 'owner', 'platform_code' => 'platform-a'] + self::ALL_TENANT_CLAIMS, 'k1'));
        $this->assertIsArray($claims);
        $this->assertNoTenantClaim($claims, 'CentralizedAuth::validateJWT');
        $this->assertSame('id-1', $claims['identity_id']);
        $this->assertSame('owner', $claims['role_id'], 'non-tenant role claims are kept');

        // A token the JWKS did not sign is still rejected.
        $this->assertNull($auth->validateJWT($this->mint($this->localKey, self::AUTH, ['tenant_id' => 't-1'], 'k1')));
    }

    public function test_validate_and_exchange_api_token_never_copies_a_tenant_into_this_apis_token(): void
    {
        $dir = sys_get_temp_dir() . '/ssp-tcp-x-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0700, true);
        openssl_pkey_export($this->localKey, $pem);
        file_put_contents($dir . '/private.pem', $pem);
        try {
            $svc = $this->getMockBuilder(\StoneScriptPHP\Auth\TokenExchangeService::class)
                ->onlyMethods(['validateIdentityToken'])->getMock();
            // The JWKS-verified auth token's claims (validation itself is the network boundary).
            $svc->method('validateIdentityToken')->willReturn(['sub' => 'id-1', 'email' => 'a@example.test'] + self::ALL_TENANT_CLAIMS);

            foreach (['validateAndExchangeApiToken' => 'member', 'validateAndExchange' => ['member']] as $method => $role) {
                $out = $svc->{$method}('auth-token', $role, ['jwks_url' => 'http://unused.invalid', 'issuer' => self::AUTH],
                    ['private_key_path' => $dir . '/private.pem', 'issuer' => self::LOCAL]);
                $minted = (array) JWT::decode($out['token'], new Key(openssl_pkey_get_details($this->localKey)['key'], 'RS256'));
                $this->assertNoTenantClaim($minted, $method);
                $this->assertSame('id-1', $minted['sub'], $method);
                $this->assertSame(self::LOCAL, $minted['iss'], $method);
            }
        } finally {
            @unlink($dir . '/private.pem');
            @rmdir($dir);
        }
    }

    public function test_multi_auth_adapter_strips_when_no_local_public_key_is_readable(): void
    {
        // Issuer string matches, but this API has no readable key: nothing proves it minted the token.
        LocalSigningIdentity::setDefault(new LocalSigningIdentity(self::LOCAL, '', null, ''));
        $adapter = $this->multiAuthAdapter(self::LOCAL);
        $claims = $adapter->verifyToken($this->mint($this->authKey, self::LOCAL, ['tenant_id' => 't-1', 'platform_code' => 'platform-a'], 'k1'));
        $this->assertIsArray($claims);
        $this->assertArrayNotHasKey('tenant_id', $claims);
    }
}
