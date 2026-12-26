<?php

declare(strict_types=1);

namespace StoneScriptPHP\Support;

/**
 * Logs a Redis connection in, as an ACL user when a username is given, else as Redis' `default` user.
 *
 * @internal
 * @since 17.10.0
 */
final class RedisLogin
{
    /**
     * @throws \RedisException when Redis refuses the login. Exception: a password without a username that the server does
     *         not need (Redis 5 and older answer false, not an exception) is let pass, as it always was.
     */
    public static function apply(\Redis $redis, ?string $username, #[\SensitiveParameter] ?string $password): void
    {
        $credentials = self::credentials($username, $password);
        if ($credentials !== null && $redis->auth($credentials) !== true && is_array($credentials)) {
            // No name in the message: `redis://secret@host` puts a password in its place.
            throw new \RedisException('Redis refused the login of the configured user.');
        }
    }

    /**
     * What Redis::auth() takes: [user, password], the password alone, or null for no login.
     *
     * @return array{0:string,1:string}|string|null
     */
    public static function credentials(?string $username, #[\SensitiveParameter] ?string $password): array|string|null
    {
        $username = (string) $username;
        $password = (string) $password;
        if ($username !== '') {
            return [$username, $password];
        }
        return $password !== '' ? $password : null;
    }
}
