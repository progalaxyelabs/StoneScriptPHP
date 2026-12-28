<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionAuthority;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionJournal;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionMainStore;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisioningException;
use StoneScriptPHP\Tenancy\Provisioning\MainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\RowArchiver;
use StoneScriptPHP\Tenancy\Provisioning\TenantDatabaseRemover;
use StoneScriptPHP\Tenancy\Provisioning\TenantDeprovisioningSequence;

/**
 * The deprovisioning order (provisioning run backwards), the journal-backed resume of EVERY step, the sole-owner and
 * conflict refusals, and that a finished tenant is never touched again.
 *
 * @covers \StoneScriptPHP\Tenancy\Provisioning\TenantDeprovisioningSequence
 * @covers \StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest
 */
final class TenantDeprovisioningSequenceTest extends TestCase
{
    private const TENANT = '22222222-2222-4222-8222-222222222222';
    private const REQ = '44444444-4444-4444-8444-444444444444';
    private const REQ2 = '55555555-5555-4555-8555-555555555555';
    private const IDENTITY = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '66666666-6666-4666-8666-666666666666';

    /** @var list<string> */
    private array $log = [];
    private InMemoryDeprovisionJournal $journal;
    private ?string $failAt = null;
    private string $tenantStatus = 'provisioned';
    private ?string $storedDb = 'acme_tenant_22222222_2222_4222_8222_222222222222';
    private ?string $removerSawDb = 'unset';
    /** @var list<string> */
    private array $memberships = ['m-1', 'm-2'];
    /** @var list<string> */
    private array $activeIdentities = [self::IDENTITY];

    protected function setUp(): void
    {
        $this->log = [];
        $this->journal = new InMemoryDeprovisionJournal();
        $this->failAt = null;
        $this->tenantStatus = 'provisioned';
        $this->memberships = ['m-1', 'm-2'];
        $this->activeIdentities = [self::IDENTITY];
    }

    private function maybeFail(string $point): void
    {
        if ($this->failAt === $point) {
            throw new \RuntimeException("forced $point");
        }
    }

    private function main(): MainTenantStore&DeprovisionMainStore
    {
        $t = $this;
        return new class($t) implements MainTenantStore, DeprovisionMainStore {
            public function __construct(private TenantDeprovisioningSequenceTest $t) {}
            public function __call(string $n, array $a): mixed { return $this->t->mainCall($n, $a); }
            public function getTenantStatus(string $tenantId): ?string { return $this->t->mainCall('getTenantStatus', [$tenantId]); }
            public function upsertTenant(string $tenantId, string $name, ?string $slug, string $tenantDbName, string $createdByIdentityId): void {}
            public function setTenantStatus(string $tenantId, string $status): void { $this->t->mainCall('setTenantStatus', [$tenantId, $status]); }
            public function createMembership(string $membershipId, string $tenantId, string $identityId, bool $isTenantOwner, ?string $invitedByIdentityId): void {}
            public function findMembership(string $tenantId, string $identityId): ?array { return null; }
            public function setMembershipStatus(string $membershipId, string $status, string $reason = '', string $actor = '', bool $ownerLoginDead = false): void {}
            public function mirrorMembershipStatus(string $membershipId, string $status, string $reason = '', string $actor = ''): void {}
            public function recordMirrorDrift(string $membershipId, string $authStatus): void {}
            public function clearMirrorDrift(string $membershipId): void {}
            public function listIdentityMemberships(string $identityId): array { return []; }
            public function listMembershipIds(string $tenantId): array { return $this->t->mainCall('listMembershipIds', [$tenantId]); }
            public function listActiveMemberIdentities(string $tenantId): array { return $this->t->mainCall('listActiveMemberIdentities', [$tenantId]); }
            public function getTenantDatabaseName(string $tenantId): ?string { return $this->t->mainCall('getTenantDatabaseName', [$tenantId]); }
        };
    }

