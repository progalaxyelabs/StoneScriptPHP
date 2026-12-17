<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthConfig;
use StoneScriptPHP\Auth\ExternalAuth\ExternalAuthServiceClient;
use StoneScriptPHP\Auth\ExternalAuth\Routes\ProvisionTenantRoute;
use StoneScriptPHP\Env;
use StoneScriptPHP\Tenancy\TenantProvisioner;

/**
 * ProvisionTenantRoute (2026-08-12 investigation follow-up) — three real,
 * confirmed gaps fixed together:
 *
 *   #2 idempotency ordering: generateUuid() + provisioner->provision() ran
 *      UNCONDITIONALLY before idempotency_key was ever checked — a retry
 *      physically provisioned a new, orphaned tenant database every time.
 *      Fixed via findExistingTenantId() + the existing-tenant guard.
 *   #3 tenant_name: only store_name existed, contradicting the auth contract's own
 *      canonical field name — a spec-compliant client silently got a blank
 *      tenant name (reflection-based property injection drops unmatched
 *      keys with no error). Fixed by making tenant_name the only accepted
 *      field name (store_name later removed entirely).
 *   #5 oauth_state: missing entirely — a downstream platform needed it for
 *      its OAuth-signup-then-provision handoff (the auth contract) and had to
 *      reimplement provision-tenant from scratch in part because of this.
 *      Fixed via ExternalAuthServiceClient::promoteOAuthConnection().
 *
 * Uses fake ExternalAuthServiceClient/TenantProvisioner subclasses (no
 * network) — same "test seam via protected/overridable methods" discipline
 * this whole investigation is about.
 */
final class ProvisionTenantRouteBugFixesTest extends TestCase
{
    private array $envVarsSetByThisTest = [];

    protected function setUp(): void
    {
        $this->setEnvIfEmpty('DB_GATEWAY_URL', 'http://localhost:9000');
        $this->setEnvIfEmpty('DB_GATEWAY_PLATFORM', 'test-platform');
        $this->setEnvIfEmpty('AUTH_SERVICE_URL', 'http://localhost:3139');
        $this->setEnvIfEmpty('AUTH_ISSUER', 'http://localhost:3139');
        $ref = new \ReflectionClass(Env::class);
        $prop = $ref->getProperty('_instance');
        $prop->setValue(null, null);

        // findExistingTenantId()/oauth promote both need a raw Bearer token
        // via BaseExternalAuthRoute::getBearerToken() — outside a real web
        // server, getallheaders() returns nothing, so this is the only
        // reachable fallback in a PHPUnit process.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer test-raw-token';
    }

    protected function tearDown(): void
    {
        $ref = new \ReflectionClass(Env::class);
        $prop = $ref->getProperty('_instance');
        $prop->setValue(null, null);

        AuthContext::clear();
        unset($_SERVER['HTTP_AUTHORIZATION']);

        foreach ($this->envVarsSetByThisTest as $name) {
            putenv($name);
            unset($_ENV[$name]);
        }
        $this->envVarsSetByThisTest = [];
    }

    private function setEnvIfEmpty(string $name, string $value): void
    {
        if (empty(getenv($name))) {
            putenv("{$name}={$value}");
            $this->envVarsSetByThisTest[] = $name;
        }
    }

    private static string $signingKeyPath = '';

