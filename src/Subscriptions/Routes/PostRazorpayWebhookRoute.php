<?php

declare(strict_types=1);

namespace StoneScriptPHP\Subscriptions\Routes;

use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Billing\Dto\WebhookRequest;
use StoneScriptPHP\Billing\Exceptions\SignatureVerificationException;
use StoneScriptPHP\Billing\Exceptions\WebhookException;
use StoneScriptPHP\Persistence\LogSanitizer;
use StoneScriptPHP\Subscriptions\SubscriptionConfig;
use StoneScriptPHP\Subscriptions\SubscriptionDb;
use StoneScriptPHP\Webhooks\WebhookQuarantine;

/**
 * POST /subscription/webhook/razorpay
 *
 * Receives Razorpay payment webhooks. Verifies the signature via an
 * INJECTED `StoneScriptPHP\Billing\Contracts\PaymentProvider` (v9.17.2+ —
 * the framework no longer hard-references any concrete payment package's
 * driver class directly; the consuming app builds a `PaymentProvider`
 * implementation — e.g. a small adapter wrapping the
 * `progalaxyelabs/stonescriptphp-payments` package's Razorpay driver
 * (`stonescriptphp-payments` is a standalone library with its own,
 * differently-namespaced contract —
 * see `Billing/README.md`'s bridging section for the adapter shape), or a
 * hand-rolled driver implementing this interface directly — and passes it
 * via `SubscriptionRoutes::register($router, ['payment_provider' =>
 * $driver, ...])`, which flows through `SubscriptionConfig::$paymentProvider`
 * to this route.
 *
 * PAYMENT BINDING (16.2.2+). A valid signature only proves Razorpay sent the
 * event. Everything in a payment that the payer can set in the browser
 * (checkout notes, e-mail, contact) is untrusted. So:
 *
 *   - A payment grants access ONLY through the server-side order record
 *     (table subscription_orders) that SubscriptionCheckout::createOrder()
 *     wrote when it created the order. The payment is resolved by its
 *     `order_id`; tenant, plan, price, currency and duration all come from
 *     that record (SQL: sub_apply_order_payment). Payment notes and the payer
 *     e-mail are never read.
 *   - The payment must be captured, in the order's currency and for the
 *     order's exact amount. One order buys one period: a second payment on an
 *     already-paid order grants nothing.
 *   - payment.captured and order.paid are both handled, in either order;
 *     the second one is an idempotent no-op.
 *   - A payment with no order record (an invoice, another product, a payment
 *     link on the same account) is not a subscription payment: it is ignored
 *     and logged, not quarantined.
 *   - refund.processed / payment.dispute.lost take away ONLY the unused part
 *     of the period the reversed payment bought (SQL:
 *     sub_reverse_order_payment). Partial refunds are recorded and leave
 *     access unchanged; a lost dispute is always a full reversal. A reversal
 *     that arrives BEFORE its capture was applied blocks the payment's order,
 *     so the late capture is refused (order_reversed) and quarantined.
 *     Reversals of payments that are not ours are ignored.
 *   - A payment that is not ours but carries subscription-looking checkout
 *     notes raises an alert for a human (the notes never grant anything).
 *   - Our own payments that cannot be applied automatically (amount or
 *     currency mismatch, a duplicate payment on a paid order, a reversal of a
 *     payment recorded before the order ledger existed, a database error) are
 *     quarantined via WebhookQuarantine for a human.
 *
 * Public endpoint (no JWT) — verified by Razorpay's signature via the
 * injected provider. Processes locally — no curl forwarding.
 *
 * @package StoneScriptPHP\Subscriptions\Routes
 */
class PostRazorpayWebhookRoute implements IRouteHandler
{
    public function __construct(private readonly SubscriptionConfig $config)
    {
    }

    public function validation_rules(): array
    {
        return [];
    }

