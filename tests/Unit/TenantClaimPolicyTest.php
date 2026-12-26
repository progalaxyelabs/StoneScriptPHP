<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\Auth\Middleware\AccessTokenMiddleware;
use StoneScriptPHP\Auth\TenantClaimPolicy;
use StoneScriptPHP\Auth\TokenClaims;
use StoneScriptPHP\Auth\TrustedIssuerVerifier;
use StoneScriptPHP\Routing\Middleware\JwtAuthMiddleware;
use StoneScriptPHP\Routing\RouteAccess;
use StoneScriptPHP\Tenancy\NoTenantStrategy;

/**
 * A verified token may choose the request's tenant (and so the tenant database) only when
 *  1. it was minted for THIS platform (platform_code), and
 *  2. it was signed by THIS API (an identity token of the auth service, verified through JWKS, never chooses one).
 *
 * @covers \StoneScriptPHP\Auth\TenantClaimPolicy
 */
class TenantClaimPolicyTest extends TestCase
{
    private const LOCAL = 'https://api.platform-a.test';
    private const AUTH = 'https://auth.example.test';

    private \OpenSSLAsymmetricKey $localKey;
    private \OpenSSLAsymmetricKey $authKey;
    private TrustedIssuerVerifier $verifier;

    protected function setUp(): void
    {
        $this->localKey = $this->keypair();
        $this->authKey = $this->keypair();
        $this->verifier = new TrustedIssuerVerifier([
            self::LOCAL => ['kind' => 'local', 'public_key' => openssl_pkey_get_details($this->localKey)['key']],
            self::AUTH  => ['kind' => 'jwks', 'jwks_url' => 'http://unused.invalid/jwks',
                            'jwks_keys' => ['k1' => new Key(openssl_pkey_get_details($this->authKey)['key'], 'RS256')]],
        ]);
        TenantClaimPolicy::configure('platform-a');
        AuthContext::clear();
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['REQUEST_URI'] = '/portal/tenant/victim-tenant/orders';
    }

