<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Routing\IncomingRequest;
use StoneScriptPHP\Routing\RouteAccess;
use StoneScriptPHP\Routing\Router;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionMainStore;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\MainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\RowArchiver;
use StoneScriptPHP\Tenancy\Provisioning\TenantDatabaseRemover;
use StoneScriptPHP\Tenancy\Provisioning\TenantDeprovisioningSequence;
use StoneScriptPHP\TenantDatabaseUnavailableException;
use StoneScriptPHP\Tenancy\Teardown\AccountTeardownHooks;
use StoneScriptPHP\Tenancy\Teardown\OwnerOfLiveTenantException;
use StoneScriptPHP\Tenancy\Teardown\PostAccountTeardownRoute;
use StoneScriptPHP\Tenancy\Teardown\PostTenantDeprovisionRoute;
use StoneScriptPHP\Tenancy\Teardown\TeardownNotConfiguredException;
use StoneScriptPHP\Tenancy\Teardown\TenantTeardownHooks;
use StoneScriptPHP\Tenancy\Teardown\TenantTeardownRoutes;

require_once __DIR__ . '/TenantDeprovisioningSequenceTest.php';   // InMemoryDeprovisionJournal

/**
 * The endpoints the auth server calls to close an account: who may call them, what is refused before anything is touched, and
 * that repeating one request resumes it.
 *
 * @covers \StoneScriptPHP\Tenancy\Teardown\TenantTeardownRoutes
 * @covers \StoneScriptPHP\Tenancy\Teardown\PostTenantDeprovisionRoute
 * @covers \StoneScriptPHP\Tenancy\Teardown\PostAccountTeardownRoute
 */
final class TenantTeardownRoutesTest extends TestCase
{
    private const SECRET = 'shared-secret';
    private const TENANT = '22222222-2222-4222-8222-22222222222a';
    private const REQ = '44444444-4444-4444-8444-444444444444';
    private const IDENTITY = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '66666666-6666-4666-8666-666666666666';

    /** @var list<string> */
    public array $log = [];
    public ?string $failAt = null;
    public bool $databaseDown = false;
    public bool $retainedFails = false;
    public string $status = 'provisioned';
    /** @var list<string> */
    public array $members = [self::IDENTITY];
    public ?DeprovisionRequest $seen = null;
    private InMemoryDeprovisionJournal $journal;

    protected function setUp(): void
    {
        $this->journal = new InMemoryDeprovisionJournal();
        $_SERVER['HTTP_X_INTERNAL_SECRET'] = self::SECRET;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_INTERNAL_SECRET']);
    }

    /** @internal */
    public function did(string $what): void
    {
        if ($this->failAt === $what) {
            throw new \RuntimeException("forced $what");
        }
        $this->log[] = $what;
    }

    private function hooks(): TenantTeardownHooks
    {
        return new class($this) extends TenantTeardownHooks {
            public function __construct(private TenantTeardownRoutesTest $t) {}
            public function beforeTeardown(DeprovisionRequest $request): array { $this->t->seen = $request; $this->t->did('billing'); return ['cancelled' => 1]; }
            public function databaseRemoved(string $removalId, DeprovisionRequest $request): void { $this->t->did("dump $removalId"); }
            public function retained(DeprovisionRequest $request, \DateTimeImmutable $requestedAt): array { return $this->t->retainedFails ? throw new \RuntimeException('forced') : [['what' => 'invoices', 'anonymised' => true, 'until' => '2033-12-31']]; }
        };
    }

    private function sequence(): TenantDeprovisioningSequence
    {
        $main = $this->main();
        $remover = new class($this) implements TenantDatabaseRemover {
            public function __construct(private TenantTeardownRoutesTest $t) {}
            public function remove(string $platformTenantId, string $actorId, string $reason, ?string $storedDatabaseName = null): ?string { $this->t->did('database'); return 'removal-1'; }
        };
        $archiver = new class implements RowArchiver {
            public function archive(string $table, array $pk): int { return 1; }
        };
        return new TenantDeprovisioningSequence($main, $main, $remover, $archiver, $this->journal);
    }