    /** @internal fake main store behaviour */
    public function mainCall(string $name, array $args): mixed
    {
        switch ($name) {
            case 'getTenantStatus':
                return $this->tenantStatus;
            case 'setTenantStatus':
                $this->maybeFail('main.' . $args[1]);
                $this->log[] = 'main.status=' . $args[1];
                $this->tenantStatus = $args[1];
                return null;
            case 'listMembershipIds':
                return $this->memberships;
            case 'listActiveMemberIdentities':
                return $this->activeIdentities;
            case 'getTenantDatabaseName':
                return $this->storedDb;
        }
        throw new \LogicException($name);
    }

    private function archiver(): RowArchiver
    {
        $t = $this;
        return new class($t) implements RowArchiver {
            public function __construct(private TenantDeprovisioningSequenceTest $t) {}
            public function archive(string $table, array $pk): int { return $this->t->archiveCall($table, $pk); }
        };
    }

    /** @internal */
    public function archiveCall(string $table, array $pk): int
    {
        $this->maybeFail('archive.' . $table);
        $this->log[] = "archive.$table." . implode(',', $pk);
        if ($table === 'tenant_memberships') {
            $this->memberships = array_values(array_diff($this->memberships, [$pk['id']]));
        }
        return 1;
    }

    private function remover(): TenantDatabaseRemover
    {
        $t = $this;
        return new class($t) implements TenantDatabaseRemover {
            public function __construct(private TenantDeprovisioningSequenceTest $t) {}
            public function remove(string $platformTenantId, string $actorId, string $reason, ?string $storedDatabaseName = null): ?string { return $this->t->removeCall($platformTenantId, $storedDatabaseName); }
        };
    }

    /** @internal */
    public function removeCall(string $tenantId, ?string $storedDb = null): ?string
    {
        $this->removerSawDb = $storedDb;
        $this->maybeFail('database');
        $this->log[] = 'database.remove';
        return 'removal-1';
    }

    private function authority(): DeprovisionAuthority
    {
        $t = $this;
        return new class($t) implements DeprovisionAuthority {
            public function __construct(private TenantDeprovisioningSequenceTest $t) {}
            public function markDeprovisioning(string $tenantId, string $requestId): void { $this->t->authCall('deprovisioning'); }
            public function markDeprovisioned(string $tenantId, string $requestId): void { $this->t->authCall('deprovisioned'); }
        };
    }

    /** @internal */
    public function authCall(string $what): void
    {
        $this->maybeFail('authority.' . $what);
        $this->log[] = 'authority.' . $what;
    }

    private function sequence(bool $withAuthority = true, array $hooks = []): TenantDeprovisioningSequence
    {
        $main = $this->main();
        return new TenantDeprovisioningSequence($main, $main, $this->remover(), $this->archiver(), $this->journal, $withAuthority ? $this->authority() : null, $hooks);
    }

    private function request(string $id = self::REQ, ?string $identity = self::IDENTITY): DeprovisionRequest
    {
        return new DeprovisionRequest(self::TENANT, $id, self::IDENTITY, 'user asked to delete', new \DateTimeImmutable('+1 year'), 'T-10810', $identity);
    }

    private function hooks(): array
    {
        return [
            'unseed_tenant' => function (DeprovisionRequest $r, RowArchiver $a): array { $this->log[] = 'hook.unseed'; return ['rows' => 5]; },
            'archive_business_rows' => function (DeprovisionRequest $r, RowArchiver $a): array { $this->log[] = 'hook.business'; $a->archive('tenant_profiles', ['tenant_id' => $r->tenantId]); return ['rows' => 2]; },
        ];
    }

