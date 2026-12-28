<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptDB\GatewayClient;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\Billing\Contracts\PaymentProvider;
use StoneScriptPHP\Billing\Dto\CreateOrderRequest;
use StoneScriptPHP\Billing\Dto\CreateSubscriptionRequest;
use StoneScriptPHP\Billing\Dto\OrderResult;
use StoneScriptPHP\Billing\Dto\RefundRequest;
use StoneScriptPHP\Billing\Dto\RefundResult;
use StoneScriptPHP\Billing\Dto\SubscriptionResult;
use StoneScriptPHP\Billing\Dto\VerificationResult;
use StoneScriptPHP\Billing\Dto\VerifyRequest;
use StoneScriptPHP\Billing\Dto\WebhookEvent;
use StoneScriptPHP\Billing\Dto\WebhookRequest;
use StoneScriptPHP\Database;
use StoneScriptPHP\Db\GatewayTransport;
use StoneScriptPHP\Routing\Router;
use StoneScriptPHP\Subscriptions\Routes\PostSubscriptionOrderRoute;
use StoneScriptPHP\Subscriptions\SubscriptionCheckout;
use StoneScriptPHP\Subscriptions\SubscriptionConfig;
use StoneScriptPHP\Subscriptions\SubscriptionMiddleware;
use StoneScriptPHP\Subscriptions\SubscriptionRoutes;

/**
 * The server-side order step a subscription payment must go through before
 * the webhook will grant anything (SubscriptionCheckout + POST /subscription/order).
 */
final class SubscriptionCheckoutTest extends TestCase
{
    private CheckoutGatewayClient $gw;
    /** @var list<string> */
    private array $envSetHere = [];

