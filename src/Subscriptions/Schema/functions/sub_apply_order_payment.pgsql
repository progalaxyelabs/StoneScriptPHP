-- StoneScriptPHP :: Subscriptions :: functions :: sub_apply_order_payment
--
-- Apply ONE captured gateway payment to the subscription order it paid, in one
-- transaction. Called by the payment webhook for payment.captured and
-- order.paid (the same payment may arrive through both, in either order).
--
-- The order is found by p_gateway_order_id (the payment's order id) in
-- subscription_orders, the SERVER-SIDE record written when the order was
-- created (sub_record_order). Tenant, plan, price, currency and duration all
-- come from that record; nothing from the payment's notes or payer details
-- is used to decide what is granted.
--
-- Returns json with 'result':
--   not_our_order          no such order on this platform: not a subscription
--                          payment (an invoice, another product, a payment
--                          link). Nothing is written.
--   applied                period added; subscription active.
--   already_applied        this payment already paid this order (replay, or
--                          the other of payment.captured / order.paid).
--   not_captured           payment status is not 'captured' (a missing
--                          status counts as not captured: fail closed).
--   order_reversed         a refund / lost dispute of a payment on this order
--                          arrived BEFORE the capture was applied
--                          (sub_reverse_order_payment marked the order). The
--                          money is already going back, so nothing is granted.
--   currency_mismatch      payment currency differs from the order's.
--   amount_mismatch        payment amount differs from the order's.
--   order_already_paid     the order was already paid by ANOTHER payment (a
--                          duplicate payment on one order): one order buys
--                          one period, so nothing more is granted.
--   payment_already_recorded the payment id is already in
--                          subscription_payments (e.g. an operator activated it
--                          by hand): the order is linked, no second period.
-- Only 'applied' changes the subscription.
--
-- Lock order (same as sub_reverse_order_payment): subscription row, then the
-- order row — concurrent deliveries for one tenant serialize.
-- Actor: system (subscription write path, called by the payment webhook as the platform service account)
CREATE OR REPLACE FUNCTION sub_apply_order_payment(
    p_actor UUID,
    p_scope TEXT,
    p_platform_code VARCHAR,
    p_gateway_order_id VARCHAR,
    p_gateway_payment_id VARCHAR,
    p_payment_status VARCHAR,
    p_amount_cents INTEGER,
    p_currency VARCHAR,
    p_payment_method VARCHAR,
    p_raw_payload JSONB
)
RETURNS JSON
LANGUAGE plpgsql
AS $$
DECLARE
    v_order RECORD;
    v_sub RECORD;
    v_start TIMESTAMPTZ;
    v_end TIMESTAMPTZ;
    v_payment_row_id INTEGER;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'system', NULL, NULL, NULL);

    IF COALESCE(p_gateway_order_id, '') = '' OR COALESCE(p_gateway_payment_id, '') = '' THEN
        RETURN json_build_object('result', 'not_our_order');
    END IF;

    SELECT * INTO v_order
    FROM subscription_orders
    WHERE platform_code = p_platform_code AND gateway_order_id = p_gateway_order_id;

    IF NOT FOUND THEN
        RETURN json_build_object('result', 'not_our_order');
    END IF;

    -- Checks against the order's fixed fields come first, so a payment that
    -- does not match its order writes nothing at all.
    IF COALESCE(p_payment_status, '') <> 'captured' THEN
        RETURN json_build_object('result', 'not_captured', 'tenant_id', v_order.tenant_id, 'plan_code', v_order.plan_code);
    END IF;
    IF v_order.reversed_payment_id IS NOT NULL THEN
        RETURN json_build_object('result', 'order_reversed', 'tenant_id', v_order.tenant_id, 'plan_code', v_order.plan_code,
            'reversed_payment_id', v_order.reversed_payment_id, 'order_status', v_order.status);
    END IF;
    IF UPPER(TRIM(COALESCE(p_currency, ''))) <> UPPER(TRIM(v_order.currency)) THEN
        RETURN json_build_object('result', 'currency_mismatch', 'tenant_id', v_order.tenant_id, 'plan_code', v_order.plan_code,
            'expected_currency', v_order.currency);
    END IF;
    IF p_amount_cents IS DISTINCT FROM v_order.amount_cents THEN
        RETURN json_build_object('result', 'amount_mismatch', 'tenant_id', v_order.tenant_id, 'plan_code', v_order.plan_code,
            'expected_amount_cents', v_order.amount_cents);
    END IF;

    -- First payment of a tenant that has no subscription row yet: create it.
    -- Safe because the tenant comes from the server's own order record.
    INSERT INTO subscriptions (platform_code, tenant_id, plan_code, status, expires_at)
    VALUES (v_order.platform_code, v_order.tenant_id, 'trial', 'trial', NOW())
    ON CONFLICT (platform_code, tenant_id) DO NOTHING;

    SELECT * INTO v_sub
    FROM subscriptions
    WHERE platform_code = v_order.platform_code AND tenant_id = v_order.tenant_id
    FOR UPDATE;

    IF v_sub IS NULL THEN
        RAISE EXCEPTION 'sub_apply_order_payment: subscription row missing for platform_code=%, tenant_id=% after ensure-insert', v_order.platform_code, v_order.tenant_id;
    END IF;

    SELECT * INTO v_order
    FROM subscription_orders
    WHERE id = v_order.id
    FOR UPDATE;

    -- Re-check under the lock: a reversal may have marked the order meanwhile.
    IF v_order.reversed_payment_id IS NOT NULL THEN
        RETURN json_build_object('result', 'order_reversed', 'tenant_id', v_order.tenant_id, 'plan_code', v_order.plan_code,
            'reversed_payment_id', v_order.reversed_payment_id, 'order_status', v_order.status);
    END IF;

    IF v_order.gateway_payment_id IS NOT NULL THEN
        IF v_order.gateway_payment_id = p_gateway_payment_id THEN
            RETURN json_build_object(
                'result', 'already_applied',
                'tenant_id', v_order.tenant_id,
                'plan_code', v_order.plan_code,
                'order_status', v_order.status,
                'expires_at', v_sub.expires_at
            );
        END IF;
        RETURN json_build_object(
            'result', 'order_already_paid',
            'tenant_id', v_order.tenant_id,
            'plan_code', v_order.plan_code,
            'paid_by', v_order.gateway_payment_id
        );
    END IF;

    INSERT INTO subscription_payments (
        subscription_id, platform_code, tenant_id,
        payment_gateway, gateway_payment_id, amount_cents, currency,
        payment_method, status, raw_payload
    ) VALUES (
        v_sub.id, v_order.platform_code, v_order.tenant_id,
        v_order.payment_gateway, p_gateway_payment_id, v_order.amount_cents, v_order.currency,
        NULLIF(p_payment_method, ''), 'captured', p_raw_payload
    )
    ON CONFLICT (platform_code, gateway_payment_id) WHERE gateway_payment_id IS NOT NULL DO NOTHING
    RETURNING id INTO v_payment_row_id;

    IF v_payment_row_id IS NULL THEN
        -- Recorded by another path already (e.g. manual activation): link the
        -- order to it, but grant no second period.
        UPDATE subscription_orders
        SET status = 'paid', gateway_payment_id = p_gateway_payment_id, paid_at = NOW(), updated_at = NOW()
        WHERE id = v_order.id;
        RETURN json_build_object('result', 'payment_already_recorded', 'tenant_id', v_order.tenant_id, 'plan_code', v_order.plan_code);
    END IF;

    -- Renewing before expiry stacks onto the remaining paid time (also for a
    -- subscription cancelled at period end); anything else starts now.
    IF v_sub.expires_at > NOW() AND v_sub.status IN ('active', 'cancelled') THEN
        v_start := v_sub.expires_at;
    ELSE
        v_start := NOW();
        -- The new period restarts from now and replaces expires_at (for
        -- example a suspended tenant that still had paid time). Earlier paid
        -- orders' periods end now, so they no longer overlap the new one: a
        -- later reversal of an earlier payment then removes nothing from the
        -- time this payment bought.
        UPDATE subscription_orders
        SET period_start = LEAST(period_start, NOW()),
            period_end = LEAST(period_end, NOW()),
            updated_at = NOW()
        WHERE platform_code = v_order.platform_code
          AND tenant_id = v_order.tenant_id
          AND id <> v_order.id
          AND status = 'paid'
          AND period_end > NOW();
    END IF;
    v_end := v_start + MAKE_INTERVAL(days => v_order.duration_days);

    UPDATE subscription_orders
    SET status = 'paid',
        gateway_payment_id = p_gateway_payment_id,
        period_start = v_start,
        period_end = v_end,
        paid_at = NOW(),
        updated_at = NOW()
    WHERE id = v_order.id;

    UPDATE subscriptions SET
        plan_code = v_order.plan_code,
        status = 'active',
        started_at = NOW(),
        expires_at = v_end,
        updated_at = NOW()
    WHERE id = v_sub.id
    RETURNING * INTO v_sub;

    RETURN json_build_object(
        'result', 'applied',
        'subscription_id', v_sub.id,
        'tenant_id', v_sub.tenant_id,
        'plan_code', v_sub.plan_code,
        'status', v_sub.status,
        'period_start', v_start,
        'period_end', v_end,
        'expires_at', v_sub.expires_at
    );
END;
$$;