    public function process(): ApiResponse
    {
        $rawBody = file_get_contents('php://input');
        $rawBody = is_string($rawBody) ? $rawBody : '';
        $signature = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

        $webhookSecret = $this->config->razorpayWebhookSecret ?? '';

        if (empty($webhookSecret)) {
            log_error('[Razorpay Webhook] razorpay_webhook_secret not configured');
            return res_error('Webhook not configured', 503);
        }

        // v9.17.2+: the framework no longer instantiates any concrete
        // driver itself — it only ever calls through the injected
        // `Billing\Contracts\PaymentProvider` port. `SubscriptionRoutes::
        // register()` already refuses to register this route without one
        // (fails loud at registration time), so reaching process() with a
        // null provider means the route was constructed directly,
        // bypassing register() — guard defensively rather than trust that.
        $driver = $this->config->paymentProvider;
        if ($driver === null) {
            log_error('[Razorpay Webhook] No PaymentProvider injected via SubscriptionConfig::$paymentProvider');
            return res_error(
                'Server misconfiguration: razorpay_webhook requires a PaymentProvider — build one '
                . '(e.g. an adapter wrapping composer require progalaxyelabs/stonescriptphp-payments\'s '
                . "Razorpay driver — see Billing/README.md) and pass it as 'payment_provider' => "
                . '$driver to SubscriptionRoutes::register()',
                503
            );
        }

        try {
            $event = $driver->handleWebhook(new WebhookRequest($rawBody, $signature));
        } catch (SignatureVerificationException $e) {
            log_error('[Razorpay Webhook] Signature verification FAILED: ' . LogSanitizer::describe($e));
            return res_error(empty($signature) ? 'Missing signature' : 'Invalid signature', 400);
        } catch (WebhookException $e) {
            // The driver verifies the signature BEFORE parsing JSON, so
            // reaching here means the signature was genuinely verified and
            // the body is what's malformed. Quarantine rather than drop:
            // never lose a signed payment event.
            WebhookQuarantine::quarantine(
                $this->config->platformCode ?? '',
                'razorpay',
                null,
                'Signature verified but body is not valid JSON',
                $this->requestHeaders(),
                ['raw_body_excerpt' => substr($rawBody, 0, 2000)]
            );
            log_error('[Razorpay Webhook] Invalid JSON payload — quarantined');
            return res_error('Invalid payload', 400);
        }

        log_error("[Razorpay Webhook] Event: {$event->providerEvent}");

        $this->dispatch($event->isPaymentCaptured() ? 'payment.captured' : $event->providerEvent, $event->raw);

        return res_ok(['status' => 'received']);
    }

    /**
     * Route one signature-verified event (the FULL decoded webhook envelope)
     * to its handler.
     */
    private function dispatch(string $eventName, array $payload): void
    {
        switch ($eventName) {
            case 'payment.captured':
            case 'order.paid':
                $this->handlePayment($eventName, $payload);
                return;
            case 'refund.processed':
                $this->handleRefundProcessed($payload);
                return;
            case 'payment.dispute.created':
            case 'payment.dispute.lost':
                $this->handleDispute($eventName, $payload);
                return;
            default:
                log_error("[Razorpay Webhook] Ignoring event: {$eventName}");
        }
    }

