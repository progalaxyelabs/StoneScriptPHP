<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\HybridApiTokenJwtHandler;
use StoneScriptPHP\Auth\RsaJwtHandler;
use StoneScriptPHP\Env;

/**
 * Tests for HybridApiTokenJwtHandler — the API-token-model JWT validator.
 *
 * Validates that:
 *   1. A platform-minted API TOKEN (signed with the platform's RSA key) is accepted.
 *   2. An auth-token-shaped token signed with a WRONG key is rejected (returns false).
 *   3. Token GENERATION delegates to the platform RSA handler (same as RsaJwtHandler).
 *   4. JWT_ISSUER fail-loud: generateToken() throws when JWT_ISSUER is unset.
 *
 * JWKS fallback (for auth-service auth tokens) is not tested here because it requires a
 * live JWKS endpoint. The JWKS code path is exercised in integration tests.
 *
 * @covers \StoneScriptPHP\Auth\HybridApiTokenJwtHandler
 * @covers \StoneScriptPHP\Auth\RsaJwtHandler
 */
class HybridApiTokenJwtHandlerTest extends TestCase
{
    private string $testKeysDir;
    private string $testPrivateKey;
    private string $testPublicKey;
    private Env $env;

    /**
     * Env vars this test process-wide putenv()'d because they were empty on
     * entry. Tracked so tearDown() can putenv()-unset exactly what setUp()
     * set. Without this, putenv() leaks for the rest of the single-process
     * PHPUnit run (no process isolation) and silently flips env-gated skip
     * guards in unrelated tests (e.g. DatabaseTest, MigrationsTest) that run
     * later alphabetically.
     */
    private array $envVarsSetByThisTest = [];

