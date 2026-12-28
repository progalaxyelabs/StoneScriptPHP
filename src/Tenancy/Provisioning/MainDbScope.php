<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

use StoneScriptPHP\Database;

/**
 * Runs work against the platform MAIN database while the request may be routed to a tenant database, and always puts the routing
 * back (also when the work throws). The counterpart of TenantDbScope.
 *
 * Why: a member is often added from a request that is routed to a tenant database (an invitation is accepted in the inviting
 * tenant's context). TenantStaffInvite writes the platform main database (`tenancy_create_membership`) through
 * DatabaseMainTenantStore; with the tenant routing still set, that call reached the tenant database, where the function does not
 * exist, and the accept failed after the authority membership and the tenant-DB role were already written. DatabaseMainTenantStore's
 * default caller now runs every call through this scope, so platforms no longer need their own wrapper.
 *
 * Outside gateway mode (Database::fake(), DB_MODE=pgandroid) there is no gateway client and nothing to route, so the work simply
 * runs. The three callables are a test seam.
 */
final class MainDbScope
{
    /** @var callable():?string */
    private $get;
    /** @var callable(?string):void */
    private $set;
    /** @var callable():bool */
    private $faked;

    /**
     * @param (callable():?string)|null $get the routed tenant id
     * @param (callable(?string):void)|null $set route to a tenant (null = the main database)
     * @param (callable():bool)|null $faked true when there is no gateway client to route
     */
    public function __construct(?callable $get = null, ?callable $set = null, ?callable $faked = null)
    {
        $this->get = $get ?? static function (): ?string {
            $id = Database::getGatewayClient()->getTenantId();
            return is_string($id) && $id !== '' ? $id : null;
        };
        $this->set = $set ?? static function (?string $id): void {
            Database::getGatewayClient()->setTenantId($id);
        };
        // No gateway client to route: Database::fake() and the pgandroid mode (getGatewayClient() throws there; one
        // database, nothing to route). isGatewayMode() is false under fake too.
        $this->faked = $faked ?? static fn (): bool => !Database::isGatewayMode();
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        if (($this->faked)()) {
            return $work();
        }
        $previous = ($this->get)();
        if ($previous === null) {
            return $work();
        }
        ($this->set)(null);
        try {
            return $work();
        } finally {
            ($this->set)($previous);
        }
    }

    /**
     * A Database::fn-shaped caller that always reaches the main database.
     *
     * @param (callable(string, array<int|string,mixed>):array<mixed>)|null $call default Database::fn
     * @return callable(string, array<int|string,mixed>):array<mixed>
     */
    public function caller(?callable $call = null): callable
    {
        $call ??= static fn (string $function, array $args): array => Database::fn($function, $args, \StoneScriptPHP\Auth\Actor::platform());
        return fn (string $function, array $args): array => $this->run(static fn (): array => $call($function, $args));
    }
}
