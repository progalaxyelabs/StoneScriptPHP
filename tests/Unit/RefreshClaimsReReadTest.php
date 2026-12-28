<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\InMemoryRefreshTokenStore;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\Auth\RefreshClaims;
use StoneScriptPHP\Auth\RefreshTokens\RefreshRejectedException;
use StoneScriptPHP\Auth\RefreshTokens\RefreshTokenIssuer;
use StoneScriptPHP\Auth\Routes\RefreshRoute;
use StoneScriptPHP\Auth\TokenExchangeService;
use StoneScriptPHP\Tests\Fixtures\FakeJwt;

/**
 * A removed or demoted member must not keep tenant and role through a refresh, however many times the token is
 * rotated: tenant and role are read again from the database (claims provider) and are never copied from the old token.
 */
final class RefreshClaimsReReadTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        RefreshTokenIssuer::configure(null);
        // RefreshRoute reads Env::get_instance(), which validates these; do not depend on another test having set them.
        $_ENV['DB_GATEWAY_URL'] ??= 'http://localhost:9000';
        $_ENV['DB_GATEWAY_PLATFORM'] ??= 'testplatform';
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

    /** @return array{payload: array, type: string} the last token of that type */
    private function last(JwtHandlerInterface $h, string $type): array
    {
        $of = array_values(array_filter($h->signed, fn ($s) => $s['type'] === $type));
        $this->assertNotEmpty($of, "a $type token was signed");
        return $of[count($of) - 1];
    }

    public function testIdentityOnlyDropsEveryTenantRolePrivilegeClaim(): void
    {
        $kept = RefreshClaims::identityOnly([
            'sub' => 'u', 'identity_id' => self::ID, 'auth_time' => 5, 'email' => 'a@b.c',
            'tenant_id' => 't', 'tenant_slug' => 's', 'tid' => 't', 'role' => 'admin', 'roles' => ['owner'],
            'role_id' => 'r', 'privileges' => ['x'], 'permissions' => ['y'], 'is_admin' => true,
        ]);
        $this->assertSame(['sub', 'identity_id', 'auth_time', 'email'], array_keys($kept));
    }

    public function testRouteWithoutProviderMintsNoTenantNoRoleAfterTwoRefreshes(): void
    {
        $h = $this->recorder();
        $token = $h->generateToken(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'tenant_id' => 't1', 'role' => 'admin', 'roles' => ['admin'], 'type' => 'refresh'], 100, 'refresh');
        $h->signed = [];

        for ($i = 0; $i < 3; $i++) {
            $_COOKIE['refresh_token'] = $token;
            $res = @(new RefreshRoute($h))->process();
            $this->assertSame('ok', $res->status, 'refresh #' . ($i + 1));
            foreach (['access', 'refresh'] as $type) {
                $p = $this->last($h, $type)['payload'];
                foreach (['tenant_id', 'role', 'roles'] as $claim) {
                    $this->assertArrayNotHasKey($claim, $p, "$type token of refresh #" . ($i + 1) . " must not carry $claim");
                }
                $this->assertSame(self::ID, $p['identity_id']);
            }
            $token = $h->generateToken($this->last($h, 'refresh')['payload'], 100, 'refresh');
        }
    }

    public function testRouteUsesTheRoleReadNowSoADemotedAdminLosesTheRole(): void
    {
        $h = $this->recorder();
        $role = 'admin';
        $provider = static function (array $old) use (&$role): array {
            return ['tenant_id' => 't1', 'roles' => [$role]];
        };
        $token = $h->generateToken(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'tenant_id' => 't1', 'roles' => ['admin'], 'type' => 'refresh'], 100, 'refresh');

        $_COOKIE['refresh_token'] = $token;
        @(new RefreshRoute($h, $provider))->process();
        $this->assertSame(['admin'], $this->last($h, 'access')['payload']['roles']);
        $token = $h->generateToken($this->last($h, 'refresh')['payload'], 100, 'refresh');

        $role = 'viewer'; // demoted between two refreshes
        $_COOKIE['refresh_token'] = $token;
        @(new RefreshRoute($h, $provider))->process();
        $this->assertSame(['viewer'], $this->last($h, 'access')['payload']['roles']);
        $this->assertSame(['viewer'], $this->last($h, 'refresh')['payload']['roles']);
    }

    public function testRouteRefusesAMemberWhoIsGone(): void
    {
        $h = $this->recorder();
        $token = $h->generateToken(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'tenant_id' => 't1', 'type' => 'refresh'], 100, 'refresh');
        $h->signed = [];
        $_COOKIE['refresh_token'] = $token;
        $res = @(new RefreshRoute($h, static fn (array $old): ?array => null))->process();
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertSame('invalid_grant', $res->errorCode);
        $this->assertSame([], $h->signed, 'nothing is minted for a removed member');
    }

    public function testRouteAnswers503WhenAccessCannotBeReadAndMintsNothing(): void
    {
        $h = $this->recorder();
        $token = $h->generateToken(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'type' => 'refresh'], 100, 'refresh');
        $h->signed = [];
        $_COOKIE['refresh_token'] = $token;
        $res = @(new RefreshRoute($h, static function (array $old): array {
            throw new \RuntimeException('tenant database down');
        }))->process();
        $this->assertSame(503, $res->httpStatusCode);
        $this->assertSame('token_verifier_unavailable', $res->errorCode);
        $this->assertSame([], $h->signed);
    }

    public function testIssuerWithoutProviderDropsTenantAndRole(): void
    {
        $h = $this->recorder();
        $issuer = new RefreshTokenIssuer($h, new InMemoryRefreshTokenStore());
        $issued = $issuer->issueSession(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'tenant_id' => 't1', 'roles' => ['admin']]);
        $out = $issuer->refresh((string) $issued->refreshToken);
        $this->assertArrayNotHasKey('tenant_id', $out->claims);
        $this->assertArrayNotHasKey('roles', $out->claims);
        $this->assertSame(self::ID, $out->claims['identity_id']);
    }

    public function testIssuerRefusesWhenTheProviderSaysTheMemberIsGone(): void
    {
        $h = $this->recorder();
        $issuer = new RefreshTokenIssuer($h, new InMemoryRefreshTokenStore(), claimsProvider: static fn (array $c): ?array => null);
        $issued = $issuer->issueSession(['user_id' => 'u1', 'sub' => 'u1', 'identity_id' => self::ID, 'tenant_id' => 't1']);
        $this->expectException(RefreshRejectedException::class);
        $issuer->refresh((string) $issued->refreshToken);
    }

    public function testExchangedTokenKeepsTheOriginalSignInTime(): void
    {
        $dir = sys_get_temp_dir() . '/ssp-exch-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        file_put_contents("$dir/k.pem", $pem);
        $signIn = time() - 3000;
        $cfg = ['private_key_path' => "$dir/k.pem", 'issuer' => 'https://api.example'];
        $svc = new TokenExchangeService();

        foreach ([[['sub' => self::ID, 'tenant_id' => 't1', 'iat' => $signIn], $signIn], [['sub' => self::ID, 'tenant_id' => 't1', 'iat' => time(), 'auth_time' => $signIn], $signIn]] as [$claims, $expect]) {
            $jwt = $svc->exchangeApiTokenWithRoles($claims, ['owner'], $cfg);
            $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
            $this->assertSame($expect, $payload['auth_time'], 'auth_time is the sign-in, not the exchange time');
            $this->assertGreaterThanOrEqual(time() - 2, $payload['iat']);
        }
        unlink("$dir/k.pem");
        rmdir($dir);
    }
}
