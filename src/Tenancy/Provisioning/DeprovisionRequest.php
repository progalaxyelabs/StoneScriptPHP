<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

/**
 * One request to take a tenant out of service ({@see TenantDeprovisioningSequence}).
 *
 * `requestId` is the idempotency key AND the archive's removal group: the same id resumes the same removal, and every
 * archived row of the request can be found (and restored) by it. It must be a UUID.
 * `eraseAfter` is the date the archive may be destroyed; a platform may keep a table longer (a legal duty) but the
 * framework never archives a row without a date.
 */
final class DeprovisionRequest
{
    public function __construct(
        public readonly string $tenantId,
        public readonly string $requestId,
        public readonly string $actorId,
        public readonly string $reason,
        public readonly \DateTimeImmutable $eraseAfter,
        public readonly ?string $sourceTask = null,
        /** The identity that asked. When set, the sequence refuses a tenant that has other active members (sole-owner check). */
        public readonly ?string $identityId = null,
    ) {
    }

    /** @return string|null why the request is not usable, or null when it is */
    public function violation(): ?string
    {
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        if (preg_match($uuid, $this->tenantId) !== 1) {
            return 'tenant id must be a UUID';
        }
        if (preg_match($uuid, $this->requestId) !== 1) {
            return 'request id must be a UUID';
        }
        if (trim($this->actorId) === '' || trim($this->reason) === '') {
            return 'actor and reason are required';
        }
        return null;
    }
}
