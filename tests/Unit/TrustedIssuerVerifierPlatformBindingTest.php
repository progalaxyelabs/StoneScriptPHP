<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\Middleware\AccessTokenMiddleware;
use StoneScriptPHP\Auth\TenantClaimPolicy;
use StoneScriptPHP\Auth\TokenClaims;
use StoneScriptPHP\Auth\TrustedIssuerVerifier;

/**
 * Platform binding of the verifier: central auth signs for every platform with one key, so a token
 * minted for other-platform must be refused by this API on EVERY route, not only gated ones.
 *
 * @covers \StoneScriptPHP\Auth\TrustedIssuerVerifier
 */
class TrustedIssuerVerifierPlatformBindingTest extends TestCase
{
    private const AUTH = 'https://auth.example.com';
    private const LOCAL = 'https://api.example.com';

    private $authKey;
    private string $authPub;
    private $localKey;
    private string $localPub;

    protected function setUp(): void
    {
        [$this->authKey, $this->authPub] = $this->keypair();
        [$this->localKey, $this->localPub] = $this->keypair();
        TenantClaimPolicy::configure('app');
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    protected function tearDown(): void
    {
        TenantClaimPolicy::configure(null);
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    /** @return array{0:\OpenSSLAsymmetricKey,1:string} */
    private function keypair(): array
    {
        $r = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        return [$r, openssl_pkey_get_details($r)['key']];
    }

    /** @param array<string,mixed> $extra */
    private function authToken(array $extra): string
    {
        return JWT::encode(
            $extra + ['iss' => self::AUTH, 'sub' => 'u1', 'type' => 'access', 'purpose' => 'authentication',
                'iat' => time(), 'exp' => time() + 900],
            $this->authKey,
            'RS256',
            'k1'
        );
    }

    /** @param array<string,mixed> $jwksExtra */
    private function verifier(array $jwksExtra = []): TrustedIssuerVerifier
    {
        return new TrustedIssuerVerifier([
            self::AUTH => ['kind' => 'jwks', 'jwks_keys' => ['k1' => new Key($this->authPub, 'RS256')]] + $jwksExtra,
            self::LOCAL => ['kind' => 'local', 'public_key' => $this->localPub],
        ]);
    }

    public function test_token_for_another_platform_is_rejected(): void
    {
        $v = $this->verifier();
        $this->assertNull($v->verify($this->authToken(['platform_code' => 'other-platform'])));
        $this->assertSame(TrustedIssuerVerifier::REJECT_PLATFORM, $v->lastRejection());
    }

    public function test_token_for_this_platform_passes(): void
    {
        $v = $this->verifier();
        $claims = $v->verify($this->authToken(['platform_code' => 'app']));
        $this->assertSame('u1', $claims['sub']);
        $this->assertSame('', $v->lastRejection());
    }

    public function test_central_token_without_platform_claim_is_rejected(): void
    {
        $this->assertNull($this->verifier()->verify($this->authToken([])));
        $this->assertNull($this->verifier()->verify($this->authToken(['platform_code' => ''])));
        $this->assertNull($this->verifier()->verify($this->authToken(['platform_code' => ['app']])));
    }

    public function test_unconfigured_platform_accepts_no_central_token(): void
    {
        TenantClaimPolicy::configure('');
        $this->assertNull($this->verifier()->verify($this->authToken(['platform_code' => 'app'])));
    }

    public function test_explicit_platform_codes_are_the_allow_list(): void
    {
        $v = $this->verifier(['platform_codes' => ['app', 'app-crm', 'app-admin']]);
        $this->assertIsArray($v->verify($this->authToken(['platform_code' => 'app-crm'])));
        $this->assertIsArray($v->verify($this->authToken(['platform_code' => 'app-admin'])));
        $this->assertNull($v->verify($this->authToken(['platform_code' => 'other-platform'])));
    }

    public function test_invalid_platform_codes_config_is_refused_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->verifier(['platform_codes' => []]);
    }

    public function test_local_token_without_claim_passes_but_foreign_claim_is_rejected(): void
    {
        $v = $this->verifier();
        $mint = fn(array $c) => JWT::encode($c + ['iss' => self::LOCAL, 'sub' => 'l1', 'iat' => time(), 'exp' => time() + 900], $this->localKey, 'RS256');
        $this->assertIsArray($v->verify($mint([])));
        $this->assertIsArray($v->verify($mint(['platform_code' => 'app'])));
        $this->assertNull($v->verify($mint(['platform_code' => 'other-platform'])));
    }

    public function test_middleware_answers_401_with_a_clear_reason_on_any_route(): void
    {
        $mw = new AccessTokenMiddleware($this->verifier());
        $route = ['access' => 'authentication', 'group' => 'anything', 'token_type' => 'access'];

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->authToken(['platform_code' => 'other-platform']);
        $res = $mw->handle(['route' => $route], fn($r) => null);
        $this->assertNotNull($res);
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertStringContainsString('another platform', $res->message);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->authToken(['platform_code' => 'app']);
        $reached = false;
        $mw->handle(['route' => $route], function ($r) use (&$reached) { $reached = true; return null; });
        $this->assertTrue($reached);
    }

    public function test_local_token_naming_a_platform_is_rejected_when_no_platform_code_is_configured(): void
    {
        TenantClaimPolicy::configure('');
        $v = $this->verifier();
        $mint = fn(array $c) => JWT::encode($c + ['iss' => self::LOCAL, 'sub' => 'l1', 'iat' => time(), 'exp' => time() + 900], $this->localKey, 'RS256');
        $this->assertNull($v->verify($mint(['platform_code' => 'other-platform'])));
        $this->assertIsArray($v->verify($mint([])));
    }

    public function test_single_token_middleware_refuses_another_platform_with_401(): void
    {
        $mw = new \StoneScriptPHP\Auth\Middleware\SingleTokenMiddleware($this->verifier());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->authToken(['platform_code' => 'other-platform']);
        $res = $mw->handle(['route' => ['access' => 'authentication', 'token_type' => 'access']], fn($r) => null);
        $this->assertNotNull($res);
        $this->assertSame(401, $res->httpStatusCode);
    }

    public function test_refresh_middleware_refuses_a_refresh_token_of_another_platform_with_401(): void
    {
        $verifier = $this->verifier();
        $store = $this->createMock(\StoneScriptPHP\Auth\RefreshTokenStore::class);
        $store->method('exists')->willReturn(true);
        $mw = new \StoneScriptPHP\Auth\Middleware\RefreshTokenMiddleware($verifier, $store);
        $mint = fn(string $pc) => $this->authToken(['platform_code' => $pc, 'type' => 'refresh', 'purpose' => 'authentication']);
        $route = ['access' => 'authentication', 'token_type' => 'refresh'];

        $res = $mw->handle(['route' => $route, 'body' => ['refresh_token' => $mint('other-platform')]], fn($r) => null);
        $this->assertNotNull($res);
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertStringContainsString('another platform', $res->message);

        $reached = false;
        $mw->handle(['route' => $route, 'body' => ['refresh_token' => $mint('app')]], function ($r) use (&$reached) { $reached = true; return null; });
        $this->assertTrue($reached);
    }

    public function test_validate_jwt_middleware_refuses_another_platform_with_401(): void
    {
        $handler = $this->createMock(\StoneScriptPHP\Auth\JwtHandlerInterface::class);
        $handler->method('verifyToken')->willReturn(['sub' => 'u', 'platform_code' => 'other-platform']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $res = (new \StoneScriptPHP\Auth\Middleware\ValidateJwtMiddleware($handler))->handle([], fn($r) => null);
        $this->assertSame(401, $res->httpStatusCode);
    }
}