    protected function tearDown(): void
    {
        TenantClaimPolicy::configure(null);
        TenantClaimPolicy::resetAcceptedPlatformCodes();
        AuthContext::clear();
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    private function keypair(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    private function mint(\OpenSSLAsymmetricKey $key, string $iss, array $claims, ?string $kid = null): string
    {
        return JWT::encode($claims + ['iss' => $iss, 'sub' => 'id-1', 'iat' => time(), 'exp' => time() + 600], $key, 'RS256', $kid);
    }

    // ── the policy itself ────────────────────────────────────────────────────

    public function test_platform_rule(): void
    {
        $c = ['identity_id' => 'i', 'tenant_id' => 't', 'tenant_slug' => 's'];
        $this->assertSame('t', TenantClaimPolicy::forPlatform($c + ['platform_code' => 'platform-a'])['tenant_id']);
        $stripped = TenantClaimPolicy::forPlatform($c + ['platform_code' => 'platform-b']);
        $this->assertArrayNotHasKey('tenant_id', $stripped);
        $this->assertArrayNotHasKey('tenant_slug', $stripped);
        $this->assertSame('i', $stripped['identity_id'], 'the identity is untouched');
        // no claim: nothing to compare (the verifier decides by issuer)
        $this->assertSame('t', TenantClaimPolicy::forPlatform($c)['tenant_id']);
        // no configured code: cannot judge
        TenantClaimPolicy::configure('');
        $this->assertSame('t', TenantClaimPolicy::forPlatform($c + ['platform_code' => 'platform-b'])['tenant_id']);
    }

    public function test_foreign_issuer_rule_always_strips(): void
    {
        $out = TenantClaimPolicy::forForeignIssuer(['identity_id' => 'i', 'tenant_id' => 't', 'platform_code' => 'platform-a']);
        $this->assertArrayNotHasKey('tenant_id', $out);
        $this->assertSame('platform-a', $out['platform_code']);
    }

    // ── TrustedIssuerVerifier ────────────────────────────────────────────────

    public function test_auth_service_token_naming_a_tenant_verifies_without_it(): void
    {
        $token = $this->mint($this->authKey, self::AUTH, ['tenant_id' => 'victim-tenant', 'platform_code' => 'platform-a'], 'k1');
        $claims = $this->verifier->verify($token);
        $this->assertIsArray($claims);
        $this->assertArrayNotHasKey('tenant_id', $claims);
        $this->assertNull((new NoTenantStrategy())->resolveTenantId([], \StoneScriptPHP\Auth\AuthenticatedUser::fromPayload($claims)));
        // a token of another platform is refused outright, not merely stripped
        $this->assertNull($this->verifier->verify(
            $this->mint($this->authKey, self::AUTH, ['tenant_id' => 'victim-tenant', 'platform_code' => 'another-platform'], 'k1')
        ));
    }

    public function test_local_token_keeps_tenant_for_own_platform_only(): void
    {
        $own = $this->verifier->verify($this->mint($this->localKey, self::LOCAL, ['tenant_id' => 't-1', 'platform_code' => 'platform-a']));
        $this->assertSame('t-1', $own['tenant_id']);
        $other = $this->verifier->verify($this->mint($this->localKey, self::LOCAL, ['tenant_id' => 't-1', 'platform_code' => 'platform-b']));
        $this->assertNull($other, 'a token naming another platform is refused');
    }

    // ── middlewares: the tenant never reaches AuthContext / jwt_claims ───────

    public function test_access_token_middleware_drops_tenant_of_an_auth_service_token(): void
    {
        $mw = new AccessTokenMiddleware($this->verifier);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->mint($this->authKey, self::AUTH, [
            'type' => TokenClaims::TYPE_ACCESS, 'purpose' => TokenClaims::PURPOSE_AUTHENTICATION,
            'tenant_id' => 'victim-tenant', 'platform_code' => 'platform-a',
        ], 'k1');
        $received = null;
        $mw->handle(['route' => ['access' => RouteAccess::AUTHENTICATION, 'token_type' => RouteAccess::TOKEN_ACCESS]],
            function ($req) use (&$received) { $received = $req; return null; });
        $this->assertIsArray($received, 'identity route still passes');
        $this->assertArrayNotHasKey('tenant_id', $received['jwt_claims']);
        $this->assertNull(AuthContext::getUser()?->tenant_id);
    }

    public function test_jwt_auth_middleware_refuses_another_platforms_token(): void
    {
        $handler = new class implements JwtHandlerInterface {
            public function generateToken(array $payload, int $expiryDays = 30): string { return ''; }
            public function verifyToken(string $token): array|false
            {
                return ['identity_id' => 'id-1', 'tenant_id' => 'victim-tenant', 'platform_code' => 'other-platform'];
            }
        };
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $received = null;
        $res = (new JwtAuthMiddleware($handler))->handle(['route' => ['is_public' => false]],
            function ($req) use (&$received) { $received = $req; return null; });
        $this->assertNull($received);
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertNull(AuthContext::getUser());
    }

    private function jwtMiddlewareFor(string $platformCode): JwtAuthMiddleware
    {
        $handler = new class ($platformCode) implements JwtHandlerInterface {
            public function __construct(private string $code) {}
            public function generateToken(array $payload, int $expiryDays = 30): string { return ''; }
            public function verifyToken(string $token): array|false
            {
                return ['identity_id' => 'id-1', 'platform_code' => $this->code];
            }
        };
        return new JwtAuthMiddleware($handler);
    }

    public function test_jwt_auth_middleware_admits_a_code_a_wired_verifier_accepts_and_refuses_unlisted(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        new TrustedIssuerVerifier([
            self::AUTH => ['kind' => 'jwks', 'jwks_url' => 'http://unused.invalid/jwks', 'platform_codes' => ['platform-a-crm']],
        ]);
        $passed = false;
        $this->jwtMiddlewareFor('platform-a-crm')->handle(['route' => ['is_public' => false]],
            function ($req) use (&$passed) { $passed = true; return null; });
        $this->assertTrue($passed, 'listed code passes the generic middleware');

        $passed = false;
        $res = $this->jwtMiddlewareFor('unlisted')->handle(['route' => ['is_public' => false]],
            function ($req) use (&$passed) { $passed = true; return null; });
        $this->assertFalse($passed);
        $this->assertSame(401, $res->httpStatusCode);
    }

    public function test_jwt_auth_middleware_refuses_a_named_platform_when_no_code_is_configured(): void
    {
        TenantClaimPolicy::configure('');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $res = $this->jwtMiddlewareFor('any-platform')->handle(['route' => ['is_public' => false]],
            fn($req) => null);
        $this->assertSame(401, $res->httpStatusCode);
    }

    public function test_jwt_auth_middleware_keeps_tenant_of_own_platforms_token(): void
    {
        $handler = new class implements JwtHandlerInterface {
            public function generateToken(array $payload, int $expiryDays = 30): string { return ''; }
            public function verifyToken(string $token): array|false
            {
                return ['identity_id' => 'id-1', 'tenant_id' => 't-1', 'platform_code' => 'platform-a'];
            }
        };
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $received = null;
        (new JwtAuthMiddleware($handler))->handle(['route' => ['is_public' => false]],
            function ($req) use (&$received) { $received = $req; return null; });
        $this->assertSame('t-1', $received['jwt_claims']['tenant_id']);
        $this->assertSame('t-1', AuthContext::getUser()?->tenant_id);
    }
}
