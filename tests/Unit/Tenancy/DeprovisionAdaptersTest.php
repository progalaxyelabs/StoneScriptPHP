<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\AuditTrail\AuditTrail;
use StoneScriptPHP\Tenancy\Provisioning\AuditTrailRowArchiver;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseDeprovisionJournal;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseMainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisioningException;
use StoneScriptPHP\Tenancy\Provisioning\GatewayTenantDatabaseRemover;
use StoneScriptPHP\Tenancy\Provisioning\MainDbScope;

/**
 * The three adapters under TenantDeprovisioningSequence: gateway database remove, audit-trail row archive, SQL journal.
 *
 * @covers \StoneScriptPHP\Tenancy\Provisioning\GatewayTenantDatabaseRemover
 * @covers \StoneScriptPHP\Tenancy\Provisioning\AuditTrailRowArchiver
 * @covers \StoneScriptPHP\Tenancy\Provisioning\DatabaseDeprovisionJournal
 */
final class DeprovisionAdaptersTest extends TestCase
{
    private const TENANT = '22222222-2222-4222-8222-222222222222';
    private const REQ = '44444444-4444-4444-8444-444444444444';
    private const ACTOR = '11111111-1111-4111-8111-111111111111';
    private const TOKEN = 'teardown-token-value';

    /** @var list<array{string,string,string}> */
    private array $calls = [];

    private function remover(array $response, string $token = self::TOKEN): GatewayTenantDatabaseRemover
    {
        return new GatewayTenantDatabaseRemover('acme', 'http://gateway.test', $token, 'tenant', function (string $path, string $payload, string $bearer) use ($response): array {
            $this->calls[] = [$path, $payload, $bearer];
            return $response;
        });
    }

    public function test_remover_asks_the_gateway_to_remove_exactly_this_tenants_database(): void
    {
        $id = $this->remover([200, json_encode(['removal_id' => 'rm-1', 'status' => 'removed']), ''])->remove(self::TENANT, self::ACTOR, 'user asked');

        $this->assertSame('rm-1', $id);
        [$path, $payload, $bearer] = $this->calls[0];
        $this->assertSame('/teardown/database/remove', $path, 'the teardown-scope route, not the admin route');
        $this->assertSame(self::TOKEN, $bearer);
        $this->assertSame([
            'actor' => self::ACTOR, 'reason' => 'user asked', 'platform' => 'acme',
            'database' => 'acme_tenant_22222222_2222_4222_8222_222222222222',
        ], json_decode($payload, true), 'no allow_main: the teardown route rejects unknown fields');
    }

    public function test_remover_reads_a_wrapped_removal_id_and_believes_only_the_gateways_own_not_found(): void
    {
        $this->assertSame('rm-2', $this->remover([200, json_encode(['data' => ['removal_id' => 'rm-2']]), ''])->remove(self::TENANT, self::ACTOR, 'why'));
        $this->assertNull($this->remover([404, json_encode(['error' => 'not_found']), ''])->remove(self::TENANT, self::ACTOR, 'why'));
    }

    public function test_a_bare_404_from_a_wrong_url_or_proxy_is_not_believed(): void
    {
        foreach ([[404, ''], [404, '<html>nginx</html>'], [404, json_encode(['error' => 'route_not_found'])]] as $response) {
            try {
                $this->remover([$response[0], $response[1], ''])->remove(self::TENANT, self::ACTOR, 'why');
                $this->fail('a 404 that is not the gateway\'s not_found must fail');
            } catch (DeprovisioningException $e) {
                $this->assertSame(DeprovisioningException::STEP_DATABASE, $e->step);
            }
        }
    }

    public function test_a_stored_database_name_that_is_not_the_derived_one_is_refused_without_calling_the_gateway(): void
    {
        try {
            $this->remover([200, '{}', ''])->remove(self::TENANT, self::ACTOR, 'why', 'legacy_shop_db');
            $this->fail('a legacy name must stop the sequence');
        } catch (DeprovisioningException $e) {
            $this->assertSame(DeprovisioningException::STEP_DATABASE, $e->step);
        }
        $this->assertSame([], $this->calls);
        $this->assertSame('rm-3', $this->remover([200, json_encode(['removal_id' => 'rm-3']), ''])->remove(self::TENANT, self::ACTOR, 'why', 'acme_tenant_22222222_2222_4222_8222_222222222222'));
    }

    public function test_journal_claim_returns_the_holder_and_main_store_reads_the_database_name(): void
    {
        $journal = new DatabaseDeprovisionJournal(static fn (string $fn, array $a): array => $fn === 'framework_deprovision_claim' ? [['o_holder' => self::REQ]] : []);
        $this->assertSame(self::REQ, $journal->claim(self::TENANT, self::ACTOR));

        $store = new DatabaseMainTenantStore(static fn (string $fn, array $a): array => $fn === 'tenancy_get_tenant_db_name' ? [['o_tenant_db_name' => 'acme_tenant_x']] : []);
        $this->assertSame('acme_tenant_x', $store->getTenantDatabaseName(self::TENANT));
        $this->assertNull((new DatabaseMainTenantStore(static fn (): array => []))->getTenantDatabaseName(self::TENANT));
    }