    private function main(): MainTenantStore&DeprovisionMainStore
    {
        return new class($this) implements MainTenantStore, DeprovisionMainStore {
            public function __construct(private TenantTeardownRoutesTest $t) {}
            public function getTenantStatus(string $tenantId): ?string { return $this->t->databaseDown ? throw new TenantDatabaseUnavailableException() : $this->t->status; }
            public function upsertTenant(string $tenantId, string $name, ?string $slug, string $tenantDbName, string $createdByIdentityId): void {}
            public function setTenantStatus(string $tenantId, string $status): void { $this->t->status = $status; }
            public function createMembership(string $membershipId, string $tenantId, string $identityId, bool $isTenantOwner, ?string $invitedByIdentityId): void {}
            public function findMembership(string $tenantId, string $identityId): ?array { return null; }
            public function setMembershipStatus(string $membershipId, string $status, string $reason = '', string $actor = '', bool $ownerLoginDead = false): void {}
            public function mirrorMembershipStatus(string $membershipId, string $status, string $reason = '', string $actor = ''): void {}
            public function recordMirrorDrift(string $membershipId, string $authStatus): void {}
            public function clearMirrorDrift(string $membershipId): void {}
            public function listIdentityMemberships(string $identityId): array { return []; }
            public function listMembershipIds(string $tenantId): array { return []; }
            public function listActiveMemberIdentities(string $tenantId): array { return $this->t->databaseDown ? throw new TenantDatabaseUnavailableException() : $this->t->members; }
            public function getTenantDatabaseName(string $tenantId): ?string { return null; }
        };
    }

    /** @param array<string,mixed> $override */
    private function deprovision(array $override = [], ?\Closure $sequence = null, string $secret = self::SECRET): ApiResponse
    {
        $route = new PostTenantDeprovisionRoute(static fn (): string => $secret, $this->hooks(), $sequence ?? fn (): TenantDeprovisioningSequence => $this->sequence());
        $body = $override + [
            'request_id' => self::REQ, 'tenant_id' => strtoupper(self::TENANT), 'identity_id' => self::IDENTITY, 'mode' => 'delete',
            'reason' => 'user_requested', 'requested_at' => gmdate('Y-m-d\TH:i:s') . '.123456789+00:00', 'erase_after' => gmdate(DATE_RFC3339, time() + 40 * 86400),
        ];
        foreach ($body as $k => $v) {
            $route->$k = $v;
        }
        return $route->process();
    }

    public function test_a_tenant_is_taken_down_billing_first_and_its_dump_is_recorded(): void
    {
        $r = $this->deprovision();

        $this->assertSame('ok', $r->status, (string) $r->message);
        $this->assertSame(['billing', 'database', 'dump removal-1'], $this->log);
        $this->assertSame('completed', $r->data['state']);
        $this->assertSame('removal-1', $r->data['database_removal_id']);
        $this->assertSame(['step' => 'before_teardown', 'status' => 'done', 'detail' => ['cancelled' => 1]], $r->data['steps'][0]);
        $this->assertSame('status_deprovisioned', end($r->data['steps'])['step']);
        $this->assertSame('invoices', $r->data['retained'][0]['what']);
        $this->assertSame('deprovisioned', $this->status);
    }

    public function test_ids_are_lower_cased_and_the_archive_is_kept_at_least_a_year(): void
    {
        $this->deprovision();

        $this->assertSame(self::TENANT, $this->seen?->tenantId);
        $this->assertGreaterThan(new \DateTimeImmutable('+364 days'), $this->seen->eraseAfter);
    }

    public function test_a_back_dated_request_does_not_shorten_the_year(): void
    {
        $this->deprovision(['requested_at' => '2000-01-01T00:00:00Z']);

        $this->assertGreaterThan(new \DateTimeImmutable('+364 days'), $this->seen?->eraseAfter);
    }

    public function test_only_the_auth_server_may_call_and_nothing_is_touched_otherwise(): void
    {
        foreach (['wrong', '', null] as $given) {
            if ($given === null) {
                unset($_SERVER['HTTP_X_INTERNAL_SECRET']);
            } else {
                $_SERVER['HTTP_X_INTERNAL_SECRET'] = $given;
            }
            $this->assertSame(401, $this->deprovision()->httpStatusCode);
        }
        $_SERVER['HTTP_X_INTERNAL_SECRET'] = '';
        $this->assertSame(503, $this->deprovision(secret: '')->httpStatusCode, 'an unset secret never matches an empty header');
        $this->assertSame([], $this->log);
    }

    /** @return array<string,array{array<string,string>}> */
    public static function malformed(): array
    {
        return [
            'tenant id' => [['tenant_id' => 'x']], 'request id' => [['request_id' => '']], 'identity id' => [['identity_id' => 'x']],
            'mode' => [['mode' => 'stop']], 'reason' => [['reason' => 'because']], 'requested_at' => [['requested_at' => 'tomorrow']],
            'relative erase date' => [['erase_after' => '+2 years']], 'erase date in the past' => [['erase_after' => '1970-01-01T00:00:00Z']],
        ];
    }

