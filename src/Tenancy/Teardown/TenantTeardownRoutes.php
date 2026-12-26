<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

use StoneScriptPHP\Env;
use StoneScriptPHP\Routing\Router;
use StoneScriptPHP\Tenancy\Provisioning\AuditTrailRowArchiver;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseDeprovisionJournal;
use StoneScriptPHP\Tenancy\Provisioning\DatabaseMainTenantStore;
use StoneScriptPHP\Tenancy\Provisioning\DeprovisionRequest;
use StoneScriptPHP\Tenancy\Provisioning\GatewayTenantDatabaseRemover;
use StoneScriptPHP\Tenancy\Provisioning\TenantDeprovisioningSequence;

/**
 * Registers the endpoints the auth server calls when a person closes their account: the reverse of provision-tenant.
 *
 *   TenantTeardownRoutes::register($router, [
 *       'secret'  => fn (): string => (string) $env->TEARDOWN_INTERNAL_SECRET,  // shared with the auth server only
 *       'tenant'  => new AcmeTenantTeardown(),     // extends TenantTeardownHooks
 *       'account' => new AcmeAccountTeardown(),    // implements AccountTeardownHooks
 *   ]);
 *
 * | Endpoint                          | Does                                                                     |
 * |-----------------------------------|--------------------------------------------------------------------------|
 * | POST /internal/tenant/deprovision | takes one tenant out of service, archives, never plain-deletes           |
 * | POST /internal/account/revoke     | the identity's tokens stop working here; billing paused or cancelled     |
 * | POST /internal/account/unrevoke   | undoes a stop                                                            |
 * | POST /internal/account/detach     | archives the person's rows in tenants they do not own alone              |
 *
 * They carry no user token: add {@see publicPaths()} to the JWT middleware's excluded paths. Do not expose them in a browser
 * client. Removing the tenant database needs the platform's gateway TEARDOWN token (DB_GATEWAY_TEARDOWN_TOKEN, or option `gateway_teardown_token`).
 */
final class TenantTeardownRoutes
{
    private const TENANT_PATH = '/internal/tenant/deprovision';
    private const ACCOUNT_ACTIONS = [
        PostAccountTeardownRoute::REVOKE,
        PostAccountTeardownRoute::UNREVOKE,
        PostAccountTeardownRoute::DETACH,
    ];

    /**
     * @param array{
     *     secret: \Closure():string,
     *     tenant: TenantTeardownHooks,
     *     account: AccountTeardownHooks,
     *     gateway_teardown_token?: \Closure():string,
     *     sequence?: \Closure(DeprovisionRequest):TenantDeprovisioningSequence,
     * } $options all three of secret, tenant and account are required: an auth server that finds one endpoint missing cannot
     *            finish closing an account. `sequence` replaces the default wiring (tests, an own archiver).
     */
    public static function register(Router $router, array $options): void
    {
        /** @var array<string,mixed> $given what the platform really passed */
        $given = $options;
        foreach (['secret' => \Closure::class, 'tenant' => TenantTeardownHooks::class, 'account' => AccountTeardownHooks::class] as $key => $type) {
            if (!(($given[$key] ?? null) instanceof $type)) {
                throw new \InvalidArgumentException("TenantTeardownRoutes needs option '$key' ($type)");
            }
        }
        $hooks = $options['tenant'];
        $teardownToken = $options['gateway_teardown_token'] ?? static fn (): string => (string) (Env::get_instance()->DB_GATEWAY_TEARDOWN_TOKEN ?? '');
        $sequence = $options['sequence'] ?? static fn (DeprovisionRequest $r): TenantDeprovisioningSequence => self::sequence($r, $hooks, $teardownToken());

        $router->post(self::TENANT_PATH, new PostTenantDeprovisionRoute($options['secret'], $hooks, $sequence), isPublic: true, group: 'internal', service: 'webhook');
        foreach (self::ACCOUNT_ACTIONS as $action) {
            $router->post("/internal/account/$action", new PostAccountTeardownRoute($options['secret'], $options['account'], $action), isPublic: true, group: 'internal', service: 'webhook');
        }
    }

    /** @return list<string> the paths that check the shared secret themselves instead of a user token */
    public static function publicPaths(): array
    {
        return [self::TENANT_PATH, ...array_map(static fn (string $a): string => "/internal/account/$a", self::ACCOUNT_ACTIONS)];
    }

    private static function sequence(DeprovisionRequest $request, TenantTeardownHooks $hooks, #[\SensitiveParameter] string $teardownToken): TenantDeprovisioningSequence
    {
        $env = Env::get_instance();
        $platform = trim((string) $env->DB_GATEWAY_PLATFORM);
        $url = trim((string) $env->DB_GATEWAY_URL);
        if ($platform === '' || $url === '' || trim($teardownToken) === '') {
            throw new TeardownNotConfiguredException('gateway URL, platform or teardown token is missing');
        }
        $store = new DatabaseMainTenantStore();
        return new TenantDeprovisioningSequence(
            $store,
            $store,
            new GatewayTenantDatabaseRemover($platform, $url, trim($teardownToken), trim((string) $env->DB_GATEWAY_TENANT_SCHEMA_NAME) ?: 'tenant'),
            new AuditTrailRowArchiver($request),
            new DatabaseDeprovisionJournal(),
            null,   // the caller IS the authority: it marks its own statuses after a 200
            [
                TenantDeprovisioningSequence::HOOK_UNSEED => $hooks->unseedTenant(...),
                TenantDeprovisioningSequence::HOOK_BUSINESS_ROWS => $hooks->archiveBusinessRows(...),
            ],
        );
    }
}