    protected function setUp(): void
    {
        foreach (['DB_GATEWAY_URL' => 'http://gateway.invalid:9000', 'DB_GATEWAY_PLATFORM' => 'exampleapp'] as $k => $v) {
            if (empty(getenv($k))) {
                putenv("$k=$v");
                $this->envSetHere[] = $k;
            }
        }
        Database::clearFakeMode();
        $this->gw = new CheckoutGatewayClient();
        $ref = new \ReflectionClass(Database::class);
        $db = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('transport')->setValue($db, new GatewayTransport($this->gw));
        $ref->getProperty('_instance')->setValue(null, $db);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Database::class, '_instance'))->setValue(null, null);
        Database::clearFakeMode();
        AuthContext::clear();
        unset($_SERVER['REQUEST_URI']);
        foreach ($this->envSetHere as $k) {
            putenv($k);
        }
        $this->envSetHere = [];
    }

    public function test_create_order_charges_the_plan_price_and_records_the_order_server_side(): void
    {
        $provider = new RecordingOrderProvider();

        $order = (new SubscriptionCheckout($provider, 'exampleapp'))->createOrder('tenant-a', 'pro_yearly');

        $this->assertSame('order_srv_1', $order->orderId);
        $req = $provider->requests[0];
        $this->assertSame(499900, $req->amountMinorUnits, 'amount comes from the plan, never the client');
        $this->assertSame('INR', $req->currency);
        $this->assertLessThanOrEqual(40, strlen($req->receipt));
        $record = $this->gw->callsTo('sub_record_order');
        $this->assertCount(1, $record);
        $this->assertSame(['exampleapp', 'tenant-a', 'pro_yearly', 'order_srv_1', 499900, 'INR'], $record[0]);
        $this->assertNull($this->gw->getTenantId(), 'main-DB routing restored');
    }

    public function test_unpriced_or_unknown_plan_cannot_be_ordered(): void
    {
        $provider = new RecordingOrderProvider();
        foreach (['free', 'nope'] as $plan) {
            try {
                (new SubscriptionCheckout($provider, 'exampleapp'))->createOrder('tenant-a', $plan);
                $this->fail("plan {$plan} must be refused");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $provider->requests, 'no gateway order for a plan that cannot be bought');
        $this->assertSame([], $this->gw->callsTo('sub_record_order'));
    }

    public function test_provider_order_that_does_not_match_the_plan_is_not_recorded(): void
    {
        $provider = new RecordingOrderProvider(amountOverride: 100);

        $this->expectException(\RuntimeException::class);
        try {
            (new SubscriptionCheckout($provider, 'exampleapp'))->createOrder('tenant-a', 'pro_yearly');
        } finally {
            $this->assertSame([], $this->gw->callsTo('sub_record_order'));
        }
    }

    public function test_order_route_uses_the_jwt_tenant(): void
    {
        AuthContext::setUser(new AuthenticatedUser(user_id: 'identity-1', tenant_id: 'tenant-jwt'));
        $route = new PostSubscriptionOrderRoute(new SubscriptionConfig([
            'platform_code' => 'exampleapp',
            'payment_provider' => new RecordingOrderProvider(),
            'checkout' => true,
        ]));
        $route->plan_code = 'pro_yearly';

        $res = $route->process();

        $this->assertSame('ok', $res->status);
        $this->assertSame(['order_id' => 'order_srv_1', 'plan_code' => 'pro_yearly', 'amount_cents' => 499900, 'currency' => 'INR', 'key_id' => 'rzp_key'], $res->data);
        $this->assertSame('tenant-jwt', $this->gw->callsTo('sub_record_order')[0][1]);
    }

    public function test_order_route_requires_a_tenant(): void
    {
        $route = new PostSubscriptionOrderRoute(new SubscriptionConfig([
            'platform_code' => 'exampleapp',
            'payment_provider' => new RecordingOrderProvider(),
        ]));
        $route->plan_code = 'pro_yearly';

        $this->assertSame(401, $route->process()->httpStatusCode);
        AuthContext::setUser(new AuthenticatedUser(user_id: 'identity-1'));
        $this->assertSame(400, $route->process()->httpStatusCode);
        $this->assertSame([], $this->gw->callsTo('sub_record_order'));
    }

    public function test_order_route_refuses_an_unbuyable_plan(): void
    {
        AuthContext::setUser(new AuthenticatedUser(user_id: 'identity-1', tenant_id: 'tenant-jwt'));
        $route = new PostSubscriptionOrderRoute(new SubscriptionConfig([
            'platform_code' => 'exampleapp',
            'payment_provider' => new RecordingOrderProvider(),
        ]));
        $route->plan_code = 'free';

        $this->assertSame(404, $route->process()->httpStatusCode);
    }

    public function test_checkout_route_is_opt_in_and_needs_a_payment_provider(): void
    {
        $this->assertArrayNotHasKey('/subscription/order', SubscriptionRoutes::getRouteDefinitions([])['POST']);
        $this->assertArrayHasKey('/subscription/order', SubscriptionRoutes::getRouteDefinitions(['checkout' => true])['POST']);

        SubscriptionRoutes::register(new Router(), ['platform_code' => 'exampleapp', 'checkout' => true, 'payment_provider' => new RecordingOrderProvider()]);

        $this->expectException(\InvalidArgumentException::class);
        SubscriptionRoutes::register(new Router(), ['platform_code' => 'exampleapp', 'checkout' => true]);
    }

    public function test_expired_tenant_in_block_mode_can_still_start_a_renewal_order(): void
    {
        AuthContext::setUser(new AuthenticatedUser(user_id: 'identity-1', tenant_id: 'tenant-a'));
        $_SERVER['REQUEST_URI'] = '/subscription/order';
        $mw = new SubscriptionMiddleware(
            expiredMode: SubscriptionMiddleware::MODE_BLOCK,
            statusProvider: fn (string $t): array => ['status' => 'active', 'expires_at' => '2000-01-01T00:00:00Z', 'is_active' => false],
        );

        $res = $mw->handle(['method' => 'POST'], fn (array $r): ApiResponse => new ApiResponse('ok', 'passed', null, 200));

        $this->assertSame('passed', $res->message);
    }

    public function test_schema_files_ship_the_order_ledger(): void
    {
        $files = SubscriptionRoutes::getSchemaFiles();
        $all = array_map('basename', array_merge(iterator_to_array($files['tables']), iterator_to_array($files['functions'])));
        foreach (['sub_013_subscription_orders.pgsql', 'sub_record_order.pgsql', 'sub_apply_order_payment.pgsql', 'sub_reverse_order_payment.pgsql'] as $f) {
            $this->assertContains($f, $all);
        }
        foreach (array_merge(iterator_to_array($files['tables']), iterator_to_array($files['functions'])) as $path) {
            $this->assertFileExists($path);
        }
    }

    public function test_schema_files_list_every_bundled_sql_file(): void
    {
        $files = SubscriptionRoutes::getSchemaFiles();
        $schemaDir = dirname(__DIR__, 2) . '/src/Subscriptions/Schema';
        foreach (['tables', 'functions', 'migrations'] as $kind) {
            $shipped = array_map('basename', glob("$schemaDir/$kind/*.pgsql"));
            $listed = array_map('basename', iterator_to_array($files[$kind]));
            sort($shipped);
            sort($listed);
            $this->assertSame($shipped, $listed, "getSchemaFiles()['$kind'] must list every file the module ships");
        }
    }
}

