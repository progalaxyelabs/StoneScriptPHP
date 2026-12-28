<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\AuditTrail;

use PHPUnit\Framework\TestCase;
use StoneScriptDB\GatewayException;
use StoneScriptPHP\AuditTrail\AuditActor;
use StoneScriptPHP\AuditTrail\AuditOwnerVerifier;
use StoneScriptPHP\AuditTrail\AuditQuery;
use StoneScriptPHP\AuditTrail\AuditRecordsRoute;
use StoneScriptPHP\AuditTrail\AuditTrail;
use StoneScriptPHP\AuditTrail\AuditTrailException;
use StoneScriptPHP\AuditTrail\TenancyAuditOwnerVerifier;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\RequestLogging\RequestLogger;

/**
 * The framework audit trail's PHP API with the database replaced by a recorder: what is sent, to which database,
 * batching, the owner-only read gate and refusals. The SQL itself is covered by tests/sql/run-audit-trail-sql.sh and
 * the real-gateway E2E (tests/E2E/RealGatewayAuditTrailTest.php).
 */
final class AuditTrailTest extends TestCase
{
    private const TENANT = '11111111-1111-4111-8111-111111111111';
    private const OWNER = '22222222-2222-4222-8222-222222222222';
    private const STAFF = '33333333-3333-4333-8333-333333333333';
    private const GROUP = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

