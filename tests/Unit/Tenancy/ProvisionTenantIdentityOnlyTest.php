<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthConfig;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthServiceClient;
use StoneScriptPHP\Auth\ExternalAuth\Routes\ProvisionTenantRoute;
use StoneScriptPHP\Env;
use StoneScriptPHP\Tenancy\Provisioning\AuthTenancyClient;
use StoneScriptPHP\Tenancy\Provisioning\BuiltinMembershipAuthority;
use StoneScriptPHP\Tenancy\Provisioning\ExternalMembershipAuthority;
use StoneScriptPHP\Tenancy\Provisioning\MembershipAuthority;
use StoneScriptPHP\Tenancy\Provisioning\TenantProvisioningSequence;

require_once __DIR__ . '/TenancyFakes.php';

/**
 * An in-memory auth service that behaves like an external auth service implementing the 17.2 tenancy contract
 * (its tenant-create call): it REFUSES what auth refuses. The key is bound to the identity that first used it,
 * a half-built tenant resumes under any name, an auto provision returns an owned tenant, a removed/suspended owner
 * membership is never replayed, and an error is `{error: <code>}` with a 409. The identity is read from the bearer
 * token, which the tests set to `tok:<identity>`.
 */
final class AuthSim
{
    /** @var array<string,array{name:?string,status:string,creator:string,key:string,auto:bool,db:string}> */
    public array $tenants = [];
    /** @var array<string,array{tenant:string,identity:string,owner:bool,status:string}> */
    public array $memberships = [];
    public int $creates = 0;
    public bool $listFails = false;
    private int $n = 0;

    private function id(): string
    {
        $this->n++;
        return sprintf('00000000-0000-4000-8000-%012d', $this->n);
    }