final class CheckoutGatewayClient extends GatewayClient
{
    /** @var list<array{fn: string, params: array}> */
    public array $calls = [];

    public function __construct()
    {
        parent::__construct('http://gateway.invalid:9000', 'exampleapp', 'main', 'tenant');
    }

    public function callsTo(string $fn): array
    {
        return array_values(array_map(fn (array $c) => $c['params'], array_filter($this->calls, fn (array $c) => $c['fn'] === $fn)));
    }

    public function callFunction(string $function_name, #[\SensitiveParameter] array $params = []): array
    {
        // On the wire the framework sends [actor_id, actor_role, ...functionParams]: split the actor pair off so
        // 'params' stays the function's own parameters, and keep the pair so tests can assert who made the call.
        $all = array_values($params);
        if (count($all) < 2 || !is_string($all[0]) || $all[0] === '') {
            throw new \LogicException("CheckoutGatewayClient: call to {$function_name} carries no actor");
        }
        $p = array_slice($all, 2);
        $this->calls[] = ['fn' => $function_name, 'params' => $p, 'actor' => [$all[0], $all[1]]];
        $plans = [
            'pro_yearly' => ['plan_code' => 'pro_yearly', 'amount_cents' => 499900, 'currency' => 'inr', 'duration_days' => 365],
            'free' => ['plan_code' => 'free', 'amount_cents' => 0, 'currency' => 'INR', 'duration_days' => 30],
        ];
        $value = match ($function_name) {
            'sub_get_plan' => $p[0] === 'exampleapp' ? ($plans[$p[1]] ?? null) : null,
            'sub_record_order' => ['order_id' => $p[3], 'tenant_id' => $p[1], 'plan_code' => $p[2], 'status' => 'created'],
            default => throw new \RuntimeException("unexpected call to {$function_name}"),
        };
        return [[$function_name => $value === null ? null : json_encode($value)]];
    }
}

final class RecordingOrderProvider implements PaymentProvider
{
    /** @var list<CreateOrderRequest> */
    public array $requests = [];

    public function __construct(private readonly ?int $amountOverride = null)
    {
    }

    public function createOrder(CreateOrderRequest $req): OrderResult
    {
        $this->requests[] = $req;
        return new OrderResult('order_srv_1', $this->amountOverride ?? $req->amountMinorUnits, $req->currency, $req->receipt, 'rzp_key', 'created');
    }

    public function verifySignature(VerifyRequest $req): VerificationResult
    {
        throw new \LogicException('not used');
    }

    public function handleWebhook(WebhookRequest $req): WebhookEvent
    {
        throw new \LogicException('not used');
    }

    public function createSubscription(CreateSubscriptionRequest $req): SubscriptionResult
    {
        throw new \LogicException('not used');
    }

    public function cancelSubscription(string $subscriptionId): SubscriptionResult
    {
        throw new \LogicException('not used');
    }

    public function getSubscription(string $subscriptionId): SubscriptionResult
    {
        throw new \LogicException('not used');
    }

    public function refund(RefundRequest $req): RefundResult
    {
        throw new \LogicException('not used');
    }

    public function settlementModel(): string
    {
        return 'gateway';
    }
}
