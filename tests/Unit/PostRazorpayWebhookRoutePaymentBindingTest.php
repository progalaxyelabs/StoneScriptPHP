<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptDB\GatewayClient;
use StoneScriptPHP\ApiResponse;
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
use StoneScriptPHP\Billing\Exceptions\SignatureVerificationException;
use StoneScriptPHP\Billing\Exceptions\WebhookException;
use StoneScriptPHP\Database;
use StoneScriptPHP\Db\GatewayTransport;
use StoneScriptPHP\Logger;
use StoneScriptPHP\Subscriptions\Routes\PostRazorpayWebhookRoute;
use StoneScriptPHP\Subscriptions\SubscriptionConfig;

/**
 * Payment binding for the Razorpay subscription webhook, end to end through
 * the route's real process(): raw signed body (php://input) -> injected
 * PaymentProvider (HMAC check + parse) -> dispatch -> handler -> Database::fn
 * through the genuine GatewayTransport into a recording GatewayClient.
 *
 * The recording client answers the SQL functions from a small in-memory model
 * of the server-side order ledger (subscription_orders): it mirrors what
 * sub_apply_order_payment / sub_reverse_order_payment decide (that SQL itself
 * is proven against real Postgres in tests/Integration/sql/subscription-sql.test.sh).
 * It ALSO answers the functions older versions of the route called
 * (sub_find_by_tenant, sub_find_by_email, sub_get_plan, sub_activate,
 * sub_reverse_payment) as a world where every tenant has a subscription and
 * every plan exists, so these tests show the older behavior being wrong
 * rather than just crashing on an unknown function.
 *
 * The rule under test: access is granted only for a payment of an order the
 * server recorded, with tenant/plan/price/currency from that record — never
 * from payment notes, checkout options or the payer's e-mail — and a reversal
 * takes away only what the reversed payment paid for.
 */
final class PostRazorpayWebhookRoutePaymentBindingTest extends TestCase
{
    private const SECRET = 'whsec_test';

    private LedgerGatewayClient $gw;
    /** @var list<string> */
    private array $envSetHere = [];
    private string $logDir = '';

    protected function setUp(): void
    {
        // SubscriptionConfig reads Env::get_instance(), which needs the gateway keys.
        foreach (['DB_GATEWAY_URL' => 'http://gateway.invalid:9000', 'DB_GATEWAY_PLATFORM' => 'exampleapp'] as $k => $v) {
            if (empty(getenv($k))) {
                putenv("$k=$v");
                $this->envSetHere[] = $k;
            }
        }

        Database::clearFakeMode();
        $this->gw = new LedgerGatewayClient();

        $ref = new \ReflectionClass(Database::class);
        $db = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('transport')->setValue($db, new GatewayTransport($this->gw));
        $ref->getProperty('_instance')->setValue(null, $db);

        $this->captureLog();

        // tenant-a ordered the pro_yearly plan; the server recorded the order.
        $this->gw->orders['order_sub_a'] = ['tenant' => 'tenant-a', 'plan' => 'pro_yearly', 'amount' => 499900, 'currency' => 'INR', 'payment' => null];
    }

    protected function tearDown(): void
    {
        $this->releaseLog();
        (new \ReflectionProperty(Database::class, '_instance'))->setValue(null, null);
        Database::clearFakeMode();
        unset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']);
        foreach ($this->envSetHere as $k) {
            putenv($k);
        }
        $this->envSetHere = [];
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** POST the JSON body, signed, through the route's real process(). */
    private function post(array $envelope, ?string $signature = null): ApiResponse
    {
        $body = json_encode($envelope);
        $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] = $signature ?? hash_hmac('sha256', $body, self::SECRET);
        $route = new PostRazorpayWebhookRoute(new SubscriptionConfig([
            'platform_code' => 'exampleapp',
            'razorpay_webhook_secret' => self::SECRET,
            'payment_provider' => new HmacRazorpayTestProvider(self::SECRET),
        ]));

        return FakePhpStream::with($body, fn () => $route->process());
    }