    /** @param array<string,string> $field */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function test_a_malformed_request_is_refused_before_billing(array $field): void
    {
        $r = $this->deprovision($field);
        $this->assertSame([400, 'invalid_request'], [$r->httpStatusCode, $r->errorCode]);
        $this->assertSame([], $this->log);
    }

    public function test_a_shared_tenant_is_refused_before_billing(): void
    {
        $this->members = [self::IDENTITY, self::OTHER];
        $r = $this->deprovision();
        $this->assertSame([409, 'shared_shop'], [$r->httpStatusCode, $r->errorCode]);
        $this->assertSame([], $this->log);
        $this->assertSame('provisioned', $this->status);
    }

    public function test_another_unfinished_request_is_a_conflict_and_billing_is_untouched(): void
    {
        $this->failAt = 'database';
        $this->deprovision();
        $this->log = [];
        $r = $this->deprovision(['request_id' => self::OTHER]);
        $this->assertSame([409, 'request_conflict'], [$r->httpStatusCode, $r->errorCode]);
        $this->assertSame([], $this->log);
    }

    public function test_a_failed_billing_cancel_stops_everything(): void
    {
        $this->failAt = 'billing';
        $r = $this->deprovision();
        $this->assertSame([502, 'step_failed', 'before_teardown'], [$r->httpStatusCode, $r->errorCode, $r->data['failed_step']]);
        $this->assertSame([], $this->log);
        $this->assertSame('provisioned', $this->status);
    }

    public function test_a_failed_step_is_named_and_the_same_request_finishes_it(): void
    {
        $this->failAt = 'database';
        $r = $this->deprovision();
        $this->assertSame([502, 'database_removed'], [$r->httpStatusCode, $r->data['failed_step']]);

        $this->failAt = null;
        $this->assertSame('completed', $this->deprovision()->data['state']);
    }

    public function test_a_dump_that_could_not_be_recorded_is_recorded_by_the_retry(): void
    {
        $this->failAt = 'dump removal-1';
        $r = $this->deprovision();
        $this->assertSame([502, 'database_dump_recorded'], [$r->httpStatusCode, $r->data['failed_step']]);

        $this->failAt = null;
        $this->log = [];
        $again = $this->deprovision();
        $this->assertSame('already_completed', $again->data['state']);
        $this->assertSame(['billing', 'dump removal-1'], $this->log);
    }

    public function test_a_platform_without_the_gateway_token_answers_503(): void
    {
        $r = $this->deprovision(sequence: static fn () => throw new TeardownNotConfiguredException('x'));
        $this->assertSame([503, 'not_configured'], [$r->httpStatusCode, $r->errorCode]);
        $this->assertSame([], $this->log);
    }

    /** @param array<string,mixed> $body */
    private function throughTheRouter(array $body): ApiResponse
    {
        $router = new Router();
        TenantTeardownRoutes::register($router, [
            'secret' => static fn (): string => self::SECRET, 'tenant' => $this->hooks(), 'account' => $this->accountHooks(),
            'sequence' => fn (): TenantDeprovisioningSequence => $this->sequence(),
        ]);
        return $router->dispatch(new IncomingRequest('POST', '/internal/tenant/deprovision', ['Content-Type' => 'application/json'], [], $body));
    }

    /** A 401 here would tell the caller "refused, give the account back" about a half-removed tenant. */
    public function test_a_database_outage_during_a_retry_is_a_502_not_a_refusal(): void
    {
        $body = [
            'request_id' => self::REQ, 'tenant_id' => self::TENANT, 'identity_id' => self::IDENTITY, 'mode' => 'delete',
            'reason' => 'user_requested', 'requested_at' => gmdate(DATE_RFC3339), 'erase_after' => gmdate(DATE_RFC3339, time() + 400 * 86400),
        ];
        $this->failAt = 'database';
        $this->assertSame(502, $this->throughTheRouter($body)->httpStatusCode);

        $this->failAt = null;
        $this->databaseDown = true;
        $r = $this->throughTheRouter($body);
        $this->assertSame([502, 'step_failed'], [$r->httpStatusCode, $r->errorCode]);

        $this->databaseDown = false;
        $this->assertSame('completed', $this->throughTheRouter($body)->data['state']);
    }