    /**
     * Current request headers, lowercased-key associative array — used only
     * to persist alongside a quarantined envelope (see WebhookQuarantine).
     */
    private function requestHeaders(): array
    {
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            return is_array($headers) ? $headers : [];
        }
        return [];
    }

    /**
     * payment.captured / order.paid — apply the payment to the subscription
     * order the SERVER recorded for its order_id, or ignore it.
     */
    private function handlePayment(string $eventName, array $payload): void
    {
        $payment = $payload['payload']['payment']['entity'] ?? [];
        $payment = is_array($payment) ? $payment : [];

        $paymentId = is_string($payment['id'] ?? null) ? trim($payment['id']) : '';
        $orderId = is_string($payment['order_id'] ?? null) ? trim($payment['order_id']) : '';

        if ($paymentId === '' || $orderId === '') {
            // Without both ids it cannot be tied to an order we created.
            log_error("[Razorpay Webhook] {$eventName} ignored: payment has no id or no order_id, so it is not a subscription order payment");
            return;
        }

        // order.paid also carries the order entity: it must be the payment's own order.
        $order = $payload['payload']['order']['entity'] ?? null;
        if (is_array($order) && isset($order['id']) && $order['id'] !== $orderId) {
            $this->quarantine($eventName, "Signed {$eventName} pairs payment {$paymentId} (order {$orderId}) with a different order entity — NOT applied", $payload);
            return;
        }

        $amount = is_int($payment['amount'] ?? null) ? $payment['amount'] : null;
        $currency = is_string($payment['currency'] ?? null) ? strtoupper(trim($payment['currency'])) : null;
        $status = is_string($payment['status'] ?? null) ? $payment['status'] : null;
        $method = is_string($payment['method'] ?? null) ? $payment['method'] : '';
        $platformCode = $this->config->platformCode ?? '';
        $ref = LogSanitizer::ref($paymentId);

        try {
            $result = SubscriptionDb::onMain(fn () => SubscriptionDb::callJson('sub_apply_order_payment', [
                $platformCode,
                $orderId,
                $paymentId,
                $status,
                $amount,
                $currency,
                $method,
                json_encode($payload),
            ]));
        } catch (\Throwable $e) {
            log_error("[Razorpay Webhook] Error applying payment {$ref}: " . LogSanitizer::describe($e));
            $this->quarantine($eventName, "Payment {$paymentId} (order {$orderId}) could not be applied (" . get_class($e) . ') — MANUAL REVIEW NEEDED', $payload);
            return;
        }

        $outcome = (string) ($result['result'] ?? '');
        $tenantRef = LogSanitizer::ref((string) ($result['tenant_id'] ?? ''));
        switch ($outcome) {
            case 'not_our_order':
                log_error("[Razorpay Webhook] {$eventName} ignored: payment={$ref} is not for a subscription order of this platform");
                $this->alertIfSubscriptionLooking($eventName, $payload, $ref);
                return;
            case 'applied':
                log_error("[Razorpay Webhook] Subscription ACTIVATED: platform={$platformCode}, tenant={$tenantRef}, plan=" . ($result['plan_code'] ?? '') . ", payment={$ref}");
                return;
            case 'already_applied':
                log_error("[Razorpay Webhook] Payment already applied (idempotent no-op): tenant={$tenantRef}, payment={$ref}");
                return;
            case 'payment_already_recorded':
                log_alert("[Razorpay Webhook] Payment {$ref} was already recorded by another path; order linked, no second period granted", [
                    'platform_code' => $platformCode,
                    'event' => $eventName,
                ]);
                return;
            default:
                // not_captured / currency_mismatch / amount_mismatch / order_already_paid /
                // order_reversed (a refund or lost dispute arrived before this capture) / unknown
                $this->quarantine(
                    $eventName,
                    "Payment {$paymentId} for subscription order {$orderId} was NOT applied ({$outcome}): "
                    . json_encode($result) . ' — MANUAL REVIEW NEEDED',
                    $payload
                );
        }
    }

    /**
     * A payment that is not for a recorded subscription order but whose notes
     * look like a subscription checkout (tenant_id / plan_code, or this
     * platform's code) usually means an app still creates its checkout orders
     * without SubscriptionCheckout: the customer paid and got nothing. Tell a
     * human. The notes are read ONLY to decide whether to alert; nothing is
     * granted from them and their values are not logged.
     */
    private function alertIfSubscriptionLooking(string $eventName, array $payload, string $ref): void
    {
        $platformCode = $this->config->platformCode ?? '';
        $matched = [];
        foreach (['payment', 'order'] as $entity) {
            $notes = $payload['payload'][$entity]['entity']['notes'] ?? null;
            if (!is_array($notes)) {
                continue;
            }
            // Not a subscription checkout at all: an invoice collection payment (its notes carry
            // invoice_ref and tenant_id), or a payment that belongs to another platform sharing the
            // same Razorpay account. Alerting on those would tell a human to grant a plan nobody bought.
            if (is_scalar($notes['invoice_ref'] ?? null) && trim((string) $notes['invoice_ref']) !== '') {
                return;
            }
            $notePlatform = is_scalar($notes['platform_code'] ?? null) ? trim((string) $notes['platform_code']) : '';
            if ($notePlatform !== '' && $notePlatform !== $platformCode) {
                return;
            }
            foreach (['tenant_id', 'plan_code'] as $key) {
                if (is_scalar($notes[$key] ?? null) && trim((string) $notes[$key]) !== '') {
                    $matched[$entity . '.notes.' . $key] = true;
                }
            }
            if ($platformCode !== '' && ($notes['platform_code'] ?? null) === $platformCode) {
                $matched[$entity . '.notes.platform_code'] = true;
            }
        }
        if ($matched === []) {
            return;
        }

        log_alert("[Razorpay Webhook] {$eventName}: payment {$ref} carries subscription checkout notes but its order was not "
            . 'recorded by SubscriptionCheckout, so NO subscription time was granted. If a customer paid for a plan, '
            . 'check the app\'s checkout and grant it by hand.', [
            'platform_code' => $platformCode,
            'event' => $eventName,
            'matched_notes' => implode(',', array_keys($matched)),
        ]);
    }

    /**
     * refund.processed — take away the time the refunded payment bought
     * (full refund) or record a partial refund (access unchanged).
     */
    private function handleRefundProcessed(array $payload): void
    {
        $refund = $payload['payload']['refund']['entity'] ?? [];
        $payment = $payload['payload']['payment']['entity'] ?? [];
        $refund = is_array($refund) ? $refund : [];
        $payment = is_array($payment) ? $payment : [];

        $paymentId = $refund['payment_id'] ?? ($payment['id'] ?? null);
        if (!is_string($paymentId) || $paymentId === '') {
            log_error('[Razorpay Webhook] refund.processed ignored: no payment id');
            return;
        }

        // Cumulative amount refunded on the payment (replays never double count).
        $total = null;
        if (is_int($payment['amount_refunded'] ?? null)) {
            $total = $payment['amount_refunded'];
        }
        if (is_int($refund['amount'] ?? null)) {
            $total = max($total ?? 0, $refund['amount']);
        }
        if (($payment['refund_status'] ?? null) === 'full' && is_int($payment['amount'] ?? null)) {
            $total = max($total ?? 0, $payment['amount']);
        }

        $this->reversePayment('refund.processed', $paymentId, 'refunded', $total, $payload);
    }

    /**
     * payment.dispute.lost — take away the time the disputed payment bought.
     * An opened dispute only alerts (it can still be won), and only for a
     * payment of ours.
     */
    private function handleDispute(string $providerEvent, array $payload): void
    {
        $dispute = $payload['payload']['dispute']['entity'] ?? [];
        $payment = $payload['payload']['payment']['entity'] ?? [];
        $dispute = is_array($dispute) ? $dispute : [];
        $payment = is_array($payment) ? $payment : [];
        $paymentId = $dispute['payment_id'] ?? ($payment['id'] ?? null);

        if (!is_string($paymentId) || $paymentId === '') {
            log_error("[Razorpay Webhook] {$providerEvent} ignored: no payment id");
            return;
        }

        if ($providerEvent === 'payment.dispute.lost') {
            // A lost dispute is a FULL reversal of the payment: the SQL takes
            // the whole order amount and ignores this figure (informational).
            $total = is_int($dispute['amount'] ?? null) ? $dispute['amount']
                : (is_int($payment['amount'] ?? null) ? $payment['amount'] : null);
            $this->reversePayment($providerEvent, $paymentId, 'chargeback', $total, $payload);
            return;
        }

        log_alert("[Razorpay Webhook] {$providerEvent} for payment " . LogSanitizer::ref($paymentId) . ' — access unchanged unless the dispute is lost', [
            'platform_code' => $this->config->platformCode ?? '',
            'event' => $providerEvent,
        ]);
    }

    private function reversePayment(string $event, string $paymentId, string $kind, ?int $total, array $payload): void
    {
        $platformCode = $this->config->platformCode ?? '';
        $ref = LogSanitizer::ref($paymentId);

        // The payment's order id, so a reversal that arrives before its
        // capture can still block that order (the SQL uses it only when the
        // payment is not linked to an order yet). Only the payment entity of
        // the same payment counts.
        $payment = $payload['payload']['payment']['entity'] ?? null;
        $orderId = null;
        if (is_array($payment) && ($payment['id'] ?? null) === $paymentId
            && is_string($payment['order_id'] ?? null) && trim($payment['order_id']) !== '') {
            $orderId = trim($payment['order_id']);
        }

        try {
            $result = SubscriptionDb::onMain(fn () => SubscriptionDb::callJson(
                'sub_reverse_order_payment',
                [$platformCode, $paymentId, $kind, $total, $orderId]
            ));
        } catch (\Throwable $e) {
            log_error("[Razorpay Webhook] Error reversing payment {$ref}: " . LogSanitizer::describe($e));
            $this->quarantine($event, "Payment {$paymentId} reversal ({$kind}) could not be applied (" . get_class($e) . ') — MANUAL REVIEW NEEDED', $payload);
            return;
        }

        $outcome = (string) ($result['result'] ?? '');
        $context = ['platform_code' => $platformCode, 'event' => $event, 'kind' => $kind];
        switch ($outcome) {
            case 'not_ours':
                log_error("[Razorpay Webhook] {$event} ignored: payment={$ref} is not a subscription payment of this platform");
                return;
            case 'already_applied':
                log_error("[Razorpay Webhook] Reversal already applied (idempotent no-op): payment={$ref}, kind={$kind}");
                return;
            case 'reversed_before_capture':
                log_alert("[Razorpay Webhook] Payment {$ref} was reversed ({$kind}) BEFORE its capture was applied: "
                    . 'its subscription order is blocked and will never grant time', $context);
                return;
            case 'other_payment':
                log_alert("[Razorpay Webhook] Payment {$ref} was reversed ({$kind}); its subscription order was paid by "
                    . 'another payment, so this one granted nothing and access is unchanged', $context);
                return;
            case 'partial':
                log_alert("[Razorpay Webhook] Payment {$ref} PARTIALLY reversed ("
                    . ($result['amount_reversed_cents'] ?? '?') . '/' . ($result['amount_cents'] ?? '?')
                    . ') — subscription access unchanged', $context);
                return;
            case 'reversed':
                log_alert("[Razorpay Webhook] Payment {$ref} reversed ({$kind}): removed "
                    . (int) ($result['removed_seconds'] ?? 0) . 's of paid time; subscription now '
                    . ($result['status'] ?? '?') . ' until ' . ($result['expires_at'] ?? '?'), $context);
                return;
            default:
                // no_ledger / unknown_amount / unknown: ours, needs a human
                $this->quarantine(
                    $event,
                    "Subscription payment {$paymentId} was reversed ({$kind}) but its paid time could not be adjusted automatically ({$outcome}) — MANUAL REVIEW NEEDED",
                    $payload
                );
        }
    }

    private function quarantine(?string $eventType, string $reason, array $payload): void
    {
        WebhookQuarantine::quarantine(
            $this->config->platformCode ?? '',
            'razorpay',
            $eventType,
            $reason,
            $this->requestHeaders(),
            $payload
        );
    }
}
