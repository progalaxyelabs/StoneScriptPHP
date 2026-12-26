<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\PlatformTokenService;
use StoneScriptPHP\Cache;
use StoneScriptPHP\Support\RedisLogin;

class EnvWithRedisUrl extends \StoneScriptPHP\Env
{
    public string $REDIS_URL = 'redis://declared:6379';
}

/**
 * The tests that talk to Redis need ext-redis and a Redis on REDIS_ACL_TEST_HOST with the default user off and an ACL user
 * `svc` / `p@ss:1` limited to keys `svc:*`:
 *   redis-server --user default off --user svc on '>p@ss:1' '~svc:*' +@all
 *
 * @covers \StoneScriptPHP\Support\RedisLogin
 */
class RedisLoginTest extends TestCase
{
    public function test_credentials(): void
    {
        $this->assertNull(RedisLogin::credentials(null, null));
        $this->assertNull(RedisLogin::credentials('', ''));
        $this->assertSame('pw', RedisLogin::credentials('', 'pw'), 'as before: the default user');
        $this->assertSame('0', RedisLogin::credentials(null, '0'));
        $this->assertSame(['svc', 'pw'], RedisLogin::credentials('svc', 'pw'));
    }

    /** The app's own Env default counts; an environment value is found without a declaration; else localhost. */
    public function test_redis_url_sources(): void
    {
        $instance = new \ReflectionProperty(\StoneScriptPHP\Env::class, '_instance');
        $before = $instance->getValue();
        $gateway = ['DB_GATEWAY_URL' => 'http://localhost:9000', 'DB_GATEWAY_PLATFORM' => 'test-platform'];
        $set = array_filter($gateway, fn($name) => empty(getenv($name)), ARRAY_FILTER_USE_KEY);
        foreach ($set as $name => $value) {
            putenv("$name=$value");
        }
        $url = function (string $class) use ($instance): string {
            $instance->setValue(null, null);
            $class::get_instance();
            return (new \ReflectionProperty(PlatformTokenService::class, 'redisUrl'))->getValue(PlatformTokenService::fromEnv());
        };
        try {
            $this->assertSame('redis://localhost:6379', $url(\StoneScriptPHP\Env::class));
            $this->assertSame('redis://declared:6379', $url(EnvWithRedisUrl::class));
            putenv('REDIS_URL=redis://from-env:6379');
            $this->assertSame('redis://from-env:6379', $url(\StoneScriptPHP\Env::class));
            $this->assertSame('redis://from-env:6379', $url(EnvWithRedisUrl::class));
        } finally {
            foreach (['REDIS_URL', ...array_keys($set)] as $name) {
                putenv($name);
                unset($_ENV[$name]);
            }
            $instance->setValue(null, $before);
        }
    }

    public function test_cache_works_as_an_acl_user_and_only_there(): void
    {
        $host = $this->redisHost();
        $cache = fn(string $user, string $pass, string $prefix = 'svc:') =>
            new Cache(host: $host, password: $pass, prefix: $prefix, username: $user);

        $mine = $cache('svc', 'p@ss:1');
        $this->assertTrue($mine->isEnabled());
        $this->assertTrue($mine->set('k', 'v', 30));
        $this->assertSame('v', $mine->get('k'));
        $this->assertFalse($cache('svc', 'wrong')->isEnabled(), 'refused login = cache off');
        $this->assertFalse($cache('', 'p@ss:1')->isEnabled(), 'default user is off');
        $this->assertNull($cache('svc', 'p@ss:1', 'other:')->get('k'), 'another service\'s keys are refused');
    }

    public function test_platform_token_service_logs_in_with_the_name_in_the_url(): void
    {
        $host = $this->redisHost();
        $svc = new PlatformTokenService("redis://svc:p%40ss%3A1@$host:6379", 'svc:token:');
        $svc->store('id-1', 'jwt', 30);
        $this->assertTrue($svc->isValid('id-1', 'jwt'));
        $svc->revoke('id-1');
        $this->assertFalse($svc->isValid('id-1', 'jwt'));

        $this->expectException(\RedisException::class);
        (new PlatformTokenService("redis://svc:wrong@$host:6379", 'svc:token:'))->revoke('id-1');
    }

    private function redisHost(): string
    {
        $host = (string) getenv('REDIS_ACL_TEST_HOST');
        if ($host === '' || !extension_loaded('redis')) {
            $this->markTestSkipped('needs ext-redis and REDIS_ACL_TEST_HOST');
        }
        return $host;
    }
}
