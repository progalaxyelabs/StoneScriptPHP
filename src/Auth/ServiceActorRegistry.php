<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

use StoneScriptPHP\Database;

/**
 * Makes sure the service accounts named in server config (PLATFORM_ACTOR_ID, PUBLIC_READER_ACTOR_ID) exist in the
 * database the gateway client currently points at, through `framework_register_service_actor`.
 *
 * The first call into a new database is the platform registering itself (the SQL allows that once, while no active
 * platform account exists); the public reader is registered by the platform account afterwards. Idempotent: running it
 * again with the same ids is a no-op in SQL. A database that holds a DIFFERENT account under the same name refuses
 * (`service_actor_conflict`) and the error is not swallowed.
 */
final class ServiceActorRegistry
{
    public const PLATFORM_NAME = 'platform';
    public const PUBLIC_READER_NAME = 'public-reader';

    /** @var callable(string,array):array */
    private $fn;

    /** @param callable(string,array):array|null $fn Database::fn-shaped caller; the default runs as the platform account. */
    public function __construct(?callable $fn = null)
    {
        $this->fn = $fn ?? static fn (string $f, array $a): array => Database::fn($f, $a, Actor::platform());
    }

    public function ensure(): void
    {
        $platform = Actor::platform();
        ($this->fn)('framework_register_service_actor', [$platform->id, self::PLATFORM_NAME, 'platform']);
        if (getenv('PUBLIC_READER_ACTOR_ID') !== false) {
            $reader = Actor::publicReader();
            ($this->fn)('framework_register_service_actor', [$reader->id, self::PUBLIC_READER_NAME, 'public_reader']);
        }
    }
}
