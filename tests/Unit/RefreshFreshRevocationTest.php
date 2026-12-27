<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\HybridApiTokenJwtHandler;
use StoneScriptPHP\Auth\IdentityRevocationFeed;
use StoneScriptPHP\Auth\InMemoryRefreshTokenStore;
use StoneScriptPHP\Auth\RefreshTokens\RefreshRejectedException;
use StoneScriptPHP\Auth\RefreshTokens\RefreshTokenIssuer;
use StoneScriptPHP\Auth\Routes\RefreshRoute;
use StoneScriptPHP\Auth\TokenVerifierUnavailableException;
use StoneScriptPHP\Tests\Fixtures\FakeJwt;

/**
 * Every path that turns an old refresh token into a new one asks auth for the turned-off list NOW (not the kept copy),
 * before anything is minted or marked used, and carries the original sign-in time (`auth_time`) through every rotation.
 */
final class RefreshFreshRevocationTest extends TestCase
{
    private const ID = '22222222-2222-4222-8222-222222222222';

    /** @var string|null JSON body of the list; null = auth unreachable */
    private ?string $list = '{"revoked":[]}';
    private int $fetches = 0;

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

    private function revoke(int $before): void
    {
        $this->list = json_encode(['revoked' => [['identity_id' => self::ID, 'revoked_before' => $before]]]);
    }

    private function handler(): HybridApiTokenJwtHandler
    {
        $fetch = function (string $u): ?string {
            $this->fetches++;
            return $this->list;
        };
        return new class ('https://auth.example', 'https://auth.example', '/api/auth/jwks', null, $fetch) extends HybridApiTokenJwtHandler {
            public FakeJwt $fake;
            /** @var list<array{payload: array, type: string}> */
            public array $signed = [];

            public function __construct(...$a)
            {
                parent::__construct(...$a);
                $this->fake = new FakeJwt();
            }

            public function generateToken(array $payload, ?int $expirySeconds = null, string $tokenType = 'access', string $purpose = 'authentication'): string
            {
                $this->signed[] = ['payload' => $payload, 'type' => $tokenType];
                return $this->fake->generateToken($payload, $expirySeconds, $tokenType, $purpose);
            }

            // signature checks are not under test; the turned-off list is read fresh by refusesFresh()
            public function verifyTokenStrict(string $jwt): array|false
            {
                return $this->fake->verifyToken($jwt);
            }

            public function verifyToken(string $jwt): array|false
            {
                return $this->fake->verifyToken($jwt);
            }
        };
    }