    public function test_order_is_provisioning_reversed(): void
    {
        $result = $this->sequence(true, $this->hooks())->deprovision($this->request());

        $this->assertSame([
            'main.status=deprovisioning', 'authority.deprovisioning',
            'archive.tenant_memberships.m-1', 'archive.tenant_memberships.m-2',
            'hook.unseed',
            'database.remove',
            'hook.business', 'archive.tenant_profiles.' . self::TENANT,
            'main.status=deprovisioned', 'authority.deprovisioned',
        ], $this->log);
        $this->assertFalse($result->alreadyCompleted);
        $this->assertSame('removal-1', $result->databaseRemovalId);
        $this->assertSame(2 + 5 + 2, $result->archivedRows);
        $this->assertSame(
            ['status_deprovisioning', 'memberships_archived', 'tenant_data_archived', 'database_removed', 'main_rows_archived', 'status_deprovisioned'],
            array_column($result->steps, 'step')
        );
    }

    public function test_without_an_authority_its_two_steps_are_recorded_as_caller_owned(): void
    {
        $result = $this->sequence(false)->deprovision($this->request());

        $this->assertNotContains('authority.deprovisioning', $this->log);
        $this->assertSame('skipped', $result->steps[0]['status']);
        $this->assertSame('caller_owned', $result->steps[0]['detail']['authority']);
        $this->assertSame('skipped', $result->steps[2]['status'], 'no hook configured = skipped');
    }

    /** @return array<string,array{string,string}> */
    public static function failurePoints(): array
    {
        return [
            'status' => ['main.deprovisioning', DeprovisioningException::STEP_STATUS],
            'authority marking' => ['authority.deprovisioning', DeprovisioningException::STEP_STATUS],
            'membership archive' => ['archive.tenant_memberships', DeprovisioningException::STEP_MEMBERSHIPS],
            'database removal' => ['database', DeprovisioningException::STEP_DATABASE],
            'final status' => ['main.deprovisioned', DeprovisioningException::STEP_DONE],
            'authority final' => ['authority.deprovisioned', DeprovisioningException::STEP_DONE],
            'business rows' => ['archive.tenant_profiles', DeprovisioningException::STEP_BUSINESS_ROWS],
        ];
    }

    /** @dataProvider failurePoints */
    #[\PHPUnit\Framework\Attributes\DataProvider('failurePoints')]
    public function test_a_failed_step_stops_the_sequence_and_the_same_request_resumes_there(string $point, string $step): void
    {
        $this->failAt = $point;
        try {
            $this->sequence(true, $this->hooks())->deprovision($this->request());
            $this->fail('expected a failure');
        } catch (DeprovisioningException $e) {
            $this->assertSame($step, $e->step);
        }
        $this->assertSame('failed', $this->journal->steps(self::TENANT, self::REQ)[$step]['status']);
        if ($point !== 'authority.deprovisioned') { // the final authority mark comes AFTER the main status flips
            $this->assertNotSame('deprovisioned', $this->tenantStatus);
        }
        $before = count($this->log);

        $this->failAt = null;
        $result = $this->sequence(true, $this->hooks())->deprovision($this->request());

        $this->assertFalse($result->alreadyCompleted);
        $this->assertSame('deprovisioned', $this->tenantStatus);
        $this->assertSame(1, count(array_filter($this->log, fn ($l) => $l === 'database.remove')), 'the database is removed exactly once across the failure and the retry');
        $this->assertSame(1, count(array_filter($this->log, fn ($l) => $l === 'hook.unseed')), 'a hook that finished is not run again');
        $this->assertGreaterThan($before - 1, count($this->log));
    }

    public function test_steps_done_before_a_failure_are_not_run_again_on_resume(): void
    {
        $this->failAt = 'database';
        try {
            $this->sequence(true, $this->hooks())->deprovision($this->request());
        } catch (DeprovisioningException) {
        }
        $this->failAt = null;
        $this->log = [];
        $this->sequence(true, $this->hooks())->deprovision($this->request());

        $this->assertSame(['database.remove', 'hook.business', 'archive.tenant_profiles.' . self::TENANT, 'main.status=deprovisioned', 'authority.deprovisioned'], $this->log);
    }