    public function test_wrong_types_are_a_401_without_the_secret_and_a_400_with_it(): void
    {
        $wrong = ['request_id' => ['x'], 'tenant_id' => 7, 'identity_id' => null, 'mode' => true, 'reason' => [], 'requested_at' => 1, 'erase_after' => ['x']];
        $this->assertSame(400, $this->throughTheRouter($wrong)->httpStatusCode);
        unset($_SERVER['HTTP_X_INTERNAL_SECRET']);
        $this->assertSame(401, $this->throughTheRouter($wrong)->httpStatusCode);
        $this->assertSame([], $this->log);
    }

    public function test_a_finished_removal_stays_finished_when_the_retained_list_fails(): void
    {
        $this->retainedFails = true;
        $r = $this->deprovision();
        $this->assertSame(['ok', 'completed', []], [$r->status, $r->data['state'], $r->data['retained']]);
    }

    // ── The person's side ────────────────────────────────────────────────────

    private function accountHooks(): AccountTeardownHooks
    {
        return new class($this) implements AccountTeardownHooks {
            public function __construct(private TenantTeardownRoutesTest $t) {}
            public function revoke(string $identityId, string $reason): void { $this->t->did("revoke $reason"); }
            public function unrevoke(string $identityId): void { $this->t->did('unrevoke'); }
            public function detach(DeprovisionRequest $request): array
            {
                if ($this->t->members === []) {
                    throw new OwnerOfLiveTenantException();
                }
                $this->t->seen = $request;
                $this->t->did('detach');
                return ['tenants_detached' => 2];
            }
        };
    }

    /** @param array<string,string> $body */
    private function account(string $action, array $body = []): ApiResponse
    {
        $route = new PostAccountTeardownRoute(static fn (): string => self::SECRET, $this->accountHooks(), $action);
        foreach ($body + ['identity_id' => self::IDENTITY] as $k => $v) {
            $route->$k = $v;
        }
        return $route->process();
    }

    public function test_revoke_stops_by_default_deletes_when_told_and_unrevoke_undoes(): void
    {
        $this->assertSame('ok', $this->account('revoke')->status);
        $this->assertSame('ok', $this->account('revoke', ['reason' => 'delete'])->status);
        $this->assertSame('ok', $this->account('unrevoke')->status);
        $this->assertSame(['revoke stop', 'revoke delete', 'unrevoke'], $this->log);
        $this->assertSame(400, $this->account('revoke', ['reason' => 'pause'])->httpStatusCode);
    }

    public function test_detach_reports_counts_and_refuses_the_sole_owner_of_a_live_tenant(): void
    {
        $body = ['request_id' => self::REQ, 'requested_at' => gmdate(DATE_RFC3339), 'erase_after' => gmdate(DATE_RFC3339, time() + 400 * 86400)];
        $this->assertSame(['success' => true, 'tenants_detached' => 2], $this->account('detach', $body)->data);
        $this->assertSame(self::REQ, $this->seen?->requestId);

        $this->members = [];
        $r = $this->account('detach', $body);
        $this->assertSame([409, 'owner_of_live_tenant'], [$r->httpStatusCode, $r->errorCode]);
        $this->assertSame(400, $this->account('detach')->httpStatusCode);
    }

    public function test_a_failed_account_step_is_a_502_without_the_internal_message(): void
    {
        $this->failAt = 'unrevoke';
        $r = $this->account('unrevoke');
        $this->assertSame([502, 'step_failed'], [$r->httpStatusCode, $r->errorCode]);
        $this->assertStringNotContainsString('forced', $r->toJson());
        unset($_SERVER['HTTP_X_INTERNAL_SECRET']);
        $this->assertSame(401, $this->account('revoke')->httpStatusCode);
    }

    // ── Registration ─────────────────────────────────────────────────────────

    public function test_register_adds_every_endpoint_as_public_and_out_of_the_generated_client(): void
    {
        $router = new Router();
        TenantTeardownRoutes::register($router, ['secret' => static fn (): string => self::SECRET, 'tenant' => $this->hooks(), 'account' => $this->accountHooks()]);

        $meta = array_column($router->getRouteMeta(), null, 'path');
        $this->assertSame(TenantTeardownRoutes::publicPaths(), array_keys($meta));
        foreach ($meta as $m) {
            $this->assertSame(['POST', RouteAccess::PUBLIC, 'webhook'], [$m['method'], $m['access'], $m['service']]);
        }
    }

    public function test_register_refuses_a_half_wired_platform(): void
    {
        $this->expectExceptionMessage("needs option 'account'");
        TenantTeardownRoutes::register(new Router(), ['secret' => static fn (): string => self::SECRET, 'tenant' => $this->hooks()]);
    }
}
