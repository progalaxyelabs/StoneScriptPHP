<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

use StoneScriptPHP\Auth\AuthContext;

/**
 * Who did it: a verified user, a service (machine-to-machine identity, e.g. a cleanup job) or the system (CLI, cron).
 * Built from the VERIFIED request identity ({@see fromAuthContext()}), never from request input.
 */
final class AuditActor
{
    public const USER = 'user';
    public const SERVICE = 'service';
    public const SYSTEM = 'system';

    private function __construct(
        public readonly ?string $id,
        public readonly string $kind,
    ) {
    }

    public static function user(string $id): self
    {
        return new self(self::requireId($id), self::USER);
    }

    /** A machine identity, e.g. `AuditActor::service('svc-test-cleaner')`. */
    public static function service(string $id): self
    {
        return new self(self::requireId($id), self::SERVICE);
    }

    /** No identity (CLI, cron, migration). Give a name when there is one, e.g. the command. */
    public static function system(?string $id = null): self
    {
        return new self($id !== null && trim($id) !== '' ? trim($id) : null, self::SYSTEM);
    }

    /** The verified identity of the current request (its identity id, else its user id), or the system. */
    public static function fromAuthContext(): self
    {
        $user = AuthContext::getUser();
        if ($user === null) {
            return self::system();
        }
        $id = $user->identity_id ?? $user->user_id;
        return self::user($id);
    }

    /** Grouping key for a batch (one flush call per actor). */
    public function key(): string
    {
        return $this->kind . ':' . ($this->id ?? '');
    }

    private static function requireId(string $id): string
    {
        $id = trim($id);
        if ($id === '') {
            throw new \InvalidArgumentException('An audit actor needs an id');
        }
        return $id;
    }
}