    private function payment(array $overrides = []): array
    {
        return array_merge([
            'id' => 'pay_001',
            'entity' => 'payment',
            'amount' => 499900,
            'currency' => 'INR',
            'status' => 'captured',
            'order_id' => 'order_sub_a',
            'method' => 'upi',
            'email' => 'payer@example.com',
            'contact' => '+919999999999',
            'notes' => [],
        ], $overrides);
    }

    private function captured(array $paymentOverrides = []): array
    {
        return ['entity' => 'event', 'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => $this->payment($paymentOverrides)]]];
    }

    private function orderPaid(array $paymentOverrides = [], ?string $orderEntityId = null): array
    {
        $payment = $this->payment($paymentOverrides);
        return ['entity' => 'event', 'event' => 'order.paid', 'payload' => [
            'payment' => ['entity' => $payment],
            'order' => ['entity' => [
                'id' => $orderEntityId ?? $payment['order_id'],
                'entity' => 'order',
                'amount' => $payment['amount'],
                'amount_paid' => $payment['amount'],
                'currency' => $payment['currency'],
                'status' => 'paid',
                'notes' => ['platform_code' => 'exampleapp', 'tenant_id' => 'tenant-a', 'plan_code' => 'pro_yearly'],
            ]],
        ]];
    }

    private function refund(string $paymentId, int $refunded, int $paid = 499900, ?string $orderId = null): array
    {
        $payment = ['id' => $paymentId, 'amount' => $paid, 'currency' => 'INR', 'amount_refunded' => $refunded,
            'refund_status' => $refunded >= $paid ? 'full' : 'partial'];
        if ($orderId !== null) {
            $payment['order_id'] = $orderId;
        }
        return ['entity' => 'event', 'event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => 'rfnd_1', 'payment_id' => $paymentId, 'amount' => $refunded, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => $payment],
        ]];
    }

    private function dispute(string $event, string $paymentId, int $amount = 499900, ?string $orderId = null): array
    {
        $payment = ['id' => $paymentId, 'amount' => 499900, 'currency' => 'INR'];
        if ($orderId !== null) {
            $payment['order_id'] = $orderId;
        }
        return ['entity' => 'event', 'event' => $event, 'payload' => [
            'payment' => ['entity' => $payment],
            'dispute' => ['entity' => ['id' => 'disp_1', 'payment_id' => $paymentId, 'amount' => $amount]],
        ]];
    }

    /** Lines the real Logger wrote at ALERT level to its log file since setUp. */
    private function alerts(): array
    {
        $text = '';
        foreach (glob($this->logDir . '/*') ?: [] as $f) {
            $text .= (string) file_get_contents($f);
        }
        return array_values(array_filter(
            explode("\n", $text),
            fn (string $line) => preg_match('/^\[[^\]]+\] ' . Logger::ALERT . '\b/', $line) === 1
        ));
    }

    /** Send the real Logger to a fresh temp dir (file only) so alerts can be read back. */
    private function captureLog(): void
    {
        $this->logDir = sys_get_temp_dir() . '/ssp-rzp-binding-' . uniqid();
        mkdir($this->logDir);
        Logger::get_instance()->configure(false, true, false, $this->logDir);
    }