    /** @return array{0:int,1:string} */
    public function transport(string $method, string $url, array $headers, ?string $body): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $identity = '';
        foreach ($headers as $h) {
            if (str_starts_with($h, 'Authorization: Bearer tok:')) {
                $identity = substr($h, strlen('Authorization: Bearer tok:'));
            }
        }
        $in = $body !== null ? (array) json_decode($body, true) : [];
        if ($method === 'POST' && $path === '/api/internal/tenants') {
            return $this->create($identity, $in);
        }
        if ($method === 'POST' && preg_match('#/tenants/([^/]+)/provisioned$#', $path, $m) === 1) {
            $this->tenants[$m[1]]['status'] = 'provisioned';
            return [200, '{}'];
        }
        if ($method === 'POST' && preg_match('#/tenants/([^/]+)/provisioning-failed$#', $path, $m) === 1) {
            $this->tenants[$m[1]]['status'] = 'provisioning_failed';
            return [200, '{}'];
        }
        if ($method === 'GET' && $path === '/api/internal/memberships') {
            if ($this->listFails) {
                return [503, '{"error":"unavailable"}'];
            }
            $rows = [];
            foreach ($this->memberships as $mid => $mem) {
                if ($mem['identity'] === $identity && $mem['status'] === 'active' && ($this->tenants[$mem['tenant']]['status'] ?? '') === 'provisioned') {
                    $rows[] = $this->row($mid, $mem);
                }
            }
            return [200, json_encode(['memberships' => $rows], JSON_THROW_ON_ERROR)];
        }
        if ($method === 'POST' && $path === '/api/internal/memberships/verify') {
            foreach ($this->memberships as $mid => $mem) {
                if ($mem['identity'] === $identity && $mem['tenant'] === ($in['tenant_id'] ?? '') && $mem['status'] === 'active'
                    && ($this->tenants[$mem['tenant']]['status'] ?? '') === 'provisioned') {
                    return [200, json_encode(['exists' => true] + $this->row($mid, $mem), JSON_THROW_ON_ERROR)];
                }
            }
            return [200, '{"exists":false}'];
        }
        return [404, '{"error":"not_found"}'];
    }

    /**
     * One row of the REAL GET /api/auth/memberships body (auth handlers/membership.rs MembershipListItem):
     * id, platform_code, tenant_id, tenant_slug, tenant_name, is_tenant_owner, status, joined_at.
     *
     * @return array<string,mixed>
     */
    public static function realRow(string $id, string $tenantId, string $name, bool $owner, string $status): array
    {
        return ['id' => $id, 'platform_code' => 'acme', 'tenant_id' => $tenantId, 'tenant_slug' => '', 'tenant_name' => $name,
            'is_tenant_owner' => $owner, 'status' => $status, 'joined_at' => '2026-12-17T00:00:00Z'];
    }

    /** @return array<string,mixed> */
    private function row(string $mid, array $mem): array
    {
        $t = $this->tenants[$mem['tenant']];
        return ['membership_id' => $mid, 'tenant_id' => $mem['tenant'], 'tenant_name' => $t['name'] ?? '', 'tenant_slug' => null,
            'tenant_db_name' => $t['db'], 'is_tenant_owner' => $mem['owner']];
    }

    /** @return array{0:int,1:string} */
    private function create(string $identity, array $in): array
    {
        $this->creates++;
        $key = (string) ($in['idempotency_key'] ?? '');
        $name = trim((string) ($in['tenant_name'] ?? ''));
        $name = $name === '' ? null : $name;
        $auto = ($in['auto_provision'] ?? false) === true;
        foreach ($this->tenants as $t) {
            if ($t['key'] === $key && $t['creator'] !== $identity) {
                return $this->err('idempotency_key_other_identity');
            }
        }
        foreach ($this->tenants as $tid => $t) {
            if ($t['key'] === $key && $t['creator'] === $identity) {
                if (in_array($t['status'], ['deprovisioning', 'deprovisioned'], true)) {
                    return $this->err('tenant_removed');
                }
                // N3 (auth): the membership check comes BEFORE any write (rename / status flip).
                $foundMid = null;
                foreach ($this->memberships as $mid => $mem) {
                    if ($mem['tenant'] === $tid && $mem['identity'] === $identity && $mem['owner'] && $mem['status'] === 'active') {
                        $foundMid = $mid;
                        break;
                    }
                }
                if ($foundMid === null) {
                    return $this->err('membership_inactive');
                }
                if (in_array($t['status'], ['provisioning', 'provisioning_failed'], true)) {
                    if ($name !== null) {
                        $this->tenants[$tid]['name'] = $name;
                    }
                } elseif ($t['name'] !== $name) {
                    return $this->err('idempotency_key_reused');
                }
                if ($t['status'] === 'provisioning_failed') {
                    $this->tenants[$tid]['status'] = 'provisioning';
                }
                return $this->ok($tid, $foundMid, false);
            }
        }
        if ($auto) {
            foreach ($this->memberships as $mid => $mem) {
                $st = $this->tenants[$mem['tenant']]['status'];
                if ($mem['identity'] === $identity && $mem['owner'] && $mem['status'] === 'active' && !in_array($st, ['deprovisioning', 'deprovisioned'], true)) {
                    // N2 (auth 9fa0ee7): a provisioning_failed owner tenant is resumed, like the key-match branch
                    if ($st === 'provisioning_failed') {
                        $this->tenants[$mem['tenant']]['status'] = 'provisioning';
                    }
                    return $this->ok($mem['tenant'], $mid, false);
                }
            }
        }
        $tid = $this->id();
        $mid = $this->id();
        $this->tenants[$tid] = ['name' => $name, 'status' => 'provisioning', 'creator' => $identity, 'key' => $key, 'auto' => $auto, 'db' => 'acme_tenant_' . str_replace('-', '_', $tid)];
        $this->memberships[$mid] = ['tenant' => $tid, 'identity' => $identity, 'owner' => true, 'status' => 'active'];
        return $this->ok($tid, $mid, true);
    }

    /** @return array{0:int,1:string} */
    private function ok(string $tid, string $mid, bool $new): array
    {
        return [$new ? 201 : 200, json_encode([
            'platform_tenant_id' => $tid, 'tenant_db_name' => $this->tenants[$tid]['db'], 'platform_tenant_membership_id' => $mid,
            'is_new_tenant' => $new, 'idempotent_replay' => !$new,
        ], JSON_THROW_ON_ERROR)];
    }

    /** @return array{0:int,1:string} */
    private function err(string $code): array
    {
        return [409, json_encode(['error' => $code], JSON_THROW_ON_ERROR)];
    }
}

/** Route with the tenant-database read and the token signing replaced; everything else is the real route. */
final class IdentityOnlyRoute extends ProvisionTenantRoute
{
    public ?TenantProvisioningSequence $sequence = null;
    public ?MembershipAuthority $authority = null;

    protected function legacyTenancy(): bool
    {
        return false;
    }

    protected function buildTenancySequence(): TenantProvisioningSequence
    {
        return $this->sequence ?? throw new \LogicException('no sequence');
    }

