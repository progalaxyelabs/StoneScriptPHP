<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

use InvalidArgumentException;

/**
 * WHO is making a database call, and in WHICH scope. Every `Database::fn()` call carries one, and the database
 * function checks it again on its own (second line of defence: the layer above having checked is never a reason for
 * the SQL to skip its own check).
 *
 * Three scopes, and a database function handles exactly one of them:
 *   - user     a signed-in person (an identity)
 *   - service  a registered service account: the auth service, the anonymous public reader
 *   - system   the platform's own work: provisioning, retention, maintenance (the platform account or a job)
 * (A fourth kind of function, the helper, handles whatever scope its caller passes; it is never called from PHP.)
 *
 * There is no "nobody": a NULL, blank, `0`, `false` or the all-zero UUID is refused here, before any call.
 *
 * Build it ONLY from something the framework verified:
 *   - {@see current()} / {@see fromUser()}  the signed-in person (from the verified token)
 *   - {@see publicReader()}                  a visitor who sent no credentials (fixed id from server config)
 *   - {@see platform()}                      the platform's own account (fixed id from server config)
 *   - {@see service()} / {@see system()}     a registered service account / job account
 * Never build one from request input.
 *
 * On the wire the actor goes first: `[actor_id, scope, ...function params]`. The scope the caller sends is a CLAIM: the
 * database also looks the actor up and refuses one that is not a real account of that kind.
 */
final class Actor
{
    public const SCOPE_USER = 'user';
    public const SCOPE_SERVICE = 'service';
    public const SCOPE_SYSTEM = 'system';

    public const KIND_IDENTITY = 'identity';
    public const KIND_SERVICE = 'service';
    public const KIND_PUBLIC_READER = 'public_reader';
    public const KIND_PLATFORM = 'platform';

    private const NIL = '00000000-0000-0000-0000-000000000000';

    private function __construct(
        public readonly string $id,
        public readonly string $scope,
        public readonly string $kind,
    ) {
    }

    /** A signed-in person. */
    public static function identity(mixed $id): self
    {
        return new self(self::cleanId($id), self::SCOPE_USER, self::KIND_IDENTITY);
    }

    /** A registered service account (scope `service`): the auth service, a service-to-service call. */
    public static function service(mixed $id): self
    {
        return new self(self::cleanId($id), self::SCOPE_SERVICE, self::KIND_SERVICE);
    }

    /** A registered job account (scope `system`): a worker or CLI script doing the platform's own work. */
    public static function system(mixed $id): self
    {
        return new self(self::cleanId($id), self::SCOPE_SYSTEM, self::KIND_SERVICE);
    }

    /** The signed-in person behind a verified token. */
    public static function fromUser(AuthenticatedUser $user): self
    {
        return self::identity($user->identity_id ?? $user->user_id);
    }

    /**
     * The person signed in on THIS request (from {@see AuthContext}). Refuses when nobody is: a route that reads a
     * person's data and has no verified person gets an exception, never the public reader or the platform.
     */
    public static function current(): self
    {
        $user = AuthContext::getUser();
        if ($user === null) {
            throw new InvalidArgumentException('actor_required: no signed-in person on this request');
        }
        return self::fromUser($user);
    }

    /** A visitor with no credentials (scope `service`). The id is the public-reader service account set in server config. */
    public static function publicReader(): self
    {
        $id = getenv('PUBLIC_READER_ACTOR_ID');
        if ($id === false) {
            throw new InvalidArgumentException('PUBLIC_READER_ACTOR_ID is not set: a public request has no actor to run as');
        }
        return new self(self::cleanId($id), self::SCOPE_SERVICE, self::KIND_PUBLIC_READER);
    }

    /**
     * The platform's own service account (scope `system`), for work no person asked for: reading the access state of a
     * token, the refresh-token store, tenant provisioning and maintenance, retention, webhook quarantine.
     * The id is fixed server config (`PLATFORM_ACTOR_ID`); a platform without one cannot make these calls.
     */
    public static function platform(): self
    {
        $id = getenv('PLATFORM_ACTOR_ID');
        if ($id === false) {
            throw new InvalidArgumentException('PLATFORM_ACTOR_ID is not set: platform jobs have no service account to run as');
        }
        return new self(self::cleanId($id), self::SCOPE_SYSTEM, self::KIND_PLATFORM);
    }

    /** The two leading wire parameters: the actor and the scope it acts in. */
    public function wireParams(): array
    {
        return [$this->id, $this->scope];
    }

    private static function cleanId(mixed $id): string
    {
        if (!is_string($id)) {
            throw new InvalidArgumentException('An actor id must be a UUID string, got ' . get_debug_type($id));
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw new InvalidArgumentException('An actor id must be a UUID');
        }
        $id = strtolower($id);
        if ($id === self::NIL) {
            throw new InvalidArgumentException('The all-zero UUID is not an actor');
        }
        return $id;
    }
}
