<?php

declare(strict_types=1);

namespace StoneScriptPHP\Subscriptions\Routes;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\Subscriptions\SubscriptionCheckout;
use StoneScriptPHP\Subscriptions\SubscriptionConfig;

/**
 * POST /subscription/order (JWT) — body {"plan_code": "pro_yearly"}
 *
 * Creates the payment order for the authenticated tenant's subscription
 * purchase and records it server-side (SubscriptionCheckout). The tenant is
 * the JWT's tenant_id; the price and currency are the plan's. Returns what the
 * frontend needs to open the hosted checkout.
 *
 * Opt-in: SubscriptionRoutes::register($router, [..., 'checkout' => true]).
 * It needs the same 'payment_provider' as the webhook.
 *
 * @package StoneScriptPHP\Subscriptions\Routes
 */
class PostSubscriptionOrderRoute implements IRouteHandler
{
    public ?string $plan_code = null;

    public function __construct(private readonly SubscriptionConfig $config)
    {
    }

    public function validation_rules(): array
    {
        return [
            'plan_code' => 'required|string',
        ];
    }

    public function process(): ApiResponse
    {
        $user = auth();
        if (!$user) {
            return res_error('Authentication required', 401);
        }
        $tenantId = (string) ($user->tenant_id ?? '');
        if ($tenantId === '') {
            return res_error('Missing tenant_id in JWT claims', 400);
        }
        if ($this->config->paymentProvider === null || $this->config->platformCode === '') {
            return res_error('Server misconfiguration: no payment provider or platform_code', 503);
        }

        $planCode = trim((string) $this->plan_code);
        try {
            $checkout = new SubscriptionCheckout($this->config->paymentProvider, $this->config->platformCode);
            $order = $checkout->createOrder($tenantId, $planCode);
        } catch (\InvalidArgumentException $e) {
            return res_error("Plan '{$planCode}' cannot be bought", 404);
        } catch (\Throwable $e) {
            $correlationId = bin2hex(random_bytes(6));
            log_error('[Subscription Order] Error [correlation_id=' . $correlationId . ']: ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return res_error('Could not create the payment order (reference ' . $correlationId . ')');
        }

        return res_ok([
            'order_id' => $order->orderId,
            'plan_code' => $planCode,
            'amount_cents' => $order->amountMinorUnits,
            'currency' => $order->currency,
            'key_id' => $order->publishableKeyId,
        ]);
    }
}
