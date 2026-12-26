<?php

namespace StoneScriptPHP;

use Redis;
use Exception;

class Cache
{
    private ?Redis $redis = null;
    private string $prefix;
    private int $defaultTtl;
    private bool $enabled;

    public function __construct(
        string $host = '127.0.0.1',
        int $port = 6379,
        string $password = '',
        int $database = 0,
        string $prefix = 'stonescript:',
        int $defaultTtl = 3600,
        bool $enabled = true,
        string $username = ''
    ) {
        $this->prefix = $prefix;
        $this->defaultTtl = $defaultTtl;
        $this->enabled = $enabled;

        if ($this->enabled) {
            try {
                $this->redis = new Redis();
                $this->redis->connect($host, $port);

                Support\RedisLogin::apply($this->redis, $username, $password);

                $this->redis->select($database);
            } catch (Exception $e) {
                log_error("Redis connection failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                $this->enabled = false;
                $this->redis = null;
            }
        }
    }

    private function getKey(string $key): string
    {
        return $this->prefix . $key;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->enabled || !$this->redis) {
            return $default;
        }

        try {
            $value = $this->redis->get($this->getKey($key));

            if ($value === false) {
                return $default;
            }

            return unserialize($value);
        } catch (Exception $e) {
            log_error("Cache get failed for key '{$key}': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return $default;
        }
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        $ttl = $ttl ?? $this->defaultTtl;

        try {
            $serialized = serialize($value);

            if ($ttl > 0) {
                return $this->redis->setex($this->getKey($key), $ttl, $serialized);
            } else {
                return $this->redis->set($this->getKey($key), $serialized);
            }
        } catch (Exception $e) {
            log_error("Cache set failed for key '{$key}': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function delete(string $key): bool
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            return $this->redis->del($this->getKey($key)) > 0;
        } catch (Exception $e) {
            log_error("Cache delete failed for key '{$key}': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function clear(): bool
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            return $this->redis->flushDB();
        } catch (Exception $e) {
            log_error("Cache clear failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function has(string $key): bool
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            return $this->redis->exists($this->getKey($key)) > 0;
        } catch (Exception $e) {
            log_error("Cache exists check failed for key '{$key}': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function remember(string $key, callable $callback, ?int $ttl = null): mixed
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();
        $this->set($key, $value, $ttl);

        return $value;
    }

    public function rememberForever(string $key, callable $callback): mixed
    {
        return $this->remember($key, $callback, 0);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->delete($key);

        return $value;
    }

    public function put(string $key, mixed $value, ?int $ttl = null): bool
    {
        return $this->set($key, $value, $ttl);
    }

    public function forever(string $key, mixed $value): bool
    {
        return $this->set($key, $value, 0);
    }

    public function forget(string $key): bool
    {
        return $this->delete($key);
    }

    public function flush(): bool
    {
        return $this->clear();
    }

    public function increment(string $key, int $value = 1): int|false
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            return $this->redis->incrBy($this->getKey($key), $value);
        } catch (Exception $e) {
            log_error("Cache increment failed for key '{$key}': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function decrement(string $key, int $value = 1): int|false
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            return $this->redis->decrBy($this->getKey($key), $value);
        } catch (Exception $e) {
            log_error("Cache decrement failed for key '{$key}': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function tags(array $tags): CacheTaggedStore
    {
        return new CacheTaggedStore($this, $tags);
    }

    public function getMultiple(array $keys, mixed $default = null): array
    {
        if (!$this->enabled || !$this->redis) {
            return array_fill_keys($keys, $default);
        }

        try {
            $prefixedKeys = array_map(fn($key) => $this->getKey($key), $keys);
            $values = $this->redis->mGet($prefixedKeys);

            $result = [];
            foreach ($keys as $index => $key) {
                $value = $values[$index];
                $result[$key] = ($value === false) ? $default : unserialize($value);
            }

            return $result;
        } catch (Exception $e) {
            log_error("Cache getMultiple failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return array_fill_keys($keys, $default);
        }
    }

    public function setMultiple(array $values, ?int $ttl = null): bool
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            $ttl = $ttl ?? $this->defaultTtl;

            foreach ($values as $key => $value) {
                $this->set($key, $value, $ttl);
            }

            return true;
        } catch (Exception $e) {
            log_error("Cache setMultiple failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function deleteMultiple(array $keys): bool
    {
        if (!$this->enabled || !$this->redis) {
            return false;
        }

        try {
            $prefixedKeys = array_map(fn($key) => $this->getKey($key), $keys);
            $this->redis->del($prefixedKeys);
            return true;
        } catch (Exception $e) {
            log_error("Cache deleteMultiple failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->redis !== null;
    }

    public function getRedis(): ?Redis
    {
        return $this->redis;
    }

    public static function fromEnv(): self
    {
        // Route through Env so REDIS_* (incl. the REDIS_PASSWORD secret) flow
        // through the central resolution chain (env -> *_FILE -> /run/secrets)
        // instead of being read directly from $_ENV here.
        $env = \StoneScriptPHP\Env::get_instance();

        return new self(
            host: $env->REDIS_HOST,
            port: $env->REDIS_PORT,
            password: $env->REDIS_PASSWORD ?? '',
            database: $env->REDIS_DATABASE,
            prefix: $env->REDIS_PREFIX,
            defaultTtl: $env->CACHE_DEFAULT_TTL,
            enabled: $env->CACHE_ENABLED,
            username: $env->REDIS_USERNAME ?? ''
        );
    }
}
