<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\HybridApiTokenJwtHandler;
use StoneScriptPHP\Auth\IdentityRevocationFeed;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\Auth\RefreshTokens\RefreshTokenIssuer;
use StoneScriptPHP\Auth\Routes\RefreshRoute;
use StoneScriptPHP\Auth\TokenVerifierUnavailableException;
use StoneScriptPHP\Tests\Fixtures\FakeJwt;

/**
 * The cookie refresh keeps the identity and tenant claims in the rotated refresh token, so a turned-off identity is
 * still caught on the next refresh; the tenant token exchange reads the turned-off list fresh.
 */
final class RefreshKeepsIdentityTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        RefreshTokenIssuer::configure(null);
        $_SERVER['HTTP_HOST'] = 'api.example.test';
        $_SERVER['HTTPS'] = 'on';
        $_COOKIE = ['csrf_token' => 'c1'];
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'c1';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['HTTPS'], $_SERVER['HTTP_X_CSRF_TOKEN']);
        $_COOKIE = [];
    }

    /** Records every token it signs; verifies with FakeJwt. */
    private function recorder(): JwtHandlerInterface
    {
        return new class implements JwtHandlerInterface {
            public FakeJwt $fake;
            /** @var list<array{payload: array, type: string}> */
            public array $signed = [];

            public function __construct()
            {
                $this->fake = new FakeJwt();
            }

            public function generateToken(array $payload, ?int $expirySeconds = null, string $tokenType = 'access', string $purpose = 'authentication'): string
            {
                $this->signed[] = ['payload' => $payload, 'type' => $tokenType];
                return $this->fake->generateToken($payload, $expirySeconds, $tokenType, $purpose);
            }

            public function verifyToken(string $token, bool $verifyIssuer = true): array|false
            {
                return $this->fake->verifyToken($token, $verifyIssuer);
            }
        };
    }

    public function testRotatedRefreshTokenKeepsIdentityButNotTenantClaimsAcrossTwoRefreshes(): void
    {
        $h = $this->recorder();
        $token = $h->generateToken(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'tenant_id' => 't1', 'type' => 'refresh'], 100, 'refresh');
        $h->signed = [];

        for ($i = 0; $i < 2; $i++) {
            $_COOKIE['refresh_token'] = $token;
            $res = @(new RefreshRoute($h))->process();
            $this->assertSame('ok', $res->status);
            $refresh = array_values(array_filter($h->signed, fn ($s) => $s['type'] === 'refresh'));
            $token = $h->generateToken($refresh[count($refresh) - 1]['payload'], 100, 'refresh');
            $this->assertSame(self::ID, $refresh[count($refresh) - 1]['payload']['identity_id'], "refresh #" . ($i + 1));
            // 19.0.0: what the person may do is read again, never copied (see RefreshClaimsReReadTest).
            $this->assertArrayNotHasKey('tenant_id', $refresh[count($refresh) - 1]['payload']);
        }
    }

    public function testRefreshTokenWithoutIdentityIsRefusedWhenTheTurnedOffListIsChecked(): void
    {
        $handler = new class ('https://auth.example', 'https://auth.example', '/api/auth/jwks', null, fn (string $u) => '{"revoked":[]}') extends HybridApiTokenJwtHandler {
            public array $claims = [];

            public function generateToken(array $payload, ?int $expirySeconds = null, string $tokenType = 'access', string $purpose = 'authentication'): string
            {
                return 'signed-' . $tokenType;
            }

            public function verifyTokenStrict(string $jwt): array|false
            {
                return $this->claims;
            }
        };
        $fake = new FakeJwt();
        $handler->claims = ['user_id' => 'u1', 'sub' => 'u1', 'type' => 'refresh'];
        $_COOKIE['refresh_token'] = $fake->generateToken($handler->claims, 100, 'refresh');
        $res = @(new RefreshRoute($handler))->process();
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertSame('invalid_grant', $res->errorCode);

        // with its identity the same token gets through to the rotation
        $handler->claims = ['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'type' => 'refresh'];
        $_COOKIE['refresh_token'] = $fake->generateToken($handler->claims, 100, 'refresh');
        $this->assertNotSame(401, @(new RefreshRoute($handler))->process()->httpStatusCode);
    }

    public function testFreshReadSeesATurnOffThatTheKeptCopyDoesNot(): void
    {
        $list = '{"revoked":[]}';
        $fetches = 0;
        $feed = new IdentityRevocationFeed('https://auth.example/' . uniqid('t', true) . '/revocations', null, 600, 600, function () use (&$list, &$fetches) {
            $fetches++;
            return $list;
        });
        $claims = ['identity_id' => self::ID, 'iat' => time() - 30];

        $this->assertFalse($feed->refuses($claims));
        $list = json_encode(['revoked' => [['identity_id' => self::ID, 'revoked_before' => time() - 5]]]);
        $this->assertFalse($feed->refuses($claims), 'the kept copy is still the old list');
        $this->assertTrue($feed->refusesFresh($claims), 'the exchange must read the list now');
        $this->assertSame(2, $fetches);
    }

    public function testFreshReadThatCannotReadTheListIsUnavailableNotAllowed(): void
    {
        $feed = new IdentityRevocationFeed('https://auth.example/api/auth/revocations', null, 600, 600, fn () => null);
        $this->expectException(TokenVerifierUnavailableException::class);
        $feed->refusesFresh(['identity_id' => self::ID, 'iat' => time()]);
    }
}