    public function test_a_finished_tenant_is_never_touched_again_whatever_the_request_id(): void
    {
        $first = $this->sequence()->deprovision($this->request());
        $this->log = [];

        foreach ([self::REQ, self::REQ2] as $id) {
            $again = $this->sequence()->deprovision($this->request($id));
            $this->assertTrue($again->alreadyCompleted);
            $this->assertSame('removal-1', $again->databaseRemovalId, 'a caller that lost the first answer still learns it');
            $this->assertSame(self::REQ, $again->requestId, 'the ORIGINAL request id comes back');
        }
        $this->assertSame([], $this->log);
        $this->assertSame($first->tenantId, $again->tenantId);
    }

    public function test_a_different_request_while_the_first_is_unfinished_is_a_conflict(): void
    {
        $this->failAt = 'database';
        try {
            $this->sequence()->deprovision($this->request());
        } catch (DeprovisioningException) {
        }
        $this->failAt = null;
        $this->log = [];

        try {
            $this->sequence()->deprovision($this->request(self::REQ2));
            $this->fail('two removals must never interleave');
        } catch (DeprovisioningException $e) {
            $this->assertSame(DeprovisioningException::REASON_CONFLICT, $e->reasonCode);
        }
        $this->assertSame([], $this->log);
    }

    public function test_a_tenant_with_other_active_members_is_refused_before_anything_changes(): void
    {
        $this->activeIdentities = [self::IDENTITY, self::OTHER];
        try {
            $this->sequence()->deprovision($this->request());
            $this->fail('a shared tenant must be refused');
        } catch (DeprovisioningException $e) {
            $this->assertSame(DeprovisioningException::REASON_SHARED, $e->reasonCode);
        }
        $this->assertSame([], $this->log);
        $this->assertSame('provisioned', $this->tenantStatus);
        $this->assertSame([], $this->journal->requests(self::TENANT));
    }

    public function test_the_sole_owner_check_is_skipped_only_when_no_identity_is_named(): void
    {
        $this->activeIdentities = [self::IDENTITY, self::OTHER];
        $result = $this->sequence()->deprovision($this->request(self::REQ, null));
        $this->assertFalse($result->alreadyCompleted);
    }

    public function test_unknown_tenant_and_malformed_requests_are_refused_without_side_effects(): void
    {
        $this->tenantStatus = '';
        $bad = [
            new DeprovisionRequest('not-a-uuid', self::REQ, self::IDENTITY, 'why', new \DateTimeImmutable('+1 year')),
            new DeprovisionRequest(self::TENANT, 'nope', self::IDENTITY, 'why', new \DateTimeImmutable('+1 year')),
            new DeprovisionRequest(self::TENANT, self::REQ, self::IDENTITY, '  ', new \DateTimeImmutable('+1 year')),
            new DeprovisionRequest(self::TENANT, self::REQ, '', 'why', new \DateTimeImmutable('+1 year')),
        ];
        foreach ($bad as $request) {
            try {
                $this->sequence()->deprovision($request);
                $this->fail('expected a refusal');
            } catch (DeprovisioningException $e) {
                $this->assertSame(DeprovisioningException::STEP_VALIDATE, $e->step);
            }
        }
        $this->assertSame([], $this->log);
        $this->assertSame([], $this->journal->requests(self::TENANT));
    }

    public function test_a_hook_failure_names_its_step_and_keeps_the_database_untouched(): void
    {
        $hooks = ['unseed_tenant' => static function (): array { throw new \RuntimeException('files service down'); }];
        try {
            $this->sequence(true, $hooks)->deprovision($this->request());
            $this->fail('expected a failure');
        } catch (DeprovisioningException $e) {
            $this->assertSame(DeprovisioningException::STEP_TENANT_DATA, $e->step);
        }
        $this->assertNotContains('database.remove', $this->log, 'the database is dropped only after the hook that archives what lives outside it');
    }

