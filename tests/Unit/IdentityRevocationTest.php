<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\IdentityRevocationFeed;
use StoneScriptPHP\Auth\Middleware\AccessTokenMiddleware;
use StoneScriptPHP\Auth\Middleware\RefreshTokenMiddleware;
use StoneScriptPHP\Auth\InMemoryRefreshTokenStore;
use StoneScriptPHP\Auth\TenantClaimPolicy;
use StoneScriptPHP\Auth\TokenExchangeException;
use StoneScriptPHP\Auth\TokenExchangeService;
use StoneScriptPHP\Auth\TokenVerifierUnavailableException;
use StoneScriptPHP\Auth\TrustedIssuerVerifier;

/**
 * A turned-off identity: tokens issued before the cut-off are refused by the verifier and by the identity-token
 * exchange, an unreadable list never means "nobody is revoked".
 *
 * @covers \StoneScriptPHP\Auth\IdentityRevocationFeed
 * @covers \StoneScriptPHP\Auth\TrustedIssuerVerifier
 * @covers \StoneScriptPHP\Auth\TokenExchangeService
 */
class IdentityRevocationTest extends TestCase
{
    private const AUTH = 'https://auth.example.com';
    private const LOCAL = 'https://api.example.com';
    private const ME = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '22222222-2222-4222-8222-222222222222';

    private $authKey;
    private string $authPub;
    private $localKey;
    private string $localPub;
    private string $dir;
    private string $url;
    /** @var string|null body served by the fake auth service; null = auth is down */
    private ?string $body = null;
    private int $fetches = 0;

