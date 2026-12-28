<?php

declare(strict_types=1);

namespace StoneScriptPHP\Subscriptions;

use StoneScriptPHP\Routing\Router;
use StoneScriptPHP\Subscriptions\Routes\GetSubscriptionStatusRoute;
use StoneScriptPHP\Subscriptions\Routes\GetSubscriptionPlansRoute;
use StoneScriptPHP\Subscriptions\Routes\PostAdminActivateRoute;
use StoneScriptPHP\Subscriptions\Routes\PostRazorpayWebhookRoute;
use StoneScriptPHP\Subscriptions\Routes\PostSubscriptionOrderRoute;
use StoneScriptPHP\Subscriptions\Dto\SubscriptionOrderDto;
use StoneScriptPHP\Subscriptions\Dto\SubscriptionStatusDto;
use StoneScriptPHP\Subscriptions\Dto\SubscriptionPlanDto;
use StoneScriptPHP\Subscriptions\Dto\SubscriptionActivateResponseDto;
use StoneScriptPHP\Subscriptions\Dto\RazorpayWebhookAckDto;
use StoneScriptPHP\Binding\TypedArray;

/**
 * Subscription Route Registration
 *
 * Registers framework-level subscription routes. Platforms opt in by calling
 * SubscriptionRoutes::register() from their index.php.
 *
 * Usage in index.php:
 *
 *   SubscriptionRoutes::register($router, [
 *       'platform_code'           => 'my_trading_platform',
 *       'razorpay_webhook_secret' => $_ENV['RAZORPAY_WEBHOOK_SECRET'], // opt-in
 *       'admin_api_key'           => $_ENV['ADMIN_API_KEY'],           // opt-in
 *       'prefix'                  => '/subscription',                  // default
 *   ]);
 *
 * v9.17.2+: enabling razorpay_webhook (i.e. setting razorpay_webhook_secret)
 * ALSO requires passing `'payment_provider' => $driver` — an instance of
 * `StoneScriptPHP\Billing\Contracts\PaymentProvider` (e.g. `composer
 * require progalaxyelabs/stonescriptphp-payments` and wrap its Razorpay
 * driver in a small app-side adapter — `stonescriptphp-payments` is a
 * standalone library with its own contract, not this one; see
 * `Billing/README.md`'s bridging section).
 * register() throws at registration time if razorpay_webhook is enabled
 * without one. The framework never constructs a concrete driver itself —
 * see PostRazorpayWebhookRoute's docblock. No other Subscriptions feature
 * needs a PaymentProvider.
 *
 *   // Exclude public subscription paths from JWT middleware:
 *   $jwtMiddleware = new JwtAuthMiddleware([
 *       'excludedPaths' => array_merge(
 *           ExternalAuthRoutes::publicPaths($authOptions),
 *           SubscriptionRoutes::publicPaths($subOptions),
 *       ),
 *   ]);
 *
 *   // Enforce subscriptions after auth:
 *   $router->addMiddleware(new SubscriptionMiddleware(
 *       exempt_paths: SubscriptionRoutes::publicPaths($subOptions),
 *   ));
 *
 * Schema installation:
 *   Copy (or symlink) the SQL files returned by getSchemaFiles() into your
 *   platform's src/postgresql/main/postgresql/tables/, functions/ and migrations/ directories,
 *   then run `php stone migrate up`.
 *
 * @package StoneScriptPHP\Subscriptions
 */
