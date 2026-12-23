<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\RowArchiver;

/**
 * What only the platform knows about taking a tenant down. Extend it and override what applies; every default does nothing.
 *
 * Each method may run again for the same request (the caller retries until it gets a 200), so each must be idempotent. A
 * method that throws stops the teardown at its step: the caller gets 502 and repeats the SAME request.
 */
abstract class TenantTeardownHooks
{
    /**
     * Before anything is removed: stop what could still charge or act for the tenant (recurring billing, scheduled jobs).
     *
     * @return array<string,int> counts for the response, no personal data
     */
    public function beforeTeardown(DeprovisionRequest $request): array
    {
        return [];
    }

    /**
     * While the tenant database still exists: archive what lives outside it (uploaded files, a search index).
     *
     * @return array{rows?:int}
     */
    public function unseedTenant(DeprovisionRequest $request, RowArchiver $archiver): array
    {
        return [];
    }

    /**
     * After the tenant database is gone: archive the platform's OTHER main-database rows about the tenant. Keep what a law
     * requires (accounting records) and never archive the tenant row itself: it stays as a tombstone.
     *
     * @return array{rows?:int}
     */
    public function archiveBusinessRows(DeprovisionRequest $request, RowArchiver $archiver): array
    {
        return [];
    }

    /** The gateway keeps the database dump until told otherwise: record `$removalId` with the request's erase-after date. */
    public function databaseRemoved(string $removalId, DeprovisionRequest $request): void
    {
    }

    /**
     * What the platform keeps and until when, for the caller to show or log.
     *
     * @return list<array{what:string,anonymised:bool,until:string}>
     */
    public function retained(DeprovisionRequest $request, \DateTimeImmutable $requestedAt): array
    {
        return [];
    }
}