    private function releaseLog(): void
    {
        Logger::get_instance()->configure(false, true, false, null);
        foreach (glob($this->logDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->logDir);
    }

    private function assertNothingGranted(): void
    {
        $this->assertSame([], $this->gw->grants, 'no subscription time may be granted');
        $this->assertSame([], $this->gw->callsTo('sub_activate'), 'no activation from payer-controlled data');
    }

    private function assertNotQuarantined(): void
    {
        $this->assertSame([], $this->gw->quarantineReasons(), 'not a subscription payment of ours: ignore, do not queue for manual activation');
    }

    // ------------------------------------------------------------------
    // payment.captured / order.paid
    // ------------------------------------------------------------------

    public function test_bound_full_payment_activates_the_plan_it_paid_for(): void
    {
        $res = $this->post($this->captured());

        $this->assertSame('ok', $res->status);
        $this->assertSame([['tenant' => 'tenant-a', 'plan' => 'pro_yearly', 'payment' => 'pay_001']], $this->gw->grants);
        $this->assertSame(
            [\StoneScriptPHP\Auth\Actor::platform()->id, 'system'],
            $this->gw->callsTo('sub_apply_order_payment')[0]['actor'],
            'the webhook is a platform job: it runs as the platform service account'
        );
        $call = $this->gw->callsTo('sub_apply_order_payment')[0]['params'];
        $this->assertSame(['exampleapp', 'order_sub_a', 'pay_001', 'captured', 499900, 'INR', 'upi'], array_slice($call, 0, 7));
        $this->assertSame([], $this->gw->quarantineReasons());
        $this->assertNull($this->gw->getTenantId(), 'tenant routing restored after the call');
    }

    public function test_order_paid_activates_from_the_server_order_record(): void
    {
        $this->post($this->orderPaid());

        $this->assertSame([['tenant' => 'tenant-a', 'plan' => 'pro_yearly', 'payment' => 'pay_001']], $this->gw->grants);
        $this->assertSame([], $this->gw->quarantineReasons());
    }

    public function test_captured_then_order_paid_grants_once_and_stays_quiet(): void
    {
        $this->post($this->captured());
        $this->post($this->orderPaid());

        $this->assertCount(1, $this->gw->grants);
        $this->assertSame([], $this->gw->quarantineReasons(), 'the second event of a pair is a normal no-op, not a quarantine');
    }

    public function test_order_paid_then_captured_grants_once_and_stays_quiet(): void
    {
        $this->post($this->orderPaid());
        $this->post($this->captured());

        $this->assertCount(1, $this->gw->grants);
        $this->assertSame([], $this->gw->quarantineReasons());
    }

    public function test_replayed_payment_is_an_idempotent_no_op(): void
    {
        $this->post($this->captured());
        $this->post($this->captured());

        $this->assertCount(1, $this->gw->grants);
        $this->assertSame([], $this->gw->quarantineReasons());
    }

    public function test_payer_forged_notes_cannot_choose_tenant_or_plan(): void
    {
        // tenant-a's genuine order, but the payer put another tenant/plan in the checkout notes.
        $this->post($this->captured(['notes' => ['platform_code' => 'exampleapp', 'tenant_id' => 'tenant-b', 'plan_code' => 'enterprise']]));

        $this->assertSame([['tenant' => 'tenant-a', 'plan' => 'pro_yearly', 'payment' => 'pay_001']], $this->gw->grants);
        $this->assertSame([], $this->gw->callsTo('sub_activate'));
    }

    public function test_arbitrary_order_with_subscription_notes_is_refused(): void
    {
        // The round-1 fixture: an order id the server never recorded, plus payer notes naming tenant + plan.
        $this->post($this->captured(['order_id' => 'order_test_001',
            'notes' => ['platform_code' => 'exampleapp', 'tenant_id' => 'tenant-a', 'plan_code' => 'pro_yearly']]));

        $this->assertNothingGranted();
        $this->assertNotQuarantined();
    }

    public function test_order_paid_of_an_unrecorded_order_with_order_notes_is_refused(): void
    {
        // Even order notes are not trusted: only the server-side record counts.
        $this->post($this->orderPaid(['order_id' => 'order_not_recorded']));

        $this->assertNothingGranted();
        $this->assertNotQuarantined();
    }

    public function test_invoice_payment_cannot_be_reused_to_buy_a_subscription(): void
    {
        // An invoice order (CollectionOrchestrator notes) of the same price; the payer adds plan_code.
        $this->post($this->captured(['order_id' => 'order_invoice_9', 'notes' => [
            'invoice_ref' => 'INV-9', 'tenant_id' => 'tenant-a', 'platform_code' => 'exampleapp', 'plan_code' => 'pro_yearly',
        ]]));

        $this->assertNothingGranted();
        $this->assertNotQuarantined();
    }

    public function test_payment_without_order_is_ignored_not_quarantined(): void
    {
        // A generic payment link paid with a subscriber's e-mail.
        $payment = $this->captured();
        unset($payment['payload']['payment']['entity']['order_id']);
        $this->post($payment);

        $this->assertNothingGranted();
        $this->assertNotQuarantined();
        $this->assertSame([], $this->gw->callsTo('sub_find_by_email'), 'payer e-mail must never be used to pick a subscription');
    }

    public function test_underpaid_amount_on_our_order_is_quarantined_not_activated(): void
    {
        $this->post($this->captured(['amount' => 100]));

        $this->assertNothingGranted();
        $reasons = $this->gw->quarantineReasons();
        $this->assertCount(1, $reasons);
        $this->assertStringContainsString('amount_mismatch', $reasons[0]);
    }

    public function test_wrong_currency_on_our_order_is_quarantined_not_activated(): void
    {
        $this->post($this->captured(['currency' => 'USD']));

        $this->assertNothingGranted();
        $this->assertStringContainsString('currency_mismatch', $this->gw->quarantineReasons()[0] ?? '');
    }

    public function test_second_payment_on_a_paid_order_grants_nothing_more(): void
    {
        $this->post($this->captured());
        $this->post($this->captured(['id' => 'pay_dup']));

        $this->assertCount(1, $this->gw->grants);
        $this->assertStringContainsString('order_already_paid', $this->gw->quarantineReasons()[0] ?? '');
    }

    public function test_order_paid_with_a_different_order_entity_is_quarantined(): void
    {
        $this->post($this->orderPaid([], 'order_someone_else'));

        $this->assertNothingGranted();
        $this->assertStringContainsString('different order entity', $this->gw->quarantineReasons()[0] ?? '');
    }

    public function test_database_error_during_activation_is_quarantined_not_lost(): void
    {
        $this->gw->failOn = 'sub_apply_order_payment';

        $res = $this->post($this->captured());

        $this->assertSame('ok', $res->status, 'acknowledged: the event is kept in quarantine');
        $this->assertStringContainsString('could not be applied', $this->gw->quarantineReasons()[0] ?? '');
    }

    public function test_bad_signature_is_rejected_before_any_database_call(): void
    {
        $res = $this->post($this->captured(), 'not-the-signature');

        $this->assertSame(400, $res->httpStatusCode);
        $this->assertSame([], $this->gw->calls);
    }

    // ------------------------------------------------------------------
    // refunds / disputes
    // ------------------------------------------------------------------

    public function test_full_refund_takes_away_only_that_payments_period(): void
    {
        $this->post($this->captured());
        $this->post($this->refund('pay_001', 499900));

        $call = $this->gw->callsTo('sub_reverse_order_payment')[0]['params'] ?? null;
        $this->assertSame(['exampleapp', 'pay_001', 'refunded', 499900, null], $call);
        $this->assertSame([], $this->gw->callsTo('sub_reverse_payment'), 'never the whole-subscription revoke');
        $this->assertSame(['pay_001'], $this->gw->reversed);
        $this->assertSame([], $this->gw->quarantineReasons());
    }

    public function test_refund_of_a_duplicate_payment_leaves_the_other_payment_alone(): void
    {
        $this->gw->orders['order_sub_a2'] = ['tenant' => 'tenant-a', 'plan' => 'pro_yearly', 'amount' => 499900, 'currency' => 'INR', 'payment' => null];
        $this->post($this->captured());
        $this->post($this->captured(['id' => 'pay_002', 'order_id' => 'order_sub_a2']));

        $this->post($this->refund('pay_002', 499900));

        $this->assertSame(['pay_002'], $this->gw->reversed, 'only the refunded payment is reversed');
        $this->assertSame([], $this->gw->callsTo('sub_reverse_payment'));
    }

    public function test_partial_refund_is_recorded_not_quarantined_and_access_unchanged(): void
    {
        $this->post($this->captured());
        $this->post($this->refund('pay_001', 1000));

        $this->assertSame(['exampleapp', 'pay_001', 'refunded', 1000, null], $this->gw->callsTo('sub_reverse_order_payment')[0]['params'] ?? null);
        $this->assertSame([], $this->gw->reversed);
        $this->assertSame([], $this->gw->quarantineReasons());
    }

    public function test_refund_for_a_payment_that_is_not_ours_is_ignored(): void
    {
        $this->post($this->refund('pay_invoice_77', 500, 500));

        $this->assertSame([], $this->gw->reversed);
        $this->assertNotQuarantined();
    }

    public function test_refund_of_a_payment_recorded_before_the_ledger_is_quarantined(): void
    {
        $this->gw->legacyPayments[] = 'pay_old';

        $this->post($this->refund('pay_old', 499900));

        $this->assertStringContainsString('no_ledger', $this->gw->quarantineReasons()[0] ?? '');
    }

    public function test_lost_dispute_takes_away_that_payments_period(): void
    {
        $this->post($this->captured());
        $this->post($this->dispute('payment.dispute.lost', 'pay_001'));

        $this->assertSame(['exampleapp', 'pay_001', 'chargeback', 499900, null], $this->gw->callsTo('sub_reverse_order_payment')[0]['params'] ?? null);
        $this->assertSame(['pay_001'], $this->gw->reversed);
    }

    public function test_lost_dispute_after_a_partial_refund_is_a_full_reversal(): void
    {
        $this->post($this->captured());
        $this->post($this->refund('pay_001', 1000));
        $this->assertSame([], $this->gw->reversed, 'partial refund alone leaves access');

        $this->post($this->dispute('payment.dispute.lost', 'pay_001', 498900));

        $this->assertSame(['pay_001'], $this->gw->reversed, 'the lost dispute takes the whole payment back');
        $this->assertSame([], $this->gw->quarantineReasons());
    }

    // ------------------------------------------------------------------
    // reversal BEFORE the capture is applied
    // ------------------------------------------------------------------

    public function test_refund_before_capture_blocks_the_order_and_the_late_capture_is_quarantined(): void
    {
        $this->post($this->refund('pay_001', 499900, 499900, 'order_sub_a'));

        $this->assertSame(['exampleapp', 'pay_001', 'refunded', 499900, 'order_sub_a'], $this->gw->callsTo('sub_reverse_order_payment')[0]['params'] ?? null);
        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('BEFORE its capture', $this->alerts()[0]);

        // Razorpay retries the capture later, and order.paid arrives too.
        $this->post($this->captured());
        $this->post($this->orderPaid());

        $this->assertNothingGranted();
        $reasons = $this->gw->quarantineReasons();
        $this->assertCount(2, $reasons);
        $this->assertStringContainsString('order_reversed', $reasons[0]);
    }

    public function test_lost_dispute_before_capture_blocks_the_order(): void
    {
        $this->post($this->dispute('payment.dispute.lost', 'pay_001', 499900, 'order_sub_a'));
        $this->post($this->captured());

        $this->assertNothingGranted();
        $this->assertStringContainsString('order_reversed', $this->gw->quarantineReasons()[0] ?? '');
    }

    public function test_reversal_takes_the_order_id_only_from_the_same_payment(): void
    {
        // The payment entity is a different payment than the refund names: its order id is not used.
        $envelope = $this->refund('pay_001', 499900, 499900, 'order_sub_a');
        $envelope['payload']['payment']['entity']['id'] = 'pay_other';
        $this->post($envelope);

        $params = $this->gw->callsTo('sub_reverse_order_payment')[0]['params'];
        $this->assertCount(5, $params);
        $this->assertNull($params[4], 'no order id from a different payment entity');
        $this->post($this->captured());
        $this->assertCount(1, $this->gw->grants, 'order not blocked by an unrelated payment entity');
    }

    public function test_reversal_of_a_second_payment_on_a_paid_order_changes_nothing(): void
    {
        $this->post($this->captured());
        $this->post($this->refund('pay_dup', 499900, 499900, 'order_sub_a'));

        $this->assertSame([], $this->gw->reversed);
        $this->assertCount(1, $this->gw->grants);
        $this->assertStringContainsString('paid by another payment', $this->alerts()[0] ?? '');
    }

    public function test_payment_with_no_status_fails_closed(): void
    {
        $envelope = $this->captured();
        unset($envelope['payload']['payment']['entity']['status']);
        $this->post($envelope);

        $this->assertSame([null], array_map(fn ($c) => $c['params'][3], $this->gw->callsTo('sub_apply_order_payment')));
        $this->assertNothingGranted();
        $this->assertStringContainsString('not_captured', $this->gw->quarantineReasons()[0] ?? '');
    }

    // ------------------------------------------------------------------
    // not-ours payments with subscription-looking notes: alert a human
    // ------------------------------------------------------------------

    public function test_unrecorded_order_with_subscription_notes_alerts_a_human_but_grants_nothing(): void
    {
        $this->post($this->captured(['order_id' => 'order_legacy_checkout',
            'notes' => ['platform_code' => 'exampleapp', 'tenant_id' => 'tenant-a', 'plan_code' => 'pro_yearly']]));

        $this->assertNothingGranted();
        $this->assertNotQuarantined();
        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('NO subscription time was granted', $alerts[0]);
        $this->assertStringNotContainsString('tenant-a', $alerts[0], 'note values are not logged');
    }

    public function test_order_notes_alone_also_alert(): void
    {
        $this->post($this->orderPaid(['order_id' => 'order_not_recorded']));

        $this->assertNothingGranted();
        $this->assertCount(1, $this->alerts());
    }

    public function test_unrelated_payment_without_subscription_notes_does_not_alert(): void
    {
        $this->post($this->captured(['order_id' => 'order_invoice_5', 'notes' => ['invoice_ref' => 'INV-5']]));
        $this->post($this->captured(['order_id' => 'order_other_6', 'notes' => ['platform_code' => 'otherapp']]));
        $this->post($this->captured(['order_id' => 'order_other_7', 'notes' => []]));

        $this->assertNothingGranted();
        $this->assertSame([], $this->alerts());
    }

    public function test_invoice_collection_and_other_platform_checkout_notes_do_not_alert(): void
    {
        // The real note shape CollectionOrchestrator writes for an invoice payment: tenant_id is present.
        $this->post($this->captured(['order_id' => 'order_invoice_8',
            'notes' => ['invoice_ref' => 'INV-8', 'tenant_id' => 'tenant-a', 'platform_code' => 'exampleapp']]));
        // Another platform's subscription checkout on a shared Razorpay account.
        $this->post($this->captured(['order_id' => 'order_other_9',
            'notes' => ['platform_code' => 'otherapp', 'tenant_id' => 'tenant-z', 'plan_code' => 'pro_yearly']]));
        $this->post($this->orderPaid(['order_id' => 'order_other_9',
            'notes' => ['platform_code' => 'otherapp', 'tenant_id' => 'tenant-z', 'plan_code' => 'pro_yearly']]));

        $this->assertNothingGranted();
        $this->assertSame([], $this->alerts());
    }

    public function test_opened_dispute_does_not_revoke_yet(): void
    {
        $this->post($this->captured());
        $this->post($this->dispute('payment.dispute.created', 'pay_001'));

        $this->assertSame([], $this->gw->callsTo('sub_reverse_order_payment'));
        $this->assertSame([], $this->gw->callsTo('sub_reverse_payment'));
        $this->assertSame([], $this->gw->reversed);
    }
}

/**
 * GatewayClient stand-in: records every call and answers from an in-memory
 * model of the subscription order ledger. No network I/O.
 */
final class LedgerGatewayClient extends GatewayClient
{
    /** @var list<array{fn: string, params: array, actor: array}> */
    public array $calls = [];
    /** @var array<string, array{tenant: string, plan: string, amount: int, currency: string, payment: ?string}> */
    public array $orders = [];
    /** @var list<array{tenant: string, plan: string, payment: string}> */
    public array $grants = [];
    /** @var list<string> payment ids fully reversed */
    public array $reversed = [];
    /** @var list<string> payment ids recorded without an order (pre-ledger) */
    public array $legacyPayments = [];
    private array $reversedTotals = [];
    public ?string $failOn = null;