    /** Provision answers only with an API token it signs itself (no fallback to the auth service's token). */
    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        self::$signingKeyPath = tempnam(sys_get_temp_dir(), 'ssp-provision-key-');
        file_put_contents(self::$signingKeyPath, $pem);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$signingKeyPath);
    }

    /** @return array<string, string> */
    private static function signing(): array
    {
        return ['signing_private_key_path' => self::$signingKeyPath, 'signing_issuer' => 'https://api.testapp.test'];
    }

    private function config(): ExternalAuthConfig
    {
        return new ExternalAuthConfig([
            'provision_tenant' => true,
            'platform_secret'  => 'test-secret',
            'platform_code'    => 'testapp', // the guard fails closed without a platform code (15.0.0)
        ] + self::signing());
    }

    private function route(FakeExternalAuthServiceClient $client, ?SpyTenantProvisioner $provisioner = null): ProvisionTenantRoute
    {
        $config = $this->config();
        return new ProvisionTenantRoute($client, $config->hooks, $config, $provisioner);
    }

    private function routeWithBeforeProvisionHook(
        FakeExternalAuthServiceClient $client,
        ?SpyTenantProvisioner $provisioner,
        callable $beforeProvision
    ): ProvisionTenantRoute {
        $config = new ExternalAuthConfig([
            'provision_tenant' => true,
            'platform_secret'  => 'test-secret',
            'platform_code'    => 'testapp',
            'before_provision'  => $beforeProvision,
        ] + self::signing());
        return new ProvisionTenantRoute($client, $config->hooks, $config, $provisioner);
    }

    private function authenticatedUser(): void
    {
        AuthContext::setUser(new AuthenticatedUser(user_id: 'identity-1', email: 'owner@example.com', platform_code: 'testapp'));
    }

    // ── #3 tenant_name ───────────────────────────────────────────────────

    public function test_accepts_tenant_name_field(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertSame('Acme Store', $provisioner->lastData['tenant_name'] ?? null);
    }

    /**
     * store_name was removed entirely (2026-08-12) — see tenant_name's
     * property docblock. `required` enforcement now lives solely in
     * validation_rules() (checked by the Router against raw request input
     * BEFORE process() runs — see Router::executeHandler()), matching
     * idempotency_key's own pattern, not a manual guard inside process().
     * This is a router-edge concern, not testable via a direct process()
     * call — see test_validation_rules_requires_tenant_name() instead,
     * which pins the actual enforcement contract.
     */
    public function test_store_name_property_no_longer_exists(): void
    {
        $this->assertFalse(
            property_exists(ProvisionTenantRoute::class, 'store_name'),
            'store_name must be fully removed, not just deprecated — tenant_name is the only accepted field name'
        );
    }

    public function test_validation_rules_make_tenant_name_optional_and_the_key_required(): void
    {
        $route = $this->route(new FakeExternalAuthServiceClient());

        $rules = $route->validation_rules();

        $this->assertArrayHasKey('tenant_name', $rules);
        $this->assertStringStartsWith('optional', $rules['tenant_name']);
        $this->assertStringContainsString('required', $rules['idempotency_key']);
        $this->assertArrayNotHasKey('store_name', $rules);
    }

    // ── #2 existing-tenant guard ────────────────────────────────────────

    public function test_existing_tenant_same_name_replays_without_calling_provisioner(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => [
            ['tenant_id' => 'existing-tenant-99', 'tenant_name' => 'Acme Store', 'status' => 'active', 'is_tenant_owner' => true],
        ]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertFalse($provisioner->provisionCalled, 'provisioner->provision() must NOT run on an existing-tenant replay');
        $this->assertSame('existing-tenant-99', $client->lastCreateMembershipData['tenant_id'] ?? null);
    }

    /**
     * Name comparison is normalized (trim + casefold) — a genuine retry can
     * have trivial whitespace/case drift between two rapid-fire submits and
     * must still replay, not false-409.
     */
    public function test_existing_tenant_name_matches_case_and_whitespace_insensitively(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => [
            ['tenant_id' => 'existing-tenant-99', 'tenant_name' => '  Acme Store  ', 'status' => 'active', 'is_tenant_owner' => true],
        ]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'ACME STORE';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertFalse($provisioner->provisionCalled);
    }

    /**
     * Different name = not a retry — a genuine attempt to register a second,
     * differently-named tenant. Silently replaying the existing one would log
     * the identity into a store they didn't ask for with no indication their
     * real request was never created — so this returns 409, matching the
     * tenant_already_exists error code downstream platforms already use.
     */
    public function test_existing_tenant_different_name_returns_409_and_does_not_provision(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => [
            ['tenant_id' => 'existing-tenant-99', 'tenant_name' => 'Acme Store', 'status' => 'active', 'is_tenant_owner' => true],
        ]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Globex Shop';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('error', $res->status);
        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('tenant_already_exists', $res->data['error'] ?? null);
        $this->assertFalse($provisioner->provisionCalled, 'must not provision AND must not silently replay a differently-named existing tenant');
        $this->assertNull($client->lastCreateMembershipData, 'must not call createMembership() at all on the 409 path');
    }

    public function test_no_existing_tenant_runs_provisioner_normally(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => []];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $route->process();

        $this->assertTrue($provisioner->provisionCalled, 'a genuinely new tenant must still run the provisioner');
    }

    // ── BUGFIX (2026-08-17): is_tenant_owner must be sent explicit=true ───
    //
    // Confirmed in production: 35/36 live memberships had is_tenant_owner=
    // false, including tenant CREATORS — process() built $data without ever
    // setting this key, so auth silently defaulted it to false on every
    // single provision-tenant call. The identity creating a brand-new tenant
    // IS its owner, structurally, by construction — this must never be an
    // implicit default.

    public function test_provision_sends_explicit_is_tenant_owner_true_to_create_membership(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $route = $this->route($client, new SpyTenantProvisioner());
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $route->process();

        $this->assertArrayHasKey('is_tenant_owner', $client->lastCreateMembershipData ?? []);
        $this->assertTrue($client->lastCreateMembershipData['is_tenant_owner'] ?? null);
    }

    public function test_provision_sends_is_tenant_owner_true_even_on_replay(): void
    {
        // A replay (existing tenant, same name — see the existing-tenant
        // guard tests above) still calls createMembership() — must carry the
        // same explicit true, not silently drop the key on that path.
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => [
            ['tenant_id' => 'existing-tenant-99', 'tenant_name' => 'Acme Store', 'status' => 'active', 'is_tenant_owner' => true],
        ]];
        $route = $this->route($client, new SpyTenantProvisioner());
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $route->process();

        $this->assertTrue($client->lastCreateMembershipData['is_tenant_owner'] ?? null);
    }

    /** C6: an empty name must never replay a STAFF membership as the owner of that tenant. */
    public function test_legacy_empty_name_never_replays_a_staff_membership_as_owner(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => [
            ['tenant_id' => 'staff-tenant-1', 'tenant_name' => 'Somebody Elses', 'status' => 'active', 'is_tenant_owner' => false],
        ]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = '';
        $route->idempotency_key = 'idem-staff';

        $res = $route->process();

        // NEW-1: an active membership with no owner flag (staff, or a legacy creator) -> 409, never a build, never an owner replay.
        $this->assertSame(409, $res->httpStatusCode);
        $this->assertSame('membership_exists', $res->data['error'] ?? null);
        $this->assertNull($client->lastCreateMembershipData, 'no membership created');
        $this->assertFalse($provisioner->provisionCalled, 'no new tenant DB');
    }

    public function test_allow_additional_tenant_bypasses_the_guard(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        // Identity already has a tenant...
        $client->membershipsResponse = ['memberships' => [['tenant_id' => 'existing-tenant-99', 'status' => 'active']]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Second Business';
        $route->idempotency_key = 'idem-2';
        $route->allow_additional_tenant = true;

        $route->process();

        // ...but allow_additional_tenant=true means provision a genuinely NEW one anyway.
        $this->assertTrue($provisioner->provisionCalled, 'allow_additional_tenant=true must skip the existing-tenant guard');
        $this->assertNotSame('existing-tenant-99', $provisioner->lastData['tenant_id'] ?? null);
    }

    // ── before_provision + provisioner sequencing (2026-08-12 fix) ────────
    //
    // Was `elseif ($provisioner) {} elseif ($hook) {}` — mutually exclusive,
    // so before_provision was dead code for any real platform (every
    // platform on the modern path sets a provisioner). This is the seam a
    // platform COMPOSING this route (an IRouteHandler holding its own
    // `new ProvisionTenantRoute(...)` and delegating to process(), instead
    // of reimplementing the whole method) uses to merge its own
    // platform-specific fields into $data before the provisioner's
    // seedData() runs.

    public function test_before_provision_hook_and_provisioner_both_run_hook_data_reaches_provisioner(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->routeWithBeforeProvisionHook(
            $client,
            $provisioner,
            fn(array $data): array => ['state_id' => 12, 'biz_type' => 'medical_store']
        );
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertTrue($provisioner->provisionCalled, 'provisioner must still run after the hook');
        $this->assertNotNull($provisioner->lastData);
        $this->assertSame(12, $provisioner->lastData['state_id'] ?? null, 'hook-merged field must reach the provisioner');
        $this->assertSame('medical_store', $provisioner->lastData['biz_type'] ?? null);
    }

    public function test_before_provision_hook_returning_false_blocks_provisioner(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->routeWithBeforeProvisionHook(
            $client,
            $provisioner,
            fn(array $data) => false
        );
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('error', $res->status);
        $this->assertFalse($provisioner->provisionCalled, 'provisioner must not run when the hook rejects');
    }

    public function test_before_provision_hook_exception_blocks_provisioner(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->routeWithBeforeProvisionHook(
            $client,
            $provisioner,
            function (array $data): array {
                throw new \RuntimeException('hook blew up');
            }
        );
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('error', $res->status);
        $this->assertSame(500, $res->httpStatusCode);
        $this->assertFalse($provisioner->provisionCalled);
    }

    public function test_provisioner_only_no_hook_unchanged_behavior(): void
    {
        // Regression guard: the common case (provisioner set, no hook at all)
        // must behave exactly as before this fix.
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertSame(201, $res->httpStatusCode);
        $this->assertTrue($provisioner->provisionCalled);
    }

    /** N1: an auth version that does not send it omits is_tenant_owner → "can't tell": retryable 503, no replay, no build. */
    public function test_legacy_membership_row_without_is_tenant_owner_fails_closed_with_503(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->membershipsResponse = ['memberships' => [['tenant_id' => 'existing-tenant-99', 'tenant_name' => 'Acme Store', 'status' => 'active']]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-nofield';

        $res = $route->process();

        $this->assertSame(503, $res->httpStatusCode);
        $this->assertSame('tenant_lookup_failed', $res->data['error']);
        $this->assertFalse($provisioner->provisionCalled);
        $this->assertNull($client->lastCreateMembershipData ?? null);
    }

    public function test_membership_lookup_failure_fails_closed_with_503_and_builds_nothing(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->throwOnGetMemberships = true;
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $res = $route->process();

        $this->assertSame(503, $res->httpStatusCode, 'a failed existing-tenant lookup must fail CLOSED (a second build is worse than a retry)');
        $this->assertFalse($provisioner->provisionCalled);
    }

    // ── #5 oauth_state / promote ────────────────────────────────────────

    public function test_oauth_state_calls_promote_before_provisioning(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';
        $route->oauth_state = 'oauth-state-token-abc';

        $route->process();

        $this->assertSame('oauth-state-token-abc', $client->lastPromoteOauthState);
        $this->assertTrue($provisioner->provisionCalled);
    }

    public function test_oauth_promote_failure_returns_500_and_never_provisions(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->throwOnPromote = true;
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';
        $route->oauth_state = 'oauth-state-token-abc';

        $res = $route->process();

        $this->assertSame('error', $res->status);
        $this->assertSame(500, $res->httpStatusCode);
        $this->assertFalse($provisioner->provisionCalled, 'must not provision a tenant when OAuth promote fails');
    }

    /**
     * AuthServiceClient::executeCurl() only throws on a non-2xx HTTP status —
     * it never inspects the response body. A promote call that returns HTTP
     * 200 with {success:false} (a real, defensible response shape for a bad/
     * expired oauth_state, not a hypothetical — a downstream platform's own
     * hand-rolled version of this call already checked for it) must be
     * treated as a failure too, or a tenant gets provisioned with an orphaned
     * OAuth connection. Fixed 2026-08-12.
     */
    public function test_oauth_promote_returns_success_false_without_throwing_still_blocks_provisioning(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $client->promoteResult = ['success' => false, 'message' => 'oauth_state expired'];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';
        $route->oauth_state = 'oauth-state-token-abc';

        $res = $route->process();

        $this->assertSame('error', $res->status);
        $this->assertSame(500, $res->httpStatusCode);
        $this->assertFalse($provisioner->provisionCalled, 'must not provision when promote body reports success:false');
    }

    public function test_oauth_state_skipped_on_existing_tenant_replay(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        // tenant_name MUST match the request below — otherwise this hits the
        // 409-different-name path instead of a genuine replay, which would
        // also never call promote but for the wrong reason (false-green risk).
        $client->membershipsResponse = ['memberships' => [
            ['tenant_id' => 'existing-tenant-99', 'tenant_name' => 'Acme Store', 'status' => 'active', 'is_tenant_owner' => true],
        ]];
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';
        $route->oauth_state = 'oauth-state-token-abc';

        $res = $route->process();

        $this->assertSame('ok', $res->status, 'must be a genuine replay, not the 409-different-name path');
        $this->assertNull($client->lastPromoteOauthState, 'a replay already has its OAuth connection promoted from the original call');
    }

    public function test_no_oauth_state_never_calls_promote(): void
    {
        $this->authenticatedUser();
        $client = new FakeExternalAuthServiceClient();
        $provisioner = new SpyTenantProvisioner();
        $route = $this->route($client, $provisioner);
        $route->tenant_name = 'Acme Store';
        $route->idempotency_key = 'idem-1';

        $route->process();

        $this->assertNull($client->lastPromoteOauthState);
    }
}

/**
 * Fake ExternalAuthServiceClient — no network. Overrides the 3 methods
 * ProvisionTenantRoute actually calls (getMemberships, createMembership,
 * promoteOAuthConnection); everything else is unused by these tests.
 */
final class FakeExternalAuthServiceClient extends ExternalAuthServiceClient
{
    public array $membershipsResponse = ['memberships' => []];
    public bool $throwOnGetMemberships = false;
    public bool $throwOnPromote = false;

    public ?array $lastCreateMembershipData = null;
    public ?string $lastPromoteOauthState = null;

    public function __construct()
    {
        parent::__construct('http://auth.invalid', 'testplatform');
    }

    public function getMemberships(?string $authToken = null): array
    {
        if ($this->throwOnGetMemberships) {
            throw new \RuntimeException('auth service unreachable');
        }
        return $this->membershipsResponse;
    }

    public function createMembership(array $data, string $platformSecret): array
    {
        $this->lastCreateMembershipData = $data;
        return [
            'membership_id'  => 'mem-1',
            'tenant_id'      => $data['tenant_id'],
            'tenant_db_schema' => $data['tenant_db_schema'],
            'is_new_tenant'  => true,
            'access_token'   => 'fake-access-token',
        ];
    }

    /** @var array Overridable success/failure body — see promoteReturnsFailureBody test. */
    public array $promoteResult = ['success' => true];

    public function promoteOAuthConnection(string $oauthState, string $authToken): array
    {
        $this->lastPromoteOauthState = $oauthState;
        if ($this->throwOnPromote) {
            throw new \RuntimeException('promote failed');
        }
        return $this->promoteResult;
    }
}

/**
 * Spy TenantProvisioner — records whether provision() ran and with what
 * data, without touching a real gateway (createDatabase()/createTenantRecord()
 * overridden to no-op, matching TenantProvisioner's own documented override
 * seam — see its class docblock).
 */
final class SpyTenantProvisioner extends TenantProvisioner
{
    public bool $provisionCalled = false;
    public ?array $lastData = null;

    public function __construct()
    {
        parent::__construct('testplatform', 'tenant', 'http://gateway.invalid', 'admin-token');
    }

    protected function createTenantRecord(array $data): array
    {
        return $data;
    }

    protected function createDatabase(array $data): void
    {
        $this->provisionCalled = true;
        $this->lastData = $data;
    }

    protected function seedData(array $data): void
    {
    }
}
