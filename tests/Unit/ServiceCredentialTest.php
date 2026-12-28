<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\Service\ServiceCredential;
use StoneScriptPHP\Auth\Service\ServiceCredentialConfig;
use StoneScriptPHP\Auth\Service\ServiceCredentialException;
use StoneScriptPHP\Env;
use StoneScriptPHP\Tenancy\Provisioning\AuthTenancyClient;
use StoneScriptPHP\Tenancy\Provisioning\ProvisioningException;

final class ServiceCredentialTest extends TestCase
{
    private string $dir;
    private string $key;
    private string $public;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ssp-svc-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($k, $pem);
        $this->key = $this->dir . '/svc.pem';
        file_put_contents($this->key, $pem);
        chmod($this->key, 0600);
        $this->public = openssl_pkey_get_details($k)['key'];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function credential(callable $transport, ?callable $clock = null, ?string $key = null): ServiceCredential
    {
        return new ServiceCredential('http://auth.test', 'client-1', $key ?? $this->key, 'kid-1', 'https://auth.test', 'auth', 'tenancy', $transport, $clock);
    }

    public function testSignsAShortAssertionWithItsOwnKeyAndNeverSendsASecret(): void
    {
        $seen = [];
        $c = $this->credential(function (string $m, string $url, array $body) use (&$seen): array {
            $seen = [$m, $url, $body];
            return [200, json_encode(['access_token' => 'tok-1', 'expires_in' => 300])];
        });
        $this->assertSame('Bearer tok-1', $c->bearer());
        $this->assertSame('http://auth.test/api/auth/service-token', $seen[1]);
        $this->assertSame('client_credentials', $seen[2]['grant_type']);
        $this->assertSame('auth', $seen[2]['audience']);
        $this->assertArrayNotHasKey('client_secret', $seen[2]);
        [$h, $p, $s] = explode('.', $seen[2]['client_assertion']);
        $b64 = static fn (string $x): string => (string) base64_decode(strtr($x, '-_', '+/'));
        $head = json_decode($b64($h), true);
        $claims = json_decode($b64($p), true);
        $this->assertSame(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'kid-1'], $head);
        $this->assertSame('client-1', $claims['iss']);
        $this->assertSame('client-1', $claims['sub']);
        $this->assertSame('https://auth.test', $claims['aud']);
        $this->assertSame(30, $claims['exp'] - $claims['iat']);
        $this->assertSame(1, openssl_verify($h . '.' . $p, $b64($s), $this->public, OPENSSL_ALGO_SHA256), 'signed by the service key');
    }

    public function testTokenIsKeptUntilShortlyBeforeItExpiresThenAskedAgain(): void
    {
        $now = 1000;
        $calls = 0;
        $c = $this->credential(function () use (&$calls): array {
            $calls++;
            return [200, json_encode(['access_token' => 'tok-' . $calls, 'expires_in' => 300])];
        }, static function () use (&$now): int {
            return $now;
        });
        $this->assertSame('Bearer tok-1', $c->bearer());
        $now = 1000 + 239;
        $this->assertSame('Bearer tok-1', $c->bearer());
        $now = 1000 + 240; // 60 s margin reached
        $this->assertSame('Bearer tok-2', $c->bearer());
        $c->invalidate();
        $this->assertSame('Bearer tok-3', $c->bearer());
    }

    public function testRefusalAndUnreachableAreErrorsWithoutAnyKeyOrTokenText(): void
    {
        $c = $this->credential(static fn (): array => [401, '{"error":"invalid_client"}']);
        try {
            $c->bearer();
            $this->fail('refused');
        } catch (ServiceCredentialException $e) {
            $this->assertFalse($e->retryable);
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
        }
        $c = $this->credential(static function (): array {
            throw new \RuntimeException('connect to secret-host failed');
        });
        try {
            $c->bearer();
            $this->fail('unreachable');
        } catch (ServiceCredentialException $e) {
            $this->assertTrue($e->retryable);
            $this->assertStringNotContainsString('secret-host', $e->getMessage());
        }
    }

    public function testBootChecksFailClosed(): void
    {
        $noop = static fn (): array => [200, '{}'];
        foreach ([$this->dir . '/missing.pem'] as $bad) {
            try {
                $this->credential($noop, null, $bad)->assertUsable();
                $this->fail('missing key must fail');
            } catch (ServiceCredentialException) {
                $this->addToAssertionCount(1);
            }
        }
        chmod($this->key, 0644);
        try {
            $this->credential($noop)->assertUsable();
            $this->fail('loose mode must fail');
        } catch (ServiceCredentialException $e) {
            $this->assertStringContainsString('owner only', $e->getMessage());
        }
        chmod($this->key, 0600);
        file_put_contents($this->dir . '/junk.pem', 'not a key');
        chmod($this->dir . '/junk.pem', 0600);
        $this->expectException(ServiceCredentialException::class);
        $this->credential($noop, null, $this->dir . '/junk.pem')->assertUsable();
    }

    private function env(array $set): Env
    {
        $env = (new \ReflectionClass(Env::class))->newInstanceWithoutConstructor();
        $env->AUTH_ISSUER = 'https://auth.test';
        foreach ($set as $k => $v) {
            $env->$k = $v;
        }
        return $env;
    }

    public function testConfigNotConfiguredKeepsTheLegacySecretPath(): void
    {
        $this->assertNull(ServiceCredentialConfig::fromEnv($this->env(['PLATFORM_CLIENT_SECRET' => 's']), 'http://auth.test'));
    }

    public function testConfigBothSetIsABootError(): void
    {
        $this->expectException(ServiceCredentialException::class);
        $this->expectExceptionMessage('remove the secret');
        ServiceCredentialConfig::fromEnv($this->env([
            'SERVICE_CLIENT_ID' => 'c', 'SERVICE_KEY_FILE' => $this->key, 'SERVICE_KEY_ID' => 'k', 'PLATFORM_CLIENT_SECRET' => 's',
        ]), 'http://auth.test');
    }

    public function testConfigHalfSetOrBadKeyIsABootError(): void
    {
        $this->expectException(ServiceCredentialException::class);
        ServiceCredentialConfig::fromEnv($this->env(['SERVICE_CLIENT_ID' => 'c']), 'http://auth.test');
    }

    public function testConfigGoodKeyBuildsTheCredential(): void
    {
        $c = ServiceCredentialConfig::fromEnv($this->env([
            'SERVICE_CLIENT_ID' => 'c', 'SERVICE_KEY_FILE' => $this->key, 'SERVICE_KEY_ID' => 'k',
        ]), 'http://auth.test');
        $this->assertInstanceOf(ServiceCredential::class, $c);
    }

    public function testTenancyClientSendsTheServiceTokenAndNoSecretAndRetriesOnce401(): void
    {
        $tokens = 0;
        $cred = $this->credential(function () use (&$tokens): array {
            $tokens++;
            return [200, json_encode(['access_token' => 'tok-' . $tokens, 'expires_in' => 300])];
        });
        $sent = [];
        $client = new AuthTenancyClient('http://auth.test', null, null, function (string $m, string $url, array $headers, ?string $body) use (&$sent): array {
            $sent[] = $headers;
            return count($sent) === 1 ? [401, '{"error":"expired"}'] : [200, '{"exists":false}'];
        }, $cred);
        $this->assertNull($client->verifyMembership('person-token', '11111111-1111-4111-8111-111111111111'));
        $this->assertCount(2, $sent, 'asked again once after the 401');
        $this->assertContains('X-Service-Authorization: Bearer tok-1', $sent[0]);
        $this->assertContains('X-Service-Authorization: Bearer tok-2', $sent[1]);
        $this->assertContains('Authorization: Bearer person-token', $sent[1], 'the person token is untouched');
        $this->assertSame([], array_filter(array_merge(...$sent), static fn (string $h): bool => str_starts_with($h, 'X-Platform-Client')));
        $this->assertSame(1, count(array_filter($sent[1], static fn (string $h): bool => str_starts_with($h, 'Accept:'))));
    }

    public function testTenancyClientCannotBeGivenBothCredentials(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AuthTenancyClient('http://auth.test', 'id', 'secret', null, $this->credential(static fn (): array => [200, '{}']));
    }

    public function testAuthDownIsARetryableErrorBeforeAnythingIsCreated(): void
    {
        $cred = $this->credential(static fn (): array => [503, '{}']);
        $calls = 0;
        $client = new AuthTenancyClient('http://auth.test', null, null, function () use (&$calls): array {
            $calls++;
            return [200, '{}'];
        }, $cred);
        try {
            $client->verifyMembership('t', '11111111-1111-4111-8111-111111111111');
            $this->fail('must refuse');
        } catch (ProvisioningException $e) {
            $this->assertSame('auth_unavailable', $e->reason);
        }
        $this->assertSame(0, $calls, 'no request reached the auth routes');
    }
}