class SubscriptionRoutes
{
    /**
     * Register all enabled subscription routes with the router.
     *
     * @param Router $router The router instance
     * @param array $options Configuration options (see SubscriptionConfig)
     * @return void
     */
    public static function register(Router $router, array $options = []): void
    {
        $config = new SubscriptionConfig($options);
        $prefix = $config->prefix;

        // Public routes (no JWT required)
        // service:'webhook' — client-generation exclusion (the client SDK contract
        // A3): a payment callback is never called by the generated Angular
        // client, so it's excluded from the emitted package outright rather
        // than typed for a consumer that will never invoke it.
        if ($config->isEnabled('razorpay_webhook')) {
            if ($config->paymentProvider === null) {
                throw new \InvalidArgumentException(
                    "SubscriptionRoutes::register(): razorpay_webhook is enabled (razorpay_webhook_secret "
                    . "is set) but no 'payment_provider' was given. Pass a "
                    . 'StoneScriptPHP\\Billing\\Contracts\\PaymentProvider instance — e.g. an adapter '
                    . "wrapping progalaxyelabs/stonescriptphp-payments's Razorpay driver (see Billing/README.md) "
                    . "— as \$options['payment_provider'] to SubscriptionRoutes::register()."
                );
            }

            $router->post(
                "$prefix/webhook/razorpay",
                new PostRazorpayWebhookRoute($config),
                middleware: [],
                isPublic: true,
                group: 'subscription',
                service: 'webhook',
                response: RazorpayWebhookAckDto::class,
            );
            log_debug("SubscriptionRoutes: Registered POST $prefix/webhook/razorpay (public)");
        }

        if ($config->isEnabled('admin_activate')) {
            $router->post(
                "$prefix/admin/activate",
                new PostAdminActivateRoute($config),
                middleware: [],
                isPublic: true,
                group: 'subscription',
                service: 'infra',
                response: SubscriptionActivateResponseDto::class,
            );
            log_debug("SubscriptionRoutes: Registered POST $prefix/admin/activate (X-Admin-Key)");
        }

        // Protected routes (JWT required)
        if ($config->isEnabled('checkout')) {
            if ($config->paymentProvider === null) {
                throw new \InvalidArgumentException(
                    "SubscriptionRoutes::register(): 'checkout' is enabled but no 'payment_provider' was given."
                );
            }
            $router->post(
                "$prefix/order",
                new PostSubscriptionOrderRoute($config),
                group: 'subscription',
                response: SubscriptionOrderDto::class,
            );
            log_debug("SubscriptionRoutes: Registered POST $prefix/order (protected)");
        }

        if ($config->isEnabled('status')) {
            $router->get(
                "$prefix/status",
                new GetSubscriptionStatusRoute($config),
                group: 'subscription',
                response: SubscriptionStatusDto::class,
            );
            log_debug("SubscriptionRoutes: Registered GET $prefix/status (protected)");
        }

        if ($config->isEnabled('plans')) {
            $router->get(
                "$prefix/plans",
                new GetSubscriptionPlansRoute($config),
                group: 'subscription',
                response: SubscriptionPlanDto::class,
                collection: true,
            );
            log_debug("SubscriptionRoutes: Registered GET $prefix/plans (protected)");
        }

        log_debug("SubscriptionRoutes: Registration complete with prefix '$prefix'");
    }

    /**
     * Get public paths (no JWT required) based on options.
     *
     * Pure function — computes paths WITHOUT registering routes.
     * Use this to build JwtAuthMiddleware excludedPaths.
     *
     * @param array $options Same options passed to register()
     * @return array List of public path strings
     */
    public static function publicPaths(array $options = []): array
    {
        $prefix = rtrim($options['prefix'] ?? '/subscription', '/');
        $paths = [];

        // Determine which public routes are enabled (mirror SubscriptionConfig logic)
        $hasWebhookSecret = !empty($options['razorpay_webhook_secret'])
            || !empty($options['razorpay_webhook']);
        $hasAdminKey = !empty($options['admin_api_key'])
            || !empty($options['admin_activate']);

        $webhookEnabled = $options['razorpay_webhook'] ?? $hasWebhookSecret;
        $adminEnabled   = $options['admin_activate']   ?? $hasAdminKey;

        if ($webhookEnabled) {
            $paths[] = "$prefix/webhook/razorpay";
        }
        if ($adminEnabled) {
            $paths[] = "$prefix/admin/activate";
        }

        return $paths;
    }