    public function test_the_journal_never_stores_the_failure_message(): void
    {
        $hooks = ['unseed_tenant' => static function (): array { throw new \RuntimeException('secret detail for ' . 'someone@example.test'); }];
        try {
            $this->sequence(true, $hooks)->deprovision($this->request());
        } catch (DeprovisioningException) {
        }
        $this->assertStringNotContainsString('someone@example.test', json_encode($this->journal->all()));
    }

    public function test_an_erase_after_in_the_past_or_too_near_is_refused_before_anything_changes(): void
    {
        foreach (['-1 day', 'now', '+2 days', '@0'] as $when) {
            $request = new DeprovisionRequest(self::TENANT, self::REQ, self::IDENTITY, 'why', new \DateTimeImmutable($when));
            try {
                $this->sequence()->deprovision($request);
                $this->fail("erase-after $when must be refused");
            } catch (DeprovisioningException $e) {
                $this->assertSame(DeprovisioningException::STEP_VALIDATE, $e->step);
                $this->assertStringContainsString('erase-after', $e->getMessage());
            }
        }
        $this->assertSame([], $this->log);
        $this->assertSame([], $this->journal->requests(self::TENANT));
    }

    public function test_a_rival_request_that_wins_the_atomic_claim_stops_this_one_with_a_conflict(): void
    {
        $this->journal->rivals[self::TENANT] = self::REQ2;
        try {
            $this->sequence()->deprovision($this->request(self::REQ));
            $this->fail('a request that lost the claim must not run');
        } catch (DeprovisioningException $e) {
            $this->assertSame(DeprovisioningException::REASON_CONFLICT, $e->reasonCode);
        }
        $this->assertSame([], $this->log, 'nothing ran');
    }

    public function test_the_stored_database_name_is_handed_to_the_remover(): void
    {
        $this->sequence()->deprovision($this->request());
        $this->assertSame('acme_tenant_22222222_2222_4222_8222_222222222222', $this->removerSawDb);
    }

    public function test_the_shared_refusal_code_is_the_one_the_spec_names(): void
    {
        $this->assertSame('shared_shop', DeprovisioningException::REASON_SHARED);
    }
}

/** In-memory journal with the real contract. */
final class InMemoryDeprovisionJournal implements DeprovisionJournal
{
    /** @var array<string,array<string,array{status:string,detail:array<string,mixed>}>> */
    private array $rows = [];
    /** @var list<string> */
    private array $order = [];

    public function steps(string $tenantId, string $requestId): array
    {
        return $this->rows["$tenantId|$requestId"] ?? [];
    }

    public function record(string $tenantId, string $requestId, string $step, string $status, array $detail = []): void
    {
        $key = "$tenantId|$requestId";
        $current = $this->rows[$key][$step]['status'] ?? null;
        if (in_array($current, ['done', 'skipped'], true)) {
            return; // the SQL function keeps the first result of a finished step
        }
        if (!isset($this->rows[$key])) {
            $this->order[] = $key;
        }
        $this->rows[$key][$step] = ['status' => $status, 'detail' => $detail];
    }

    /** @var array<string,string> tenant => request id that a rival process already holds (test hook) */
    public array $rivals = [];

    public function claim(string $tenantId, string $requestId): string
    {
        if (isset($this->rivals[$tenantId]) && $this->rivals[$tenantId] !== $requestId) {
            return $this->rivals[$tenantId];
        }
        foreach ($this->requests($tenantId) as $other) {
            $finished = in_array($this->rows["$tenantId|$other"]['status_deprovisioned']['status'] ?? null, ['done', 'skipped'], true);
            if ($other !== $requestId && !$finished) {
                return $other;
            }
        }
        $this->record($tenantId, $requestId, 'claim', 'done');
        return $requestId;
    }

    public function requests(string $tenantId): array
    {
        $out = [];
        foreach ($this->order as $key) {
            [$t, $r] = explode('|', $key);
            if ($t === $tenantId) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->rows;
    }
}