    public function __construct()
    {
        parent::__construct('http://gateway.invalid:9000', 'exampleapp', 'main', 'tenant');
    }

    public function callsTo(string $fn): array
    {
        return array_values(array_filter($this->calls, fn (array $c) => $c['fn'] === $fn));
    }

    public function quarantineReasons(): array
    {
        return array_map(fn (array $c) => (string) $c['params'][3], $this->callsTo('webhook_quarantine_insert'));
    }

    public function callFunction(string $function_name, #[\SensitiveParameter] array $params = []): array
    {
        // On the wire the framework sends [actor_id, actor_role, ...functionParams]: split the actor pair off so
        // 'params' stays the function's own parameters, and keep the pair so tests can assert who made the call.
        $all = array_values($params);
        if (count($all) < 2 || !is_string($all[0]) || $all[0] === '') {
            throw new \LogicException("LedgerGatewayClient: call to {$function_name} carries no actor");
        }
        $actor = [$all[0], $all[1]];
        $p = array_slice($all, 2);
        $this->calls[] = ['fn' => $function_name, 'params' => $p, 'actor' => $actor];
        if ($this->failOn === $function_name) {
            throw new \RuntimeException('boom');
        }
        $value = match ($function_name) {
            'sub_apply_order_payment' => $this->apply($p),
            'sub_reverse_order_payment' => $this->reverse($p),
            'webhook_quarantine_insert' => 1,
            // Older route versions: a world where every tenant/plan exists.
            'sub_find_by_tenant', 'sub_find_by_email' => ['id' => 1, 'platform_code' => 'exampleapp', 'tenant_id' => (string) ($p[1] ?? 'tenant-a'), 'status' => 'trial'],
            'sub_get_plan' => ['plan_code' => $p[1], 'amount_cents' => 499900, 'currency' => 'INR', 'duration_days' => 365],
            'sub_activate' => $this->legacyActivate($p),
            'sub_reverse_payment' => ['subscription_id' => 1, 'status' => $p[2], 'already_applied' => false],
            default => throw new \RuntimeException("LedgerGatewayClient: unexpected call to {$function_name}"),
        };

        return [[$function_name => $value === null ? null : json_encode($value)]];
    }

    private function legacyActivate(array $p): array
    {
        $this->grants[] = ['tenant' => (string) $p[1], 'plan' => (string) $p[2], 'payment' => (string) $p[4]];
        return ['subscription_id' => 1, 'plan_code' => $p[2], 'status' => 'active', 'already_applied' => false];
    }

    /** Mirrors sub_apply_order_payment. */
    private function apply(array $p): array
    {
        [$platform, $orderId, $paymentId, $status, $amount, $currency] = $p;
        $order = $this->orders[$orderId] ?? null;
        if ($platform !== 'exampleapp' || $order === null) {
            return ['result' => 'not_our_order'];
        }
        if (($status ?? '') !== 'captured') {
            return ['result' => 'not_captured'];
        }
        if (($order['reversed'] ?? null) !== null) {
            return ['result' => 'order_reversed', 'tenant_id' => $order['tenant'], 'reversed_payment_id' => $order['reversed']];
        }
        if ($order['payment'] !== null) {
            return ['result' => $order['payment'] === $paymentId ? 'already_applied' : 'order_already_paid', 'tenant_id' => $order['tenant']];
        }
        if ($currency !== $order['currency']) {
            return ['result' => 'currency_mismatch'];
        }
        if ($amount !== $order['amount']) {
            return ['result' => 'amount_mismatch'];
        }
        $this->orders[$orderId]['payment'] = $paymentId;
        $this->grants[] = ['tenant' => $order['tenant'], 'plan' => $order['plan'], 'payment' => $paymentId];
        return ['result' => 'applied', 'tenant_id' => $order['tenant'], 'plan_code' => $order['plan']];
    }

    /** Mirrors sub_reverse_order_payment. */
    private function reverse(array $p): array
    {
        [$platform, $paymentId, $kind, $total, $orderId] = $p;
        $order = null;
        foreach ($this->orders as $o) {
            if ($o['payment'] === $paymentId) {
                $order = $o;
            }
        }
        if ($order === null) {
            if (in_array($paymentId, $this->legacyPayments, true)) {
                return ['result' => 'no_ledger'];
            }
            $byOrder = $platform === 'exampleapp' && is_string($orderId) ? ($this->orders[$orderId] ?? null) : null;
            if ($byOrder === null) {
                return ['result' => 'not_ours'];
            }
            if ($byOrder['payment'] !== null) {
                return ['result' => 'other_payment', 'tenant_id' => $byOrder['tenant']];
            }
            if (($byOrder['reversed'] ?? null) !== null) {
                return ['result' => 'already_applied'];
            }
            $this->orders[$orderId]['reversed'] = $paymentId;
            return ['result' => 'reversed_before_capture', 'tenant_id' => $byOrder['tenant']];
        }
        if (in_array($paymentId, $this->reversed, true)) {
            return ['result' => 'already_applied'];
        }
        if ($kind === 'chargeback') {
            $total = $order['amount']; // a lost dispute is always a full reversal
        }
        if ($total === null) {
            return ['result' => 'unknown_amount'];
        }
        $this->reversedTotals[$paymentId] = max($this->reversedTotals[$paymentId] ?? 0, $total);
        if ($this->reversedTotals[$paymentId] < $order['amount']) {
            return ['result' => 'partial', 'amount_cents' => $order['amount'], 'amount_reversed_cents' => $this->reversedTotals[$paymentId]];
        }
        $this->reversed[] = $paymentId;
        return ['result' => 'reversed', 'removed_seconds' => 365 * 86400, 'status' => 'active', 'expires_at' => '2027-01-01'];
    }
}

/**
 * Test PaymentProvider shaped like a Razorpay driver: HMAC-SHA256 of the raw
 * body with the webhook secret, then JSON parse. payment.captured maps to the
 * canonical 'payment.captured' type, refund.processed to itself, anything else
 * (order.paid, disputes) to 'unknown' with the provider event name kept.
 */
final class HmacRazorpayTestProvider implements PaymentProvider
{
    public function __construct(private readonly string $secret)
    {
    }