    protected function accessVerdict(string $tenantId, string $identityId): \StoneScriptPHP\Auth\Access\AccessVerdict
    {
        return \StoneScriptPHP\Auth\Access\AccessVerdict::ALLOWED;
    }

    protected function membershipAuthority(): MembershipAuthority
    {
        return $this->authority ?? throw new \LogicException('no authority');
    }

    protected function tenantAccess(string $tenantId, string $identityId): array
    {
        return ['roles' => ['owner'], 'privileges' => ['all']];
    }

    protected function mintTenantToken(string $identityId, string $tenantId, array $roles, string $email, string $displayName): ?string
    {
        return 'token-for-' . $tenantId;
    }

    public function takeLock(string $identityId): ?callable
    {
        return $this->acquireProvisionLock($identityId);
    }
}

/**
 * provision-tenant needs only a valid platform and a valid identity: optional tenant name, one tenant per
 * (identity, platform) enforced server-side, invitation_pending refusal, provision_in_progress for a concurrent
 * build, the key bound to its identity, fail-closed lookups, no replay of an inactive membership.
 *
 * @covers \StoneScriptPHP\Auth\ExternalAuth\Routes\ProvisionTenantRoute
 */
final class ProvisionTenantIdentityOnlyTest extends TestCase
{
    private const IDENTITY = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '22222222-2222-4222-8222-222222222222';

    private CallLog $log;
    private AuthSim $auth;
    private FakeMainStore $main;
    private FakeDatabases $databases;
    private FakeSeeder $seeder;
    /** @var list<string> */
    private array $touched = [];