    public function test_remover_never_calls_the_gateway_for_an_unsafe_id_or_without_a_token(): void
    {
        foreach ([[self::TENANT, ''], ['../../postgres', self::TOKEN], ['acme_main', self::TOKEN]] as [$tenant, $token]) {
            try {
                $this->remover([200, '{}', ''], $token)->remove($tenant, self::ACTOR, 'why');
                $this->fail('expected a refusal');
            } catch (DeprovisioningException $e) {
                $this->assertSame(DeprovisioningException::STEP_DATABASE, $e->step);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function test_remover_fails_closed_on_refusal_server_error_and_unreachable_gateway_without_leaking_the_token(): void
    {
        foreach ([[403, '{"error":"remove_disabled"}'], [409, '{"error":"remove_refused"}'], [500, '{}'], [200, false]] as [$status, $body]) {
            try {
                $this->remover([$status, $body, 'curl error'])->remove(self::TENANT, self::ACTOR, 'why');
                $this->fail("HTTP $status must fail");
            } catch (DeprovisioningException $e) {
                $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            }
        }
    }

    private function request(): DeprovisionRequest
    {
        return new DeprovisionRequest(self::TENANT, self::REQ, self::ACTOR, 'user asked', new \DateTimeImmutable('2027-12-07T00:00:00+00:00'), 'T-10810');
    }

    /** @param callable(?string,string,array):array $respond */
    private function archiver(callable $respond, array &$calls): AuditTrailRowArchiver
    {
        $trail = new AuditTrail(function (?string $tenant, string $fn, array $args) use ($respond, &$calls): array {
            $calls[] = [$tenant, $fn, $args];
            return $respond($tenant, $fn, $args);
        }, static fn (): ?string => null);
        return new AuditTrailRowArchiver($this->request(), $trail, new MainDbScope(static fn () => null, static function (): void {}, static fn (): bool => true));
    }

    public function test_archiver_deletes_through_the_audit_trail_with_group_equal_request_id_and_erase_after(): void
    {
        $calls = [];
        $moved = $this->archiver(static fn (): array => [['o_removal_group' => self::REQ, 'o_rows' => 3, 'o_tables' => '{"public.tenant_memberships": 3}']], $calls)
            ->archive('tenant_memberships', ['id' => 'm-1']);

        $this->assertSame(3, $moved);
        [$tenant, $fn, $args] = $calls[0];
        $this->assertNull($tenant, 'archives are written in the MAIN database');
        $this->assertSame('framework_audit_delete', $fn);
        $this->assertSame('public.tenant_memberships', $args[0]);
        $this->assertSame(self::ACTOR, $args[2]);
        $this->assertSame('user', $args[3]);
        $this->assertSame('user asked', $args[4]);
        $this->assertSame('T-10810', $args[5]);
        $this->assertSame(self::REQ, $args[6], 'request id');
        $this->assertSame(self::REQ, $args[11], 'removal group = request id');
        $this->assertSame('2027-12-07T00:00:00+00:00', $args[12], 'erase-after');
    }

    public function test_archiver_counts_a_row_that_is_already_archived_as_zero_but_rethrows_other_refusals(): void
    {
        $calls = [];
        $this->assertSame(0, $this->archiver(static function (): array { throw new \RuntimeException('framework_audit_not_found: public.tenant_memberships'); }, $calls)->archive('tenant_memberships', ['id' => 'gone']));
    }

    public function test_journal_calls_the_generated_functions_and_reads_rows_back(): void
    {
        $calls = [];
        $journal = new DatabaseDeprovisionJournal(function (string $fn, array $args) use (&$calls): array {
            $calls[] = [$fn, $args];
            return match ($fn) {
                'framework_deprovision_steps' => [['o_step' => 'memberships_archived', 'o_status' => 'done', 'o_detail' => '{"rows":2}']],
                'framework_deprovision_requests' => [['o_request_id' => self::REQ]],
                default => [],
            };
        });

        $journal->record(self::TENANT, self::REQ, 'memberships_archived', 'done', ['rows' => 2]);
        $this->assertSame(['memberships_archived' => ['status' => 'done', 'detail' => ['rows' => 2]]], $journal->steps(self::TENANT, self::REQ));
        $this->assertSame([self::REQ], $journal->requests(self::TENANT));
        $this->assertSame(['framework_deprovision_record', [self::TENANT, self::REQ, 'memberships_archived', 'done', '{"rows":2}']], $calls[0]);
    }

    public function test_main_store_lists_memberships_and_active_identities(): void
    {
        $store = new DatabaseMainTenantStore(static fn (string $fn, array $a): array => match ($fn) {
            'tenancy_list_membership_ids' => [['o_membership_id' => 'm-1'], ['o_membership_id' => 'm-2']],
            'tenancy_list_active_member_identities' => [['o_identity_id' => self::ACTOR]],
            default => [],
        });

        $this->assertSame(['m-1', 'm-2'], $store->listMembershipIds(self::TENANT));
        $this->assertSame([self::ACTOR], $store->listActiveMemberIdentities(self::TENANT));
    }
}