    public function handleWebhook(WebhookRequest $req): WebhookEvent
    {
        if ($req->signature === '' || !hash_equals(hash_hmac('sha256', $req->rawBody, $this->secret), $req->signature)) {
            throw new SignatureVerificationException('webhook');
        }
        $data = json_decode($req->rawBody, true);
        if (!is_array($data)) {
            throw new WebhookException('invalid json');
        }
        $event = (string) ($data['event'] ?? '');
        $type = in_array($event, ['payment.captured', 'refund.processed'], true) ? $event : 'unknown';

        return new WebhookEvent(type: $type, providerEvent: $event, payload: $data['payload'] ?? [], raw: $data);
    }

    public function createOrder(CreateOrderRequest $req): OrderResult
    {
        throw new \LogicException('not used');
    }

    public function verifySignature(VerifyRequest $req): VerificationResult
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

/**
 * Replaces the php:// stream wrapper while a callback runs: php://input
 * serves the given body; every other php:// stream (the logger's
 * php://stdout / php://stderr) is a sink.
 */
final class FakePhpStream
{
    public static string $body = '';
    /** @var resource|null */
    public $context;
    private string $data = '';
    private int $pos = 0;

    /**
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    public static function with(string $body, \Closure $fn): mixed
    {
        self::$body = $body;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
        try {
            return $fn();
        } finally {
            stream_wrapper_restore('php');
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->data = $path === 'php://input' ? self::$body : '';
        $this->pos = 0;
        return true;
    }

    public function stream_read(int $count): string|false
    {
        $chunk = substr($this->data, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }

    public function stream_write(string $data): int
    {
        return strlen($data);
    }

    public function stream_eof(): bool
    {
        return $this->pos >= strlen($this->data);
    }

    public function stream_stat(): array|false
    {
        return [];
    }

    public function stream_close(): void
    {
    }
}