    private function refreshToken(HybridApiTokenJwtHandler $h, int $iat, array $extra = []): string
    {
        return $h->fake->generateToken(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'iat' => $iat] + $extra, 100, 'refresh');
    }

    // ---- RefreshRoute (cookie mode) ----

    public function testRouteRefusesATurnOffThatTheKeptCopyDoesNotHave(): void
    {
        $h = $this->handler();
        $signIn = time() - 100;
        // warm the kept copy: it says nobody is turned off, and stays good for 15 s
        $feed = IdentityRevocationFeed::forJwksUrl('https://auth-' . uniqid() . '.example/api/auth/jwks', null, fn () => $this->list);
        $this->assertFalse($feed->refuses(['identity_id' => self::ID, 'iat' => $signIn]));

        $this->revoke(time() - 5);
        $_COOKIE['refresh_token'] = $this->refreshToken($h, $signIn);
        $res = @(new RefreshRoute($h))->process();

        $this->assertSame(401, $res->httpStatusCode);
        $this->assertSame('invalid_grant', $res->errorCode);
        $this->assertSame([], $h->signed, 'nothing is minted for a turned-off identity');
    }

    public function testRouteRefusesTheSecondRefreshAfterTheTurnOffAndKeepsTheSignInTime(): void
    {
        $h = $this->handler();
        $signIn = time() - 100;
        $_COOKIE['refresh_token'] = $this->refreshToken($h, $signIn);

        $res = @(new RefreshRoute($h))->process();
        $this->assertSame('ok', $res->status);
        $refresh = array_values(array_filter($h->signed, fn ($s) => $s['type'] === 'refresh'))[0]['payload'];
        $this->assertSame($signIn, $refresh['auth_time'], 'the original sign-in time travels in the rotated token');

        // the rotated token is minted with a NEW iat; the turn-off happens after the first refresh
        $second = $h->fake->generateToken($refresh + ['iat' => time()], 100, 'refresh');
        $this->revoke(time() - 1);
        $h->signed = [];
        $_COOKIE['refresh_token'] = $second;
        $res = @(new RefreshRoute($h))->process();
        $this->assertSame(401, $res->httpStatusCode, 'the new iat must not hide the old sign-in time');
        $this->assertSame([], $h->signed);
    }

    public function testRouteAnswers503AndMintsNothingWhenAuthCannotBeAsked(): void
    {
        $h = $this->handler();
        $this->list = null;
        $_COOKIE['refresh_token'] = $this->refreshToken($h, time() - 100);

        $res = @(new RefreshRoute($h))->process();
        $this->assertSame(503, $res->httpStatusCode);
        $this->assertSame('token_verifier_unavailable', $res->errorCode);
        $this->assertSame([], $h->signed);
    }

    public function testRouteRefusesATokenThatNamesNobody(): void
    {
        $h = $this->handler();
        $_COOKIE['refresh_token'] = $h->fake->generateToken(['type' => 'refresh', 'iat' => time() - 10], 100, 'refresh');
        $res = @(new RefreshRoute($h))->process();
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertSame([], $h->signed);
    }

    public function testPersonTurnedOffThenOnAndSignedInAgainIsNotRefused(): void
    {
        $h = $this->handler();
        $this->revoke(time() - 50);                 // turned off 50 s ago, back on, signed in 10 s ago
        $_COOKIE['refresh_token'] = $this->refreshToken($h, time() - 10);
        $this->assertSame('ok', @(new RefreshRoute($h))->process()->status);
    }

    // ---- RefreshTokenIssuer (persisted sessions) ----

    private function issuerWith(HybridApiTokenJwtHandler $h, InMemoryRefreshTokenStore $store): RefreshTokenIssuer
    {
        return new RefreshTokenIssuer($h, $store, 900, 100000, true);
    }

    public function testIssuerRefusesATurnedOffIdentityAndDoesNotUseUpTheTokenWhenAuthIsDown(): void
    {
        $h = $this->handler();
        $store = new InMemoryRefreshTokenStore(10);
        $issuer = $this->issuerWith($h, $store);
        $signIn = time() - 100;
        $token = $this->refreshToken($h, $signIn);
        $store->store(hash('sha256', $token), self::ID, 'authentication', time() + 1000);

        // auth cannot be asked: nothing is used up
        $this->list = null;
        try {
            $issuer->refresh($token);
            $this->fail('expected the verifier to be unavailable');
        } catch (TokenVerifierUnavailableException) {
        }
        $this->assertTrue($store->exists(hash('sha256', $token)), 'the old token is still usable after a 503');
        $this->assertSame(1, $store->count());

        // auth answers, nobody is turned off: rotates and keeps the sign-in time
        $this->list = '{"revoked":[]}';
        $issued = $issuer->refresh($token);
        $payload = $h->fake->verifyToken((string) $issued->refreshToken);
        $this->assertSame($signIn, $payload['auth_time']);

        // turned off after the rotation: the successor (new iat) is refused, nothing new minted
        $this->revoke(time() - 1);
        $h->signed = [];
        $this->expectException(RefreshRejectedException::class);
        try {
            $issuer->refresh($h->fake->generateToken($payload + ['iat' => time()], 100, 'refresh'));
        } finally {
            $this->assertSame([], $h->signed);
        }
    }
}
