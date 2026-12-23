<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;

/**
 * The person's side of closing an account on this platform (their tenants go through {@see TenantTeardownHooks}).
 * Every method must be idempotent: the auth server repeats a call until it gets a 200.
 */
interface AccountTeardownHooks
{
    public const REASON_STOP = 'stop';
    public const REASON_DELETE = 'delete';

    /** Refuse this identity's tokens from now on, then pause ('stop') or cancel ('delete') its recurring billing. */
    public function revoke(string $identityId, string $reason): void;

    /** Undo a stop: resume the paused billing, then accept the identity again. */
    public function unrevoke(string $identityId): void;

    /**
     * Archive the person's own rows in tenants they do NOT own alone, and their memberships. The tenants stay.
     * `$request->tenantId` is empty here: the request is about the person.
     *
     * @return array<string,int> counts for the response, no personal data
     * @throws OwnerOfLiveTenantException when they still own a live tenant alone: that one must be deprovisioned first
     */
    public function detach(DeprovisionRequest $request): array;
}