    /** @var list<array{0:?string,1:string,2:array<int,mixed>}> */
    private array $calls = [];
    private ?string $route = null;
    /** @var \Closure(?string,string,array<int,mixed>):array<mixed> */
    private \Closure $respond;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->route = null;
        $this->respond = static fn (): array => [['framework_audit_append' => 1]];
        AuthContext::clear();
        RequestLogger::reset();
        unset($_SERVER['HTTP_X_REQUEST_ID']);
        $_SERVER['HTTP_X_REQUEST_ID'] = 'req-test-1';
        AuditTrail::resetForTests();
    }

    protected function tearDown(): void
    {
        AuthContext::clear();
        AuditTrail::resetForTests();
        RequestLogger::reset();
        unset($_SERVER['HTTP_X_REQUEST_ID']);
    }

    private function trail(): AuditTrail
    {
        return (new AuditTrail(
            function (?string $tenant, string $fn, array $args): array {
                $this->calls[] = [$tenant, $fn, $args];
                return ($this->respond)($tenant, $fn, $args);
            },
            fn (): ?string => $this->route
        ))->withSource('GET /orders');
    }

    private function login(string $identity, ?string $tenant = self::TENANT): void
    {
        AuthContext::setUser(AuthenticatedUser::fromPayload(array_filter(['identity_id' => $identity, 'tenant_id' => $tenant])));
    }

    /** @return list<array<string,mixed>> */
    private function entries(int $call = 0): array
    {
        return json_decode((string) $this->calls[$call][2][6], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_create_update_retrieve_are_sent_in_one_call_after_the_request(): void
    {
        $this->login(self::OWNER);
        $this->route = self::TENANT;
        $audit = $this->trail();

        $audit->created('orders', ['id' => 7], 'new order', 'T-1');
        $this->assertTrue($audit->updated('orders', ['id' => 7], ['status' => 'open', 'total' => 5, 'note' => 'x'], ['status' => 'paid', 'total' => 5]));
        $audit->retrieved('orders', [['id' => 7], ['id' => 8]]);
        $audit->retrieved('public.orders', [['id' => 8], ['id' => 9]]);

        $this->assertSame([], $this->calls, 'nothing is written before the flush');
        $this->assertSame(3, $audit->pending());
        $audit->flush();

        $this->assertCount(1, $this->calls, 'one gateway call per request');
        [$tenant, $fn, $args] = $this->calls[0];
        $this->assertSame(self::TENANT, $tenant, 'written to the database the request is routed to');
        $this->assertSame('framework_audit_append', $fn);
        $this->assertSame([self::OWNER, 'user', 'req-test-1', 'GET /orders'], array_slice($args, 0, 4));
        $this->assertSame(self::TENANT, $args[5], 'tenant of the verified token');
        $this->assertSame([
            ['action' => 'create', 'table_schema' => 'public', 'table_name' => 'orders', 'row_pk' => ['id' => '7'], 'reason' => 'new order', 'source_task' => 'T-1'],
            ['action' => 'update', 'table_schema' => 'public', 'table_name' => 'orders', 'row_pk' => ['id' => '7'], 'changes' => ['status' => ['open', 'paid']]],
            ['action' => 'retrieve', 'table_schema' => 'public', 'table_name' => 'orders', 'row_pks' => [['id' => '7'], ['id' => '8'], ['id' => '9']]],
        ], $this->entries());
        $this->assertSame(0, $audit->pending());
    }

    public function test_an_update_that_changes_nothing_records_nothing(): void
    {
        $audit = $this->trail();
        $this->assertFalse($audit->updated('orders', ['id' => 1], ['a' => 1, 'b' => 'x'], ['a' => 1]));
        $this->assertSame(0, $audit->pending());
    }

    public function test_changes_keeps_only_changed_columns(): void
    {
        $this->assertSame(
            ['b' => ['x', 'y'], 'c' => [null, 3]],
            AuditTrail::changes(['a' => 1, 'b' => 'x', 'd' => 'kept'], ['a' => 1, 'b' => 'y', 'c' => 3])
        );
        $this->assertSame([], AuditTrail::changes(['a' => ['k' => 1]], ['a' => ['k' => 1]]), 'equal JSON values are unchanged');
        $this->assertSame([], AuditTrail::changes([], ['new_null' => null]), 'a new column written as NULL is not a change');
    }

    public function test_records_go_to_the_database_they_were_made_in(): void
    {
        $audit = $this->trail();
        $this->route = self::TENANT;
        $audit->created('orders', ['id' => 1]);
        $this->route = null;
        $audit->created('tenants', ['uuid' => self::TENANT]);
        $audit->flush();

        $this->assertCount(2, $this->calls);
        $this->assertSame(self::TENANT, $this->calls[0][0]);
        $this->assertNull($this->calls[1][0], 'main database');
        $this->assertSame('system', $this->calls[0][2][1], 'no verified identity: system actor');
    }

    public function test_acting_as_a_service_identity(): void
    {
        $audit = $this->trail()->actingAs(AuditActor::service('svc-test-cleaner'));
        $audit->created('orders', ['id' => 1]);
        $audit->flush();
        $this->assertSame(['svc-test-cleaner', 'service'], array_slice($this->calls[0][2], 0, 2));
    }

    public function test_a_failed_flush_never_throws_and_loses_nothing_silently(): void
    {
        $this->respond = static function (): array {
            throw new \RuntimeException('gateway down');
        };
        $audit = $this->trail();
        $audit->created('orders', ['id' => 1]);
        $this->assertSame(0, $audit->flush());
        $this->assertSame(0, $audit->pending());
    }

    public function test_a_large_request_flushes_early(): void
    {
        $audit = $this->trail();
        for ($i = 1; $i <= AuditTrail::MAX_BUFFERED; $i++) {
            $audit->created('orders', ['id' => $i]);
        }
        $this->assertCount(1, $this->calls);
        $this->assertCount(AuditTrail::MAX_BUFFERED, $this->entries());
        $this->assertSame(0, $audit->pending());
    }

    public function test_reads_of_many_keys_are_split_at_ten_thousand_per_record(): void
    {
        $audit = $this->trail();
        $audit->retrieved('orders', array_map(static fn (int $i): array => ['id' => $i], range(1, 10001)));
        $audit->flush();
        $entries = $this->entries();
        $this->assertCount(2, $entries);
        $this->assertCount(10000, $entries[0]['row_pks']);
        $this->assertSame([['id' => '10001']], $entries[1]['row_pks']);
    }

    public function test_bad_table_or_key_is_refused_before_anything_is_buffered(): void
    {
        $audit = $this->trail();
        foreach ([['orders; drop', ['id' => 1]], ['a.b.c', ['id' => 1]], ['orders', [1]], ['orders', []], ['orders', ['id' => [1]]]] as [$table, $pk]) {
            try {
                $audit->created($table, $pk);
                $this->fail("accepted $table");
            } catch (AuditTrailException $e) {
                $this->assertContains($e->reason(), ['framework_audit_unknown_table', 'framework_audit_invalid']);
            }
        }
        $this->assertSame(0, $audit->pending());
    }

    public function test_delete_sends_the_verified_actor_and_returns_the_removal(): void
    {
        $this->login(self::OWNER);
        $this->route = self::TENANT;
        $this->respond = static fn (): array => [['o_removal_group' => self::GROUP, 'o_rows' => 3, 'o_tables' => '{"public.orders": 1, "public.order_items": 2}']];
        $removal = $this->trail()->delete('orders', ['id' => 7], 'customer asked', 'T-9', 50);

        $this->assertSame(self::GROUP, $removal->removalGroup);
        $this->assertSame(3, $removal->rows);
        $this->assertSame(['public.orders' => 1, 'public.order_items' => 2], $removal->tables);
        [$tenant, $fn, $args] = $this->calls[0];
        $this->assertSame([self::TENANT, 'framework_audit_delete'], [$tenant, $fn]);
        $this->assertSame(['public.orders', '{"id":"7"}', self::OWNER, 'user', 'customer asked', 'T-9', 'req-test-1', 'GET /orders', null, self::TENANT, 50, null, null], $args);
    }

    public function test_delete_can_name_the_removal_group_and_the_erase_after_date(): void
    {
        $this->login(self::OWNER);
        $this->route = self::TENANT;
        $this->respond = static fn (): array => [['o_removal_group' => self::GROUP, 'o_rows' => 1, 'o_tables' => '{"public.orders": 1}']];
        $this->trail()->delete('orders', ['id' => 7], 'customer asked', null, 50, self::GROUP, new \DateTimeImmutable('2027-12-07T10:00:00+00:00'));

        $args = $this->calls[0][2];
        $this->assertSame([50, self::GROUP, '2027-12-07T10:00:00+00:00'], array_slice($args, 10));
    }

    public function test_delete_refuses_a_removal_group_that_is_not_a_uuid(): void
    {
        $this->login(self::OWNER);
        $this->expectException(AuditTrailException::class);
        $this->trail()->delete('orders', ['id' => 7], 'why', null, 50, 'not-a-uuid');
    }

    public function test_delete_needs_a_reason_and_a_sane_bound(): void
    {
        foreach ([[' ', 10], ['why', 0], ['why', 10001]] as [$reason, $max]) {
            try {
                $this->trail()->delete('orders', ['id' => 1], $reason, null, $max);
                $this->fail('accepted');
            } catch (AuditTrailException $e) {
                $this->assertSame(400, $e->getHttpStatusCode());
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function test_a_refusal_from_the_database_becomes_a_public_audit_exception(): void
    {
        $this->respond = static function (): array {
            throw new GatewayException('Gateway error', 500, null, [
                'error' => 'query_failed', 'app_code' => 'framework_audit_refused',
                'cause' => 'framework_audit_refused: foreign key x on public.notes is ON DELETE SET NULL',
            ]);
        };
        try {
            $this->trail()->delete('orders', ['id' => 1], 'why');
            $this->fail('no exception');
        } catch (AuditTrailException $e) {
            $this->assertSame('framework_audit_refused', $e->reason());
            $this->assertSame(422, $e->getHttpStatusCode());
            $this->assertStringNotContainsString('notes', $e->getMessage(), 'no schema detail in the public message');
        }
    }

    public function test_the_code_as_the_real_gateway_sends_it_is_mapped(): void
    {
        // Gateway 4.13 sends the cause only; the client parses the code WITH the separator ("..._restored:").
        $this->respond = static function (): array {
            throw new GatewayException('Gateway returned HTTP 500: query_failed', 500, null, [
                'error' => 'query_failed', 'database' => 'x_main', 'function' => 'framework_audit_restore', 'sqlstate' => 'P0001',
                'cause' => 'framework_audit_already_restored: ' . self::GROUP,
            ]);
        };
        try {
            $this->trail()->restore(self::GROUP, 'again');
            $this->fail('no exception');
        } catch (AuditTrailException $e) {
            $this->assertSame('framework_audit_already_restored', $e->reason());
            $this->assertSame(409, $e->getHttpStatusCode());
        }
    }

    public function test_deadlock_and_missing_functions_are_mapped(): void
    {
        $cases = [
            ['40P01', 'deadlock detected', 'framework_audit_conflict', 409],
            ['42883', 'function framework_audit_delete(text, jsonb) does not exist', 'framework_audit_unavailable', 503],
        ];
        foreach ($cases as [$state, $cause, $reason, $status]) {
            $this->respond = static function () use ($state, $cause): array {
                throw new GatewayException('Gateway returned HTTP 500: query_failed', 500, null, [
                    'error' => 'query_failed', 'function' => 'framework_audit_delete', 'sqlstate' => $state, 'cause' => $cause,
                ]);
            };
            try {
                $this->trail()->delete('orders', ['id' => 1], 'why');
                $this->fail("$state not mapped");
            } catch (AuditTrailException $e) {
                $this->assertSame([$reason, $status], [$e->reason(), $e->getHttpStatusCode()], $state);
            }
        }
    }

    public function test_an_unrelated_database_failure_is_rethrown_unchanged(): void
    {
        $boom = new \RuntimeException('connection refused');
        $this->respond = static function () use ($boom): array {
            throw $boom;
        };
        try {
            $this->trail()->delete('orders', ['id' => 1], 'why');
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertSame($boom, $e);
        }
    }

    public function test_restore_validates_the_group_and_sends_the_actor(): void
    {
        $this->respond = static fn (): array => [['o_rows' => 2, 'o_tables' => ['public.orders' => 2]]];
        $r = $this->trail()->actingAs(AuditActor::user('op-1'))->restore(self::GROUP, 'mistake');
        $this->assertSame([self::GROUP, 2], [$r->removalGroup, $r->rows]);
        $this->assertSame('framework_audit_restore', $this->calls[0][1]);
        $this->assertSame([self::GROUP, 'op-1', 'user', 'mistake'], array_slice($this->calls[0][2], 0, 4));

        $this->expectException(AuditTrailException::class);
        $this->trail()->restore('not-a-uuid', 'x');
    }

    public function test_restore_reports_the_secret_columns_it_could_not_restore(): void
    {
        $this->respond = static fn (): array => [[
            'o_rows' => 1, 'o_tables' => '{"public.users": 1}', 'o_blanked' => '{"public.users": ["password_hash", "api_key"]}',
            'o_skipped' => '{"public.staff_backup_codes": 2}',
        ]];
        $r = $this->trail()->restore(self::GROUP, 'mistake');
        $this->assertSame(['public.users' => ['password_hash', 'api_key']], $r->blankedColumns);
        $this->assertSame(['public.staff_backup_codes' => 2], $r->skippedRows);

        $this->respond = static fn (): array => [['o_rows' => 1, 'o_tables' => '{}', 'o_blanked' => '{}']];
        $this->assertSame([], $this->trail()->restore(self::GROUP, 'again')->blankedColumns);
    }

    // ------------------------------------------------------------------ owner-only reads

    private function verifier(bool $answer, ?\ArrayObject &$asked = null): AuditOwnerVerifier
    {
        $asked = new \ArrayObject();
        return new class ($answer, $asked) implements AuditOwnerVerifier {
            public function __construct(private bool $answer, private \ArrayObject $asked)
            {
            }

            public function isOwner(string $identityId, string $tenantId): bool
            {
                $this->asked[] = [$identityId, $tenantId];
                return $this->answer;
            }
        };
    }

    public function test_staff_of_any_role_is_refused_and_nothing_is_read(): void
    {
        AuthContext::setUser(AuthenticatedUser::fromPayload(['identity_id' => self::STAFF, 'tenant_id' => self::TENANT, 'role_id' => 'owner', 'roles' => ['owner', 'admin']]));
        AuditTrail::useOwnerVerifier($this->verifier(false, $asked));
        try {
            $this->trail()->query(new AuditQuery());
            $this->fail('staff read the audit trail');
        } catch (AuditTrailException $e) {
            $this->assertSame(403, $e->getHttpStatusCode());
        }
        $this->assertSame([[self::STAFF, self::TENANT]], $asked->getArrayCopy(), 'decided by the owner check, never by token roles');
        $this->assertSame([], $this->calls, 'the audit table was never touched');
    }

    public function test_no_identity_or_no_tenant_is_refused_without_asking(): void
    {
        AuditTrail::useOwnerVerifier($this->verifier(true, $asked));
        foreach ([null, self::OWNER] as $who) {
            AuthContext::clear();
            if ($who !== null) {
                $this->login($who, null);
            }
            try {
                $this->trail()->query(new AuditQuery());
                $this->fail('read allowed');
            } catch (AuditTrailException $e) {
                $this->assertSame('framework_audit_forbidden', $e->reason());
            }
        }
        $this->assertSame([], $asked->getArrayCopy());
        $this->assertSame([], $this->calls);
    }

    public function test_the_owner_reads_their_tenant_database_and_the_read_is_audited(): void
    {
        $this->login(self::OWNER);
        AuditTrail::useOwnerVerifier($this->verifier(true));
        $this->respond = static fn (?string $t, string $fn): array => $fn === 'framework_audit_query'
            ? [['o_id' => 41, 'o_action' => 'delete', 'o_table_schema' => 'public', 'o_table_name' => 'orders', 'o_record' => '{"id": 7, "total": 5}', 'o_row_pk' => '{"id": 7}'],
               ['o_id' => 40, 'o_action' => 'create', 'o_table_schema' => 'public', 'o_table_name' => 'orders', 'o_record' => null, 'o_row_pk' => '{"id": 7}']]
            : [['framework_audit_append' => 1]];
        $audit = $this->trail();
        $rows = $audit->query(new AuditQuery(table: 'orders', rowPk: ['id' => 7], limit: 2));

        $this->assertSame(['id' => 7, 'total' => 5], $rows[0]['record']);
        $this->assertSame(41, $rows[0]['id']);
        [$tenant, $fn, $args] = $this->calls[0];
        $this->assertSame([self::TENANT, 'framework_audit_query'], [$tenant, $fn], 'the owner\'s own tenant database');
        $this->assertSame(['public', 'orders', '{"id":"7"}', null, null, null, null, null, null, 2], $args, 'no tenant filter in the tenant database');

        // the read of audit records is recorded synchronously, before the rows are returned (no flush needed)
        $this->assertCount(2, $this->calls);
        $this->assertSame('framework_audit_append', $this->calls[1][1]);
        $this->assertSame(self::TENANT, $this->calls[1][0]);
        $this->assertSame([['action' => 'retrieve', 'table_schema' => 'public', 'table_name' => 'framework_audit_records', 'row_pks' => [['id' => '41'], ['id' => '40']]]], $this->entries(1));
        $this->assertSame(0, $audit->pending());
    }

    public function test_audit_records_are_not_returned_when_their_read_cannot_be_recorded(): void
    {
        $this->login(self::OWNER);
        AuditTrail::useOwnerVerifier($this->verifier(true));
        $this->respond = static function (?string $t, string $fn): array {
            if ($fn === 'framework_audit_query') {
                return [['o_id' => 41, 'o_record' => '{"secret": "x"}']];
            }
            throw new \RuntimeException('gateway down');
        };
        try {
            $this->trail()->query(new AuditQuery());
            $this->fail('unaudited audit read returned data');
        } catch (AuditTrailException $e) {
            $this->assertSame('framework_audit_unavailable', $e->reason());
            $this->assertSame(503, $e->getHttpStatusCode());
        }
    }

    public function test_the_owner_verifier_can_be_set_only_once(): void
    {
        $first = $this->verifier(false);
        AuditTrail::useOwnerVerifier($first);
        AuditTrail::useOwnerVerifier($first); // the same one again is harmless
        $this->expectException(\LogicException::class);
        AuditTrail::useOwnerVerifier($this->verifier(true));
    }

    public function test_main_scope_is_always_filtered_to_the_owners_tenant(): void
    {
        $this->login(self::OWNER);
        AuditTrail::useOwnerVerifier($this->verifier(true));
        $this->respond = static fn (): array => [];
        $this->trail()->query(new AuditQuery(scope: AuditQuery::SCOPE_MAIN, action: 'delete'));
        [$tenant, , $args] = $this->calls[0];
        $this->assertNull($tenant, 'main database');
        $this->assertSame(self::TENANT, $args[7], 'only this tenant\'s rows');
        $this->assertSame('delete', $args[4]);
    }

    public function test_the_default_owner_check_fails_closed(): void
    {
        $calls = 0;
        $yes = new TenancyAuditOwnerVerifier(static function (string $fn, array $args) use (&$calls): array {
            $calls++;
            return [['framework_audit_is_tenant_owner' => true]];
        });
        $this->assertTrue($yes->isOwner(self::OWNER, self::TENANT));
        $this->assertFalse($yes->isOwner('not-a-uuid', self::TENANT));
        $this->assertFalse($yes->isOwner(self::OWNER, "' OR 1=1 --"));
        $this->assertSame(1, $calls, 'malformed ids never reach the database');

        $this->assertFalse((new TenancyAuditOwnerVerifier(static fn (): array => [['framework_audit_is_tenant_owner' => false]]))->isOwner(self::OWNER, self::TENANT));
        $this->assertFalse((new TenancyAuditOwnerVerifier(static fn (): array => []))->isOwner(self::OWNER, self::TENANT));
        $this->assertFalse((new TenancyAuditOwnerVerifier(static function (): array {
            throw new \RuntimeException('function framework_audit_is_tenant_owner does not exist');
        }))->isOwner(self::OWNER, self::TENANT));
    }

    public function test_the_default_owner_check_asks_as_the_person_the_sql_function_answers_for(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../../../src/Templates/AuditTrail/main/functions/framework_audit_is_tenant_owner.pgsql.template');
        $php = (string) file_get_contents(__DIR__ . '/../../../src/AuditTrail/TenancyAuditOwnerVerifier.php');
        $this->assertStringContainsString("framework_assert_actor(p_actor, p_scope, 'user', ARRAY[p_identity_id]", $sql, 'the function handles the user scope, for the identity asked about');
        $this->assertStringContainsString('Actor::identity((string) $args[1])', $php, 'the identity asked about is the actor');
        $this->assertStringNotContainsString('Actor::platform()', $php, 'a system actor is refused by a user-scope function (scope_not_handled)');
    }

    public function test_the_read_route_parses_filters_and_is_owner_only(): void
    {
        $this->login(self::OWNER);
        AuditTrail::useOwnerVerifier($this->verifier(true));
        $this->respond = static fn (?string $t, string $fn): array => $fn === 'framework_audit_query' ? [['o_id' => 9], ['o_id' => 8]] : [];
        $route = new AuditRecordsRoute($this->trail());
        $route->table = 'orders';
        $route->pk = '{"id": 7}';
        $route->action = 'update';
        $route->from = '2026-11-01T00:00:00+00:00';
        $route->limit = '2';
        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertSame(8, $res->data['next_before_id']);
        $this->assertSame(['public', 'orders', '{"id":"7"}', null, 'update', '2026-11-01T00:00:00+00:00', null, null, null, 2], $this->calls[0][2]);

        $bad = new AuditRecordsRoute($this->trail());
        $bad->pk = '[1]';
        $this->expectException(AuditTrailException::class);
        $bad->process();
    }

    public function test_the_read_route_refuses_staff(): void
    {
        $this->login(self::STAFF);
        AuditTrail::useOwnerVerifier($this->verifier(false));
        $this->expectException(AuditTrailException::class);
        $this->expectExceptionCode(403);
        (new AuditRecordsRoute($this->trail()))->process();
    }

    public function test_audit_records_share_the_request_logs_request_id(): void
    {
        $this->assertSame('req-test-1', RequestLogger::requestId());
        RequestLogger::reset();
        $_SERVER['HTTP_X_REQUEST_ID'] = "bad id\nwith newline";
        $generated = RequestLogger::requestId();
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $generated, 'an unsafe header is not trusted');
        $this->assertSame($generated, RequestLogger::requestId(), 'one id per request');
    }

    public function test_the_actor_comes_from_the_verified_token(): void
    {
        $this->assertSame(['system', null], [AuditActor::fromAuthContext()->kind, AuditActor::fromAuthContext()->id]);
        $this->login(self::OWNER);
        $this->assertSame(['user', self::OWNER], [AuditActor::fromAuthContext()->kind, AuditActor::fromAuthContext()->id]);
        $this->expectException(\InvalidArgumentException::class);
        AuditActor::service(' ');
    }
}
