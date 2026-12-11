<?php

declare(strict_types=1);

namespace StoneScriptPHP\Subscriptions;

use StoneScriptPHP\Billing\Contracts\PaymentProvider;
use StoneScriptPHP\Billing\Dto\CreateOrderRequest;
use StoneScriptPHP\Billing\Dto\OrderResult;

/**
 * Creates the payment order for a subscription purchase AND records it
 * server-side (table subscription_orders, function sub_record_order).
 *
 * This is the only way a payment can activate a subscription: the Razorpay
 * webhook (PostRazorpayWebhookRoute) looks a payment up ONLY by its order id
 * in subscription_orders. Tenant, plan, price and currency therefore always
 * come from what the server recorded here, never from checkout notes or the
 * payer's e-mail.
 *
 * Call it from an authenticated request, with the tenant taken from the
 * server-side session/JWT (never from the request body):
 *
 *   $checkout = new SubscriptionCheckout($paymentProvider, 'my_platform');
 *   $order = $checkout->createOrder($tenantIdFromJwt, 'pro_yearly');
 *   // hand $order->orderId, ->amountMinorUnits, ->currency,
 *   // ->publishableKeyId to the frontend checkout
 *
 * Or enable the ready-made route: SubscriptionRoutes::register($router,
 * [..., 'checkout' => true]) registers POST {prefix}/order (JWT, body
 * {"plan_code": "..."}), which does exactly this for the JWT's tenant.
 *
 * @package StoneScriptPHP\Subscriptions
 */
final class SubscriptionCheckout
{
    public function __construct(
        private readonly PaymentProvider $provider,
        private readonly string $platformCode,
    ) {
        if ($platformCode === '') {
            throw new \InvalidArgumentException('SubscriptionCheckout: platform_code is required');
        }
    }

    /**
     * @throws \InvalidArgumentException when the plan cannot be bought
     * @throws \RuntimeException when the provider returns an order that does not match the plan
     */
    public function createOrder(string $tenantId, string $planCode): OrderResult
    {
        $tenantId = trim($tenantId);
        $planCode = trim($planCode);
        if ($tenantId === '' || $planCode === '') {
            throw new \InvalidArgumentException('SubscriptionCheckout: tenant_id and plan_code are required');
        }

        $plan = SubscriptionDb::onMain(fn () => SubscriptionDb::callJson('sub_get_plan', [$this->platformCode, $planCode]));
        $amount = (int) ($plan['amount_cents'] ?? 0);
        $currency = strtoupper(trim((string) ($plan['currency'] ?? '')));
        if ($plan === null || $amount <= 0 || $currency === '' || (int) ($plan['duration_days'] ?? 0) <= 0) {
            throw new \InvalidArgumentException("SubscriptionCheckout: plan '{$planCode}' is not an active, priced plan");
        }

        $order = $this->provider->createOrder(new CreateOrderRequest(
            amountMinorUnits: $amount,
            currency: $currency,
            receipt: 'sub_' . bin2hex(random_bytes(12)),
            // Informational only (shown in the gateway dashboard). The webhook
            // never reads these back; it uses the server-side record below.
            notes: ['platform_code' => $this->platformCode, 'tenant_id' => $tenantId, 'plan_code' => $planCode],
        ));

        if ($order->orderId === '' || $order->amountMinorUnits !== $amount || strtoupper($order->currency) !== $currency) {
            throw new \RuntimeException('SubscriptionCheckout: the payment provider returned an order that does not match the plan price');
        }

        SubscriptionDb::onMain(fn () => SubscriptionDb::callJson('sub_record_order', [
            $this->platformCode,
            $tenantId,
            $planCode,
            $order->orderId,
            $amount,
            $currency,
        ]));

        return $order;
    }
}