    protected function setUp(): void
    {
        foreach (['auth', 'local'] as $n) {
            $r = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $this->{$n . 'Key'} = $r;
            $this->{$n . 'Pub'} = openssl_pkey_get_details($r)['key'];
        }
        TenantClaimPolicy::configure('app');
        $this->dir = sys_get_temp_dir() . '/revtest-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        // a unique URL per test: the file cache is keyed by it
        $this->url = 'https://auth.' . bin2hex(random_bytes(4)) . '.example/api/auth/jwks';
        $this->serve([[self::ME, time() - 60]]);
        $this->fetches = 0;
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    protected function tearDown(): void
    {
        TenantClaimPolicy::configure(null);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    /** @param list<array{0:string,1:int}> $rows */
    private function serve(array $rows): void
    {
        $this->body = json_encode(['revoked' => array_map(fn($r) => ['identity_id' => $r[0], 'revoked_before' => $r[1]], $rows)]);
    }

    private function fetcher(): callable
    {
        return function (string $url): ?string {
            $this->fetches++;
            $this->assertStringEndsWith('/api/auth/revocations', $url);
            return $this->body;
        };
    }

    private function verifier(): TrustedIssuerVerifier
    {
        return new TrustedIssuerVerifier([
            self::AUTH => ['kind' => 'jwks', 'jwks_url' => $this->url, 'jwks_keys' => ['k1' => new Key($this->authPub, 'RS256')]],
            self::LOCAL => ['kind' => 'local', 'public_key' => $this->localPub],
        ], $this->dir, $this->fetcher());
    }

    private function central(string $id, int $iat): string
    {
        return JWT::encode(['iss' => self::AUTH, 'sub' => $id, 'platform_code' => 'app', 'type' => 'access',
            'purpose' => 'authentication', 'iat' => $iat, 'exp' => time() + 900], $this->authKey, 'RS256', 'k1');
    }

    private function tenant(string $id, ?int $iat): string
    {
        $c = ['iss' => self::LOCAL, 'identity_id' => $id, 'sub' => $id, 'platform_code' => 'app', 'type' => 'access',
            'purpose' => 'authorization', 'exp' => time() + 3600];
        if ($iat !== null) {
            $c['iat'] = $iat;
        }
        return JWT::encode($c, $this->localKey, 'RS256');
    }

    public function test_central_token_issued_before_the_turn_off_is_refused(): void
    {
        $v = $this->verifier();
        $this->assertNull($v->verify($this->central(self::ME, time() - 120)));
        $this->assertSame(TrustedIssuerVerifier::REJECT_REVOKED, $v->lastRejection());
    }

    public function test_tenant_token_of_a_turned_off_identity_is_refused(): void
    {
        $v = $this->verifier();
        $this->assertNull($v->verify($this->tenant(self::ME, time() - 120)));
        $this->assertSame(TrustedIssuerVerifier::REJECT_REVOKED, $v->lastRejection());
    }

    public function test_token_issued_after_the_cut_off_passes_after_a_turn_on(): void
    {
        $this->assertIsArray($this->verifier()->verify($this->central(self::ME, time())));
    }

    public function test_other_identities_are_not_affected(): void
    {
        $v = $this->verifier();
        $this->assertIsArray($v->verify($this->central(self::OTHER, time() - 120)));
        $this->assertIsArray($v->verify($this->tenant(self::OTHER, time() - 120)));
        $this->assertSame('', $v->lastRejection());
    }

    public function test_a_listed_identitys_token_without_iat_is_refused(): void
    {
        $this->assertNull($this->verifier()->verify($this->tenant(self::ME, null)));
    }

    public function test_unreadable_list_without_a_copy_refuses_the_token_and_never_lets_it_through(): void
    {
        $this->body = null;
        $v = $this->verifier();
        $this->assertNull($v->verify($this->central(self::OTHER, time())));
        $this->expectException(TokenVerifierUnavailableException::class);
        $v->verifyStrict($this->central(self::OTHER, time()));
    }

    public function test_malformed_list_is_unreadable_not_empty(): void
    {
        $this->body = json_encode(['revoked' => [['identity_id' => self::ME]]]);
        $this->expectException(TokenVerifierUnavailableException::class);
        $this->verifier()->verifyStrict($this->central(self::OTHER, time()));
    }

    public function test_the_list_is_cached_between_requests(): void
    {
        $this->verifier()->verify($this->central(self::OTHER, time()));
        $this->verifier()->verify($this->central(self::OTHER, time()));
        $this->assertSame(1, $this->fetches, 'a second verifier (next request) reads the file copy');
    }

    public function test_last_good_copy_serves_a_short_outage(): void
    {
        $this->copyOnDisk(300);
        $this->body = null;
        $this->assertTrue($this->feed()->isRevoked(self::ME, time() - 120), 'copy used while auth is down, still revoked');
        $this->assertFalse($this->feed()->isRevoked(self::OTHER, time()));
        $this->assertSame(1, $this->fetches, 'the second request does not wait for auth again');
        $kept = json_decode((string) file_get_contents($this->copyPath()), true);
        $this->assertSame([self::ME => $kept['list'][self::ME]], $kept['list'], 'a failed read keeps the last good list');
        $this->assertGreaterThan(290, time() - $kept['at'], 'and does not make it look fresh');
    }

    public function test_while_one_request_asks_auth_the_others_use_the_copy_and_do_not_wait(): void
    {
        $this->copyOnDisk(300);
        $busy = fopen($this->copyPath() . '.lock', 'c');
        $this->assertTrue(flock($busy, LOCK_EX));
        try {
            $this->assertTrue($this->feed()->isRevoked(self::ME, time() - 120));
        } finally {
            fclose($busy);
        }
        $this->assertSame(0, $this->fetches);
    }

    public function test_without_a_copy_the_wait_for_another_request_is_limited(): void
    {
        $busy = fopen($this->copyPath() . '.lock', 'c');
        $this->assertTrue(flock($busy, LOCK_EX));
        $start = microtime(true);
        try {
            (new IdentityRevocationFeed(substr($this->url, 0, -4) . 'revocations', $this->dir, fetcher: $this->fetcher(), timeoutSeconds: 0))
                ->isRevoked(self::OTHER, time());
            $this->fail('no list: must not answer');
        } catch (TokenVerifierUnavailableException) {
            $this->assertLessThan(3, microtime(true) - $start);
            $this->assertSame(0, $this->fetches);
        } finally {
            fclose($busy);
        }
    }

    /** The real HTTP read: only a 200 with a whole list counts. */
    public function test_reads_the_list_over_http(): void
    {
        $router = $this->dir . '/router.php';
        file_put_contents($router, '<?php $s = (int) substr($_SERVER["REQUEST_URI"], 1); http_response_code($s);'
            . 'echo json_encode(["revoked" => [["identity_id" => "' . self::ME . '", "revoked_before" => ' . time() . ']]]);');
        $port = random_int(20000, 60000);
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
                usleep(50_000);
            }
            $this->assertNotFalse($up, 'test server did not start');
            fclose($up);
            $feed = fn(int $status) => new IdentityRevocationFeed("http://127.0.0.1:$port/$status", $this->dir);
            $this->assertTrue($feed(200)->isRevoked(self::ME, time() - 120));
            foreach ([404, 500] as $status) {
                try {
                    $feed($status)->isRevoked(self::OTHER, time());
                    $this->fail("a $status answer is not a list");
                } catch (TokenVerifierUnavailableException) {
                }
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function feed(): IdentityRevocationFeed
    {
        $feed = IdentityRevocationFeed::forJwksUrl($this->url, $this->dir, $this->fetcher());
        $this->assertNotNull($feed);
        return $feed;
    }

    private function copyPath(): string
    {
        return $this->dir . '/identity-revocations-' . md5(substr($this->url, 0, -4) . 'revocations') . '.json';
    }

    private function copyOnDisk(int $ageSeconds): void
    {
        file_put_contents($this->copyPath(), json_encode(['at' => time() - $ageSeconds, 'list' => [self::ME => time() - 60]]));
    }

    public function test_a_failed_read_is_not_repeated_on_every_request(): void
    {
        $this->body = null;
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->feed()->isRevoked(self::OTHER, time());
                $this->fail('no list was ever read: must not answer');
            } catch (TokenVerifierUnavailableException) {
            }
        }
        $this->assertSame(1, $this->fetches);
    }

    public function test_a_copy_dated_in_the_future_is_not_believed(): void
    {
        file_put_contents($this->copyPath(), json_encode(['at' => time() + 86400, 'list' => []]));
        $this->assertTrue($this->feed()->isRevoked(self::ME, time() - 120));
        $this->assertSame(1, $this->fetches);
    }

    public function test_a_planted_copy_in_the_shared_temp_dir_is_ignored(): void
    {
        $name = basename($this->copyPath());
        $planted = sys_get_temp_dir() . '/' . $name;
        file_put_contents($planted, json_encode(['at' => time(), 'list' => []]));
        try {
            $feed = IdentityRevocationFeed::forJwksUrl($this->url, null, $this->fetcher());
            $this->assertTrue($feed->isRevoked(self::ME, time() - 120));
        } finally {
            unlink($planted);
        }
        $private = \StoneScriptPHP\Support\PrivateDir::forAuthCache();
        $this->assertNotNull($private);
        $this->assertSame(0700, fileperms($private) & 0777);
        unlink("$private/$name");
        unlink("$private/$name.lock");
    }

    public function test_every_configured_list_is_checked(): void
    {
        $second = 'https://second.example/api/auth/revocations';
        $v = new TrustedIssuerVerifier([
            self::AUTH => ['kind' => 'jwks', 'jwks_url' => $this->url, 'jwks_keys' => ['k1' => new Key($this->authPub, 'RS256')]],
            'https://second.example' => ['kind' => 'jwks', 'jwks_url' => 'https://second.example/keys', 'revocations_url' => $second,
                'jwks_keys' => ['k1' => new Key($this->authPub, 'RS256')]],
        ], $this->dir, fn(string $url) => json_encode(['revoked' => $url === $second
            ? [['identity_id' => self::OTHER, 'revoked_before' => time() - 60]] : []]));
        $this->assertNull($v->verify($this->central(self::OTHER, time() - 120)));
        $this->assertSame(TrustedIssuerVerifier::REJECT_REVOKED, $v->lastRejection());
    }

    public function test_an_old_copy_is_not_used_forever(): void
    {
        $this->copyOnDisk(601);
        $this->body = null;
        $this->expectException(TokenVerifierUnavailableException::class);
        $this->feed()->isRevoked(self::ME, 1);
    }

    public function test_jwks_issuer_that_is_not_central_auth_has_no_check(): void
    {
        $v = new TrustedIssuerVerifier([
            self::AUTH => ['kind' => 'jwks', 'jwks_url' => 'https://idp.example.com/.well-known/jwks.json',
                'jwks_keys' => ['k1' => new Key($this->authPub, 'RS256')]],
        ], $this->dir, $this->fetcher());
        $this->assertIsArray($v->verify($this->central(self::ME, time() - 120)));
        $this->assertSame(0, $this->fetches);
    }

    public function test_access_middleware_answers_401_turned_off(): void
    {
        $mw = new AccessTokenMiddleware($this->verifier());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->central(self::ME, time() - 120);
        $res = $mw->handle(['route' => ['access' => 'authentication', 'token_type' => 'access']], fn($r) => null);
        $this->assertNotNull($res);
        $this->assertSame(401, $res->httpStatusCode);
        $this->assertStringContainsString('turned off', $res->message);
    }

    public function test_access_middleware_answers_503_when_the_list_is_unreadable(): void
    {
        $this->body = null;
        $mw = new AccessTokenMiddleware($this->verifier());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->central(self::OTHER, time());
        $res = $mw->handle(['route' => ['access' => 'authentication', 'token_type' => 'access']], fn($r) => $this->fail('must not pass'));
        $this->assertSame(503, $res->httpStatusCode);
        $this->assertSame('token_verifier_unavailable', $res->errorCode);
    }

    public function test_exchange_refuses_a_sign_in_token_of_a_turned_off_identity(): void
    {
        $svc = new TokenExchangeService();
        $svc->useRevocationFetcher($this->fetcher());
        try {
            $svc->validateIdentityToken($this->central(self::ME, time() - 120), $this->jwksServedBy(), self::AUTH);
            $this->fail('exchange must refuse');
        } catch (TokenExchangeException $e) {
            $this->assertSame('ACCOUNT_TURNED_OFF', $e->getErrorCode());
        }
    }

    public function test_exchange_accepts_a_token_of_a_never_turned_off_identity(): void
    {
        $svc = new TokenExchangeService();
        $svc->useRevocationFetcher($this->fetcher());
        $claims = $svc->validateIdentityToken($this->central(self::OTHER, time() - 120), $this->jwksServedBy(), self::AUTH);
        $this->assertSame(self::OTHER, $claims['sub']);
    }

    public function test_exchange_refuses_when_the_list_cannot_be_read(): void
    {
        $this->body = null;
        $svc = new TokenExchangeService();
        $svc->useRevocationFetcher($this->fetcher());
        try {
            $svc->validateIdentityToken($this->central(self::OTHER, time()), $this->jwksServedBy(), self::AUTH);
            $this->fail('exchange must refuse');
        } catch (TokenExchangeException $e) {
            $this->assertSame('VERIFIER_UNAVAILABLE', $e->getErrorCode());
        }
    }

    /** The exchange service fetches JWKS over HTTP; serve this test's key from a data: URL-free local file. */
    private function jwksServedBy(): string
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_public($this->authPub));
        $b64 = fn(string $b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]];
        // file path ending in /api/auth/jwks so the feed is derived from it
        $base = $this->dir . '/api/auth';
        @mkdir($base, 0777, true);
        file_put_contents($base . '/jwks', json_encode($jwks));
        return $base . '/jwks';
    }
}