    protected function setUp(): void
    {
        foreach (['DB_GATEWAY_URL' => 'http://gateway.invalid:9000', 'DB_GATEWAY_PLATFORM' => 'acme', 'AUTH_SERVICE_URL' => 'http://auth.invalid:3139', 'AUTH_ISSUER' => 'http://auth.invalid:3139'] as $k => $v) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
            $this->touched[] = $k;
        }
        (new \ReflectionProperty(Env::class, '_instance'))->setValue(null, null);
        $this->log = new CallLog();
        $this->auth = new AuthSim();
        $this->main = new FakeMainStore($this->log);
        $this->databases = new FakeDatabases($this->log);
        $this->seeder = new FakeSeeder($this->log);
    }

    protected function tearDown(): void
    {
        AuthContext::clear();
        unset($_SERVER['HTTP_AUTHORIZATION']);
        foreach ($this->touched as $k) {
            putenv($k);
            unset($_ENV[$k]);
        }
        (new \ReflectionProperty(Env::class, '_instance'))->setValue(null, null);
    }

    private function externalAuthority(): MembershipAuthority
    {
        return new ExternalMembershipAuthority(new AuthTenancyClient('https://auth.example.test', 'client-1', 'secret-1', $this->auth->transport(...)));
    }

    /** @param array<string,mixed> $options extra ExternalAuthConfig options (e.g. the pending_invitation hook) */
    private function route(string $name = '', string $key = 'key-1', array $options = [], string $identity = self::IDENTITY, ?MembershipAuthority $authority = null): IdentityOnlyRoute
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer tok:' . $identity;
        AuthContext::setUser(new AuthenticatedUser(user_id: $identity, email: 'owner@example.com', platform_code: 'acme'));
        $config = new ExternalAuthConfig(['provision_tenant' => true, 'platform_secret' => 'unused', 'platform_code' => 'acme'] + $options);
        $route = new IdentityOnlyRoute(new ExternalAuthServiceClient('http://auth.invalid:3139', 'acme'), $config->hooks, $config, null);
        $route->authority = $authority ?? $this->externalAuthority();
        $route->sequence = new TenantProvisioningSequence($route->authority, $this->main, $this->databases, $this->seeder, [], 'owner', 'acme');
        $route->tenant_name = $name;
        $route->idempotency_key = $key;
        return $route;
    }

    public function test_tenant_name_is_optional_in_the_validation_rules(): void
    {
        $rules = $this->route()->validation_rules();
        $this->assertStringStartsWith('optional', $rules['tenant_name']);
        $this->assertStringStartsWith('required', $rules['idempotency_key']);
    }

    public function test_an_empty_name_provisions_an_unnamed_tenant_and_tells_auth_it_is_automatic(): void
    {
        $res = $this->route('')->process();

        $this->assertSame('ok', $res->status);
        $this->assertSame(201, $res->httpStatusCode);
        $this->assertCount(1, $this->databases->created);
        $this->assertSame(1, $this->auth->creates);
        $tenant = array_values($this->auth->tenants)[0];
        $this->assertNull($tenant['name'], 'auth stores an unnamed tenant as NULL');
        $this->assertTrue($tenant['auto'], 'the default path is the automatic provision');
        $this->assertSame('provisioned', $tenant['status']);
        $this->assertSame('', array_values($this->main->tenants)[0]['name']);
    }

    public function test_the_same_key_twice_returns_the_same_tenant_with_one_database(): void
    {
        $first = $this->route()->process();
        $second = $this->route()->process();

        $this->assertSame(201, $first->httpStatusCode);
        $this->assertSame(200, $second->httpStatusCode);
        $this->assertSame($first->data['active_tenant']['id'], $second->data['active_tenant']['id']);
        $this->assertCount(1, $this->databases->created);
        $this->assertCount(1, $this->auth->tenants);
    }

    public function test_a_different_key_with_an_existing_membership_returns_that_tenant(): void
    {
        $first = $this->route('', 'key-A')->process();
        $second = $this->route('', 'key-B')->process();

        $this->assertSame($first->data['active_tenant']['id'], $second->data['active_tenant']['id']);
        $this->assertSame(200, $second->httpStatusCode);
        $this->assertSame(1, $this->auth->creates, 'the second call reaches auth for nothing: the owned tenant is listed');
        $this->assertCount(1, $this->databases->created);
    }

    public function test_an_auto_provision_for_an_identity_owning_a_tenant_auth_already_knows_returns_it(): void
    {
        // A tenant created by an older client under a random key, provisioned elsewhere: auth lists it as owned.
        $this->auth->tenants['t-old'] = ['name' => 'Old', 'status' => 'provisioned', 'creator' => self::IDENTITY, 'key' => 'random-old', 'auto' => false, 'db' => 'acme_tenant_x'];
        $this->auth->memberships['00000000-0000-4000-8000-0000000000aa'] = ['tenant' => 't-old', 'identity' => self::IDENTITY, 'owner' => true, 'status' => 'active'];
        $this->auth->tenants['t-old']['db'] = 'acme_tenant_x';

        $res = $this->route('', 'key-new')->process();

        $this->assertSame('t-old', $res->data['active_tenant']['id']);
        $this->assertSame(1, count($this->auth->tenants), 'no second tenant');
        $this->assertSame([], $this->databases->created);
    }

    public function test_an_explicit_additional_business_is_created_and_is_not_automatic(): void
    {
        $first = $this->route('One', 'key-A')->process();
        $route = $this->route('Two', 'key-B');
        $route->allow_additional_tenant = true;
        $second = $route->process();

        $this->assertSame(201, $second->httpStatusCode);
        $this->assertNotSame($first->data['active_tenant']['id'], $second->data['active_tenant']['id']);
        $this->assertCount(2, $this->auth->tenants);
        $this->assertFalse(array_values($this->auth->tenants)[1]['auto']);
    }

    public function test_a_named_request_that_matches_no_owned_tenant_is_refused(): void
    {
        $this->route('Acme')->process();

        $res = $this->route('Other Shop', 'key-2')->process();

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('tenant_already_exists', $res->data['error']);
    }

    public function test_a_pending_invitation_hook_wired_through_the_config_refuses_and_creates_nothing(): void
    {
        $seen = [];
        $hook = function (string $identityId, string $email) use (&$seen): bool {
            $seen = [$identityId, $email];
            return true;
        };

        $res = $this->route('', 'key-1', ['pending_invitation' => $hook])->process();

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('invitation_pending', $res->data['error']);
        $this->assertSame('invitation_pending', $res->errorCode);
        $this->assertSame([self::IDENTITY, 'owner@example.com'], $seen, 'the hook survived ExternalAuthConfig');
        $this->assertSame(0, $this->auth->creates);
        $this->assertSame([], $this->databases->created);
        $this->assertSame([], $this->main->tenants);
    }

    public function test_a_throwing_invitation_check_fails_closed_with_a_retryable_503(): void
    {
        $hook = static function (): bool {
            throw new \RuntimeException('invitations table unreachable');
        };

        $res = $this->route('', 'key-1', ['pending_invitation' => $hook])->process();

        $this->assertSame(503, $res->httpStatusCode);
        $this->assertSame('invitation_check_failed', $res->data['error']);
        $this->assertTrue($res->data['retryable']);
        $this->assertSame('5', $res->headers['Retry-After']);
        $this->assertSame(0, $this->auth->creates, 'no tenant');
        $this->assertSame([], $this->databases->created);
    }

    public function test_a_failing_membership_lookup_fails_closed_and_reserves_nothing(): void
    {
        $this->auth->listFails = true;

        $res = $this->route()->process();

        $this->assertSame(503, $res->httpStatusCode);
        $this->assertSame('tenant_lookup_failed', $res->data['error']);
        $this->assertTrue($res->data['retryable']);
        $this->assertSame(0, $this->auth->creates);
        $this->assertSame([], $this->databases->created);
    }

    public function test_a_half_built_tenant_resumes_even_with_a_new_client_key(): void
    {
        $this->seeder->failAt = 'seed_privileges';
        $failed = $this->route('', 'key-A')->process();
        $this->assertSame(500, $failed->httpStatusCode);
        $halfBuiltId = array_key_first($this->auth->tenants);

        $this->seeder->failAt = null;
        $resumed = $this->route('Named Later', 'key-B')->process();

        $this->assertSame('ok', $resumed->status);
        $this->assertSame($halfBuiltId, $resumed->data['active_tenant']['id']);
        $this->assertCount(1, $this->auth->tenants, 'no second reservation');
        $this->assertSame('Named Later', $this->auth->tenants[$halfBuiltId]['name'], 'the name given on the resume is stored');
        $this->assertCount(1, $this->main->tenants);
    }

    public function test_a_concurrent_duplicate_gets_retryable_provision_in_progress(): void
    {
        $holder = $this->route();
        $release = $holder->takeLock(self::IDENTITY);
        $this->assertNotNull($release);

        try {
            $res = $this->route()->process();
        } finally {
            $release();
        }

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('provision_in_progress', $res->data['error']);
        $this->assertTrue($res->data['retryable']);
        $this->assertSame('5', $res->headers['Retry-After']);
        $this->assertSame(0, $this->auth->creates, 'the second call starts no build');

        $this->assertSame(201, $this->route()->process()->httpStatusCode);
    }

    public function test_a_key_first_used_by_another_identity_is_a_409_not_a_500_and_not_their_tenant(): void
    {
        // allow_additional uses the client key as given, the only path where a key is shared across identities.
        $a = $this->route('A Shop', 'shared-key');
        $a->allow_additional_tenant = true;
        $first = $a->process();
        $this->assertSame(201, $first->httpStatusCode);

        $b = $this->route('B Shop', 'shared-key', [], self::OTHER);
        $b->allow_additional_tenant = true;
        $res = $b->process();

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('idempotency_key_other_identity', $res->data['error']);
        $this->assertCount(1, $this->auth->tenants, 'no new tenant and the first tenant is not attached to B');
    }

    public function test_a_key_first_used_by_another_identity_is_a_409_in_builtin_mode_too(): void
    {
        $builtin = new BuiltinMembershipAuthority('acme', $this->main, $this->main);
        $a = $this->route('A', 'shared-key', [], self::IDENTITY, $builtin);
        $a->allow_additional_tenant = true;
        $this->assertSame(201, $a->process()->httpStatusCode);

        $b = $this->route('B', 'shared-key', [], self::OTHER, $builtin);
        $b->allow_additional_tenant = true;
        $res = $b->process();

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('idempotency_key_other_identity', $res->data['error']);
        $this->assertCount(1, $this->main->tenants);
    }

    public function test_a_removed_owner_membership_is_never_replayed_into_a_token(): void
    {
        $first = $this->route()->process();
        $this->assertSame(201, $first->httpStatusCode);
        foreach (array_keys($this->auth->memberships) as $mid) {
            $this->auth->memberships[$mid]['status'] = 'removed';
        }

        $res = $this->route('', 'key-2')->process();

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('membership_inactive', $res->data['error']);
        $this->assertArrayNotHasKey('access_token', (array) $res->data);
        $this->assertCount(1, $this->auth->tenants, 'no second tenant either');
    }

    public function test_a_suspended_owner_membership_is_never_replayed_in_builtin_mode_either(): void
    {
        $builtin = new BuiltinMembershipAuthority('acme', $this->main, $this->main);
        $this->assertSame(201, $this->route('', 'key-1', [], self::IDENTITY, $builtin)->process()->httpStatusCode);
        $membershipId = $this->main->memberships[0]['id'];
        $this->main->membershipStatus[$membershipId] = 'suspended';
        $this->main->tenants[array_key_first($this->main->tenants)]['status'] = 'provisioned';

        $res = $this->route('', 'key-1', [], self::IDENTITY, $builtin)->process();

        $this->assertSame('error', $res->status);
        $this->assertArrayNotHasKey('access_token', (array) $res->data);
        $this->assertSame('membership_inactive', $res->data['error']);
    }

    public function test_a_removed_tenant_is_a_409_with_the_escape_hatch_not_a_500(): void
    {
        $first = $this->route()->process();
        $tid = $first->data['active_tenant']['id'];
        $this->auth->tenants[$tid]['status'] = 'deprovisioned';
        $this->main->setTenantStatus($tid, 'deprovisioned');

        $res = $this->route()->process();

        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('tenant_removed', $res->data['error']);
    }

    public function test_the_legacy_flow_never_replays_a_staff_membership_as_the_owner(): void
    {
        $client = new class ('http://auth.invalid:3139', 'acme') extends ExternalAuthServiceClient {
            public function getMemberships(?string $authToken = null): array
            {
                return ['memberships' => [
                    AuthSim::realRow('m1', 'staff-tenant', 'Somebody Else', false, 'active'),
                    AuthSim::realRow('m2', 'suspended-owner', 'Old', true, 'suspended'),
                    AuthSim::realRow('m3', 'own-tenant', 'Mine', true, 'active'),
                ]];
            }
        };
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer tok:' . self::IDENTITY;
        $config = new ExternalAuthConfig(['provision_tenant' => true, 'platform_secret' => 'unused', 'platform_code' => 'acme']);
        $route = new class ($client, [], $config, null) extends ProvisionTenantRoute {
            /** @return array{tenant_id:string,tenant_name:string}|null */
            public function existing(): ?array
            {
                return $this->findExistingMembership();
            }
        };

        $this->assertSame(['tenant_id' => 'own-tenant', 'tenant_name' => 'Mine'], $route->existing(), 'only the identity\'s OWN active owner membership');

        $none = new class ('http://auth.invalid:3139', 'acme') extends ExternalAuthServiceClient {
            public function getMemberships(?string $authToken = null): array
            {
                return ['memberships' => [['tenant_id' => 'staff-tenant', 'tenant_name' => 'Somebody Else']]];
            }
        };
        $route2 = new class ($none, [], $config, null) extends ProvisionTenantRoute {
            public function existing(): ?array
            {
                return $this->findExistingMembership();
            }
        };
        // A row without is_tenant_owner (an auth version that does not send it) = "can't tell": fail closed, not "not owner".
        $this->expectException(\UnexpectedValueException::class);
        $route2->existing();
    }

    public function test_legacy_creator_without_owner_flag_gets_409_membership_exists_and_no_build(): void
    {
        // 038 added is_tenant_owner DEFAULT false and never backfilled: old creators look like staff.
        $client = new class ('http://auth.invalid:3139', 'acme') extends ExternalAuthServiceClient {
            public int $created = 0;
            public function getMemberships(?string $authToken = null): array
            {
                return ['memberships' => [AuthSim::realRow('m1', 'old-tenant', 'Old Creator Co', false, 'active')]];
            }
            public function createMembership(array $data, ?string $authToken = null): array
            {
                $this->created++;
                return [];
            }
        };
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer tok:' . self::IDENTITY;
        $config = new ExternalAuthConfig(['provision_tenant' => true, 'platform_secret' => 'unused', 'platform_code' => 'acme']);
        $route = new class ($client, [], $config, null) extends ProvisionTenantRoute {
            public function existing(): ?array
            {
                return $this->findExistingMembership();
            }
        };
        $this->expectException(\DomainException::class);
        try {
            $route->existing();
        } finally {
            $this->assertSame(0, $client->created);
        }
    }

    public function test_inactive_only_memberships_do_not_trigger_membership_exists(): void
    {
        $client = new class ('http://auth.invalid:3139', 'acme') extends ExternalAuthServiceClient {
            public function getMemberships(?string $authToken = null): array
            {
                return ['memberships' => [AuthSim::realRow('m1', 'gone', 'Gone', false, 'removed')]];
            }
        };
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer tok:' . self::IDENTITY;
        $config = new ExternalAuthConfig(['provision_tenant' => true, 'platform_secret' => 'unused', 'platform_code' => 'acme']);
        $route = new class ($client, [], $config, null) extends ProvisionTenantRoute {
            public function existing(): ?array
            {
                return $this->findExistingMembership();
            }
        };
        $this->assertNull($route->existing());
    }

}