    /**
     * Get route definitions in the same format as routes.php.
     *
     * Returns ['GET' => ['/path' => HandlerClass::class], 'POST' => [...], ...]
     * Used by the client generator to include framework-level routes.
     *
     * Does NOT instantiate SubscriptionConfig (which may require Env/DB).
     * Reads prefix and feature toggles directly from the options array.
     *
     * @param array $options Same options passed to register()
     * @return array Route definitions grouped by HTTP method
     */
    public static function getRouteDefinitions(array $options = []): array
    {
        $prefix = rtrim($options['prefix'] ?? '/subscription', '/');

        $hasWebhookSecret = !empty($options['razorpay_webhook_secret']);
        $hasAdminKey = !empty($options['admin_api_key']);

        $features = [
            'status'           => $options['status'] ?? true,
            'plans'            => $options['plans'] ?? true,
            'razorpay_webhook' => $options['razorpay_webhook'] ?? $hasWebhookSecret,
            'admin_activate'   => $options['admin_activate'] ?? $hasAdminKey,
            'checkout'         => (bool) ($options['checkout'] ?? false),
        ];

        $isEnabled = fn(string $feature) => $features[$feature] ?? false;
        $routes = ['GET' => [], 'POST' => []];

        // v9.6.0: full array-config format (handler + group + service +
        // response DTO + collection) instead of a bare handler class string —
        // Router::normalizeRouteConfig() accepts both forms, so a platform's
        // routes.php merging these via
        // `array_merge($routes[$method] ?? [], SubscriptionRoutes::getRouteDefinitions(...)[$method] ?? [])`
        // keeps working unchanged, but now gets a typed, client-generatable
        // contract instead of assertGroupDeclared() hard-erroring on a
        // missing `group`.
        if ($isEnabled('razorpay_webhook')) {
            $routes['POST']["$prefix/webhook/razorpay"] = [
                'handler' => PostRazorpayWebhookRoute::class,
                'group' => 'subscription',
                'service' => 'webhook',
                'is_public' => true,
                'response' => RazorpayWebhookAckDto::class,
            ];
        }
        if ($isEnabled('admin_activate')) {
            $routes['POST']["$prefix/admin/activate"] = [
                'handler' => PostAdminActivateRoute::class,
                'group' => 'subscription',
                'service' => 'infra',
                'is_public' => true,
                'response' => SubscriptionActivateResponseDto::class,
            ];
        }
        if ($isEnabled('checkout')) {
            $routes['POST']["$prefix/order"] = [
                'handler' => PostSubscriptionOrderRoute::class,
                'group' => 'subscription',
                'response' => SubscriptionOrderDto::class,
            ];
        }
        if ($isEnabled('status')) {
            $routes['GET']["$prefix/status"] = [
                'handler' => GetSubscriptionStatusRoute::class,
                'group' => 'subscription',
                'response' => SubscriptionStatusDto::class,
            ];
        }
        if ($isEnabled('plans')) {
            $routes['GET']["$prefix/plans"] = [
                'handler' => GetSubscriptionPlansRoute::class,
                'group' => 'subscription',
                'response' => SubscriptionPlanDto::class,
                'collection' => true,
            ];
        }

        return $routes;
    }

    /**
     * Get absolute paths to the SQL schema files bundled with this module.
     *
     * Platforms that opt into the subscription module should copy (or symlink) these
     * files into their own postgresql/main/postgresql/tables/, functions/ and migrations/
     * directories, then run `php stone migrate up`.
     *
     * @return array{tables: TypedArray<string>, functions: TypedArray<string>, migrations: TypedArray<string>} Grouped by type
     */
    public static function getSchemaFiles(): array
    {
        $schemaDir = __DIR__ . '/Schema';

        return [
            'tables' => new TypedArray('string', [
                $schemaDir . '/tables/sub_010_subscription_plans.pgsql',
                $schemaDir . '/tables/sub_011_subscriptions.pgsql',
                $schemaDir . '/tables/sub_012_subscription_payments.pgsql',
                $schemaDir . '/tables/sub_013_subscription_orders.pgsql',
            ]),
            'functions' => new TypedArray('string', [
                $schemaDir . '/functions/_sub_tenant_uuid.pgsql',
                $schemaDir . '/functions/sub_get_status.pgsql',
                $schemaDir . '/functions/sub_activate.pgsql',
                $schemaDir . '/functions/sub_list_plans.pgsql',
                $schemaDir . '/functions/sub_find_by_email.pgsql',
                $schemaDir . '/functions/sub_get_plan.pgsql',
                $schemaDir . '/functions/sub_record_order.pgsql',
                $schemaDir . '/functions/sub_apply_order_payment.pgsql',
                $schemaDir . '/functions/sub_reverse_order_payment.pgsql',
            ]),
            'migrations' => new TypedArray('string', [
                $schemaDir . '/migrations/20261226_090000_sub_tenant_id_uuid.pgsql',
            ]),
        ];
    }
}