    protected function setUp(): void
    {
        $this->setEnvIfEmpty('DB_GATEWAY_URL', 'http://localhost:9000');
        $this->setEnvIfEmpty('DB_GATEWAY_PLATFORM', 'test-platform');

        // Reset Env singleton so our env changes take effect.
        $ref = new \ReflectionClass(Env::class);
        $prop = $ref->getProperty('_instance');
        $prop->setValue(null, null);

        $this->env = Env::get_instance();

        // Generate a fresh RSA keypair for each test.
        $this->testKeysDir    = sys_get_temp_dir() . '/ssp-hybrid-test-' . getmypid();
        $this->testPrivateKey = $this->testKeysDir . '/private.pem';
        $this->testPublicKey  = $this->testKeysDir . '/public.pem';
        mkdir($this->testKeysDir, 0755, true);

        $res = openssl_pkey_new([
            'digest_alg'       => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($res, $privateKeyPem);
        file_put_contents($this->testPrivateKey, $privateKeyPem);
        $pubKeyDetails = openssl_pkey_get_details($res);
        file_put_contents($this->testPublicKey, $pubKeyDetails['key']);

        $this->env->JWT_PRIVATE_KEY_PATH      = $this->testPrivateKey;
        $this->env->JWT_PUBLIC_KEY_PATH       = $this->testPublicKey;
        $this->env->JWT_ISSUER                = 'https://api.testplatform.example.com';
        $this->env->JWT_PRIVATE_KEY_PASSPHRASE = null;
        $this->env->JWT_ACCESS_TOKEN_EXPIRY   = 3600;
        $this->env->JWT_REFRESH_TOKEN_EXPIRY  = 15552000;

        // Nobody is turned off (the handler reads this list for every token it accepts).
        \StoneScriptPHP\Tests\Support\RevocationFixture::seedEmpty('http://auth.unreachable:9999');
        \StoneScriptPHP\Tests\Support\RevocationFixture::seedEmpty('http://192.0.2.1:9999');

        // Prevent server-side request vars from being absent in CLI.
        $_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $_SERVER['REQUEST_URI']    = $_SERVER['REQUEST_URI']    ?? '/';
    }

    protected function tearDown(): void
    {
        @unlink($this->testPrivateKey);
        @unlink($this->testPublicKey);
        @rmdir($this->testKeysDir);

        // Undo only the putenv() calls this test made — restores the
        // process env to how it was before setUp() ran.
        foreach ($this->envVarsSetByThisTest as $name) {
            putenv($name);
            unset($_ENV[$name]);
        }
        $this->envVarsSetByThisTest = [];
    }

    /**
     * putenv() a placeholder only if $name is currently empty/unset, and
     * remember it so tearDown() can undo exactly this test's leakage.
     */
    private function setEnvIfEmpty(string $name, string $value): void
    {
        if (empty(getenv($name))) {
            putenv("{$name}={$value}");
            $this->envVarsSetByThisTest[] = $name;
        }
    }

    // ── Platform API-token validation (RSA path) ─────────────────────────────────

    /**
     * An API token minted by the platform's RSA key MUST be accepted by HybridApiTokenJwtHandler.
     *
     * This is the load-bearing scenario: `Application::run()` in external mode now
     * defaults to HybridApiTokenJwtHandler. When the exchange route mints an API token with the
     * platform key, subsequent business-route requests carry that API token — and HybridApiTokenJwtHandler
     * must validate it via the RSA path.
     */
    public function test_platform_api_token_validates_via_rsa_path(): void
    {
        $rsaHandler = new RsaJwtHandler();
        $apiToken = $rsaHandler->generateToken([
            'identity_id' => 'id-abc',
            'tenant_id'   => 'tenant-xyz',
            'role_id'     => 'owner',
        ]);

        $hybrid = new HybridApiTokenJwtHandler(
            authServiceUrl: 'http://auth.unreachable:9999',  // JWKS never reached
            authIssuer:     'https://auth.unreachable.example.com'
        );

        $claims = $hybrid->verifyToken($apiToken);

        $this->assertIsArray($claims, 'Platform API token should validate via RSA path');
        $this->assertSame('id-abc', $claims['identity_id']);
        $this->assertSame('tenant-xyz', $claims['tenant_id']);
        $this->assertSame('owner', $claims['role_id']);
        // Standard JWT fields are stripped by RsaJwtHandler::verifyToken()
        $this->assertArrayNotHasKey('iss', $claims);
        $this->assertArrayNotHasKey('exp', $claims);
    }

    /** The turned-off list decides over this API's own tokens too; an unreadable list never lets one through. */
    public function test_own_token_of_a_turned_off_identity_is_refused(): void
    {
        $token = (new RsaJwtHandler())->generateToken(['identity_id' => 'ID-off', 'tenant_id' => 't1', 'role_id' => 'owner']);
        $asked = [];
        $handler = function (?int $cutOff) use (&$asked): HybridApiTokenJwtHandler {
            $url = 'https://auth-' . bin2hex(random_bytes(4)) . '.example.com';
            return new HybridApiTokenJwtHandler($url, $url, feedFetcher: function (string $u) use ($cutOff, &$asked): ?string {
                $asked[] = $u;
                return $cutOff === null ? null : json_encode(['revoked' => [['identity_id' => 'id-off', 'revoked_before' => $cutOff]]]);
            });
        };

        $this->assertFalse($handler(time() + 1)->verifyTokenStrict($token), 'issued before the cut-off');
        $this->assertStringEndsWith('.example.com/api/auth/revocations', $asked[0]);
        $this->assertIsArray($handler(time() - 60)->verifyTokenStrict($token), 'issued after the cut-off (turned on again)');
        $this->assertFalse($handler(null)->verifyToken($token), 'list unreadable');
        $this->expectException(\StoneScriptPHP\Auth\TokenVerifierUnavailableException::class);
        $handler(null)->verifyTokenStrict($token);
    }

    /**
     * A token signed by a different (unknown) key MUST be rejected.
     *
     * This guards against accepting tokens from a third-party or a rotated key.
     */
    public function test_token_signed_by_wrong_key_returns_false(): void
    {
        // Generate a DIFFERENT keypair — simulates a foreign or rotated key.
        $foreignKeysDir = sys_get_temp_dir() . '/ssp-foreign-' . getmypid();
        mkdir($foreignKeysDir, 0755, true);
        $foreignPriv = $foreignKeysDir . '/private.pem';

        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $foreignPrivPem);
        file_put_contents($foreignPriv, $foreignPrivPem);

        // Temporarily swap the env key path to sign with the foreign key.
        $this->env->JWT_PRIVATE_KEY_PATH = $foreignPriv;
        $foreignRsa = new RsaJwtHandler();
        $foreignToken = $foreignRsa->generateToken(['identity_id' => 'id-foreign']);

        // Restore platform key.
        $this->env->JWT_PRIVATE_KEY_PATH = $this->testPrivateKey;

        $hybrid = new HybridApiTokenJwtHandler(
            authServiceUrl: 'http://auth.unreachable:9999',
            authIssuer:     'https://auth.unreachable.example.com'
        );

        // RSA path fails (wrong key) → JWKS path also fails (wrong server/issuer) → false
        $result = $hybrid->verifyToken($foreignToken);
        $this->assertFalse($result, 'Token signed by a foreign key should be rejected');

        @unlink($foreignPriv);
        @rmdir($foreignKeysDir);
    }

    // ── Token generation delegates to RsaJwtHandler ─────────────────────────────

    /**
     * HybridApiTokenJwtHandler::generateToken() should produce the same API token as RsaJwtHandler.
     */
    public function test_generate_token_produces_rsa_signed_api_token(): void
    {
        $hybrid = new HybridApiTokenJwtHandler(
            authServiceUrl: 'http://auth.unreachable:9999',
            authIssuer:     'https://auth.unreachable.example.com'
        );

        $payload = ['identity_id' => 'id-1', 'tenant_id' => 'tenant-1', 'role_id' => 'owner'];
        $apiToken = $hybrid->generateToken($payload, 3600);

        // Verify the API token with the same handler's RSA verifier.
        $claims = $hybrid->verifyToken($apiToken);

        $this->assertIsArray($claims);
        $this->assertSame('id-1', $claims['identity_id']);
        $this->assertSame('tenant-1', $claims['tenant_id']);
        $this->assertSame('owner', $claims['role_id']);
    }

    // ── JWT_ISSUER fail-loud (Defect 4) ─────────────────────────────────────────

    /**
     * RsaJwtHandler::generateToken() MUST throw when JWT_ISSUER is empty string.
     *
     * The old behaviour (default to 'example.com') silently produced API tokens with a wrong
     * issuer, causing intermittent 401 errors that were hard to diagnose. Fail-loud
     * catches the misconfiguration at the first mint attempt.
     *
     * Env::$JWT_ISSUER is typed `string` (not nullable), so we test with empty string
     * which is the new default (was 'example.com', changed in v5.4.0).
     */
    public function test_rsa_generate_token_throws_when_jwt_issuer_is_empty_string(): void
    {
        $this->env->JWT_ISSUER = '';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/JWT_ISSUER/i');

        $handler = new RsaJwtHandler();
        $handler->generateToken(['identity_id' => 'id-1']);
    }

    /**
     * RsaJwtHandler::verifyToken() with empty JWT_ISSUER should still work
     * (skip issuer check rather than throw — safe fallback for the RSA-then-JWKS chain).
     */
    public function test_rsa_verify_token_with_empty_jwt_issuer_skips_issuer_check(): void
    {
        // First mint a token with JWT_ISSUER set.
        $handler = new RsaJwtHandler();
        $token = $handler->generateToken(['identity_id' => 'id-1']);

        // Then clear JWT_ISSUER — verifyToken should still succeed (skip check, not throw).
        $this->env->JWT_ISSUER = '';
        $result = $handler->verifyToken($token);

        $this->assertIsArray($result, 'verifyToken should succeed even with empty JWT_ISSUER (skip check)');
        $this->assertSame('id-1', $result['identity_id']);
    }

    // ── Hybrid passes through invalid tokens cleanly ────────────────────────────

    /**
     * A completely invalid JWT (malformed) should return false — not throw.
     */
    public function test_invalid_jwt_returns_false(): void
    {
        $hybrid = new HybridApiTokenJwtHandler(
            authServiceUrl: 'http://auth.unreachable:9999',
            authIssuer:     'https://auth.unreachable.example.com'
        );

        $result = $hybrid->verifyToken('not.a.valid.jwt.at.all');
        $this->assertFalse($result);
    }

    // ── Expired platform token must not attempt the JWKS fallback ──

    /**
     * An EXPIRED platform API token (iss = this platform's own JWT_ISSUER) must
     * be rejected WITHOUT falling through to the JWKS handler. Regression test
     * for the "JWT validation failed: Unknown issuer '<platform>'" log-noise
     * bug: every access-token expiry — the single most common
     * auth event in production — used to fall through from a definitively-
     * expired RSA check into a JWKS validator that could never accept a
     * self-issued token, logging a misleading "Unknown issuer" line that
     * masked the real (and already correctly diagnosed) expiry reason.
     *
     * Proven here via the auth-service URL: it points at a bogus host that
     * would hang/DNS-fail if ever actually contacted. If verifyToken() still
     * returns false promptly (rather than timing out trying to reach it),
     * the short-circuit is doing its job.
     */
    public function test_expired_platform_token_short_circuits_without_jwks_fallback(): void
    {
        $rsaHandler = new RsaJwtHandler();
        $expiredToken = $rsaHandler->generateToken(
            ['identity_id' => 'id-abc', 'tenant_id' => 'tenant-xyz'],
            -10 // already expired 10 seconds ago
        );

        $hybrid = new HybridApiTokenJwtHandler(
            // A non-routable address (TEST-NET-1, RFC 5737) — if the JWKS
            // fallback were ever attempted, this would hang until a connection
            // timeout instead of returning promptly.
            authServiceUrl: 'http://192.0.2.1:9999',
            authIssuer:     'https://auth.unreachable.example.com'
        );

        $start = microtime(true);
        $result = $hybrid->verifyToken($expiredToken);
        $elapsed = microtime(true) - $start;

        $this->assertFalse($result, 'Expired platform token must be rejected');
        $this->assertLessThan(
            2.0,
            $elapsed,
            'verifyToken() took too long — looks like it attempted the JWKS network fallback ' .
            'for a token that self-identifies as this platform\'s own issuer'
        );
    }

    // ── Tenant claims (TenantClaimPolicy) ─────────────────────────────────────────

    /** Replace the JWKS verifier with one that accepts any token and returns $claims. */
    private function hybridWithAuthServiceClaims(array $claims): HybridApiTokenJwtHandler
    {
        $hybrid = new HybridApiTokenJwtHandler(
            authServiceUrl: 'http://auth.unreachable:9999',
            authIssuer:     'https://auth.example.test'
        );
        $fake = new class ($claims) implements \StoneScriptPHP\Auth\JwtHandlerInterface {
            public function __construct(private array $claims) {}
            public function generateToken(array $payload, int $expiryDays = 30): string { return ''; }
            public function verifyToken(string $token): array|false { return $this->claims; }
        };
        $prop = new \ReflectionProperty(HybridApiTokenJwtHandler::class, 'authServiceHandler');
        $prop->setValue($hybrid, $fake);
        return $hybrid;
    }

    private function unsignedTokenWithIssuer(string $iss): string
    {
        $b64 = static fn (array $a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
        return $b64(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $b64(['iss' => $iss]) . '.sig';
    }

    /**
     * An auth-service identity token that names a tenant must not choose the tenant on this API: only this API's
     * own token (issued after its membership check) may. Covers both JWKS branches (foreign iss peeked, and the
     * fallback after the local key rejected it).
     */
    public function test_auth_service_token_never_carries_a_tenant(): void
    {
        \StoneScriptPHP\Auth\TenantClaimPolicy::configure('platform-a');
        try {
            $hybrid = $this->hybridWithAuthServiceClaims([
                'identity_id' => 'id-x', 'email' => 'x@example.test', 'platform_code' => 'platform-a',
                'tenant_id' => 'victim-tenant', 'tenant_slug' => 'victim',
            ]);
            foreach ([$this->unsignedTokenWithIssuer('https://auth.example.test'), 'not.a.jwt'] as $token) {
                $claims = $hybrid->verifyToken($token);
                $this->assertIsArray($claims, 'the identity itself is still valid');
                $this->assertSame('id-x', $claims['identity_id']);
                $this->assertArrayNotHasKey('tenant_id', $claims);
                $this->assertArrayNotHasKey('tenant_slug', $claims);
                $this->assertNull(\StoneScriptPHP\Auth\AuthenticatedUser::fromPayload($claims)->tenant_id);
            }
        } finally {
            \StoneScriptPHP\Auth\TenantClaimPolicy::configure(null);
        }
    }

    public function test_own_api_token_keeps_tenant_for_own_platform_and_loses_it_for_another(): void
    {
        $rsa = new RsaJwtHandler();
        $own = $rsa->generateToken(['identity_id' => 'id-1', 'tenant_id' => 't-1', 'platform_code' => 'platform-a']);
        $other = $rsa->generateToken(['identity_id' => 'id-1', 'tenant_id' => 't-1', 'platform_code' => 'platform-b']);
        $hybrid = new HybridApiTokenJwtHandler('http://auth.unreachable:9999', 'https://auth.unreachable.example.com');

        \StoneScriptPHP\Auth\TenantClaimPolicy::configure('platform-a');
        try {
            $this->assertSame('t-1', $hybrid->verifyToken($own)['tenant_id']);
            $claims = $hybrid->verifyToken($other);
            $this->assertIsArray($claims);
            $this->assertArrayNotHasKey('tenant_id', $claims);
        } finally {
            \StoneScriptPHP\Auth\TenantClaimPolicy::configure(null);
        }
    }
}
