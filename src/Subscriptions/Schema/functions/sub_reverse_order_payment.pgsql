-- StoneScriptPHP :: Subscriptions :: functions :: sub_reverse_order_payment
--
-- A subscription payment was reversed (refunded, or a dispute was lost).
-- Take away ONLY the time that payment bought, never time other payments
-- bought.
--
--   p_kind                 'refunded' or 'chargeback'.
--   p_reversed_total_cents the TOTAL amount refunded on this payment so far
--                          (Razorpay: payment.amount_refunded). The stored
--                          total only ever grows, so a replayed event changes
--                          nothing. NULL = unknown. Ignored for 'chargeback':
--                          a lost dispute is always a FULL reversal of the
--                          payment (also after an earlier partial refund).
--   p_gateway_order_id     the reversed payment's order id (Razorpay:
--                          payment.order_id), or NULL. Used ONLY when the
--                          payment is not linked to an order yet, i.e. the
--                          reversal arrived BEFORE its capture was applied:
--                          the order is then marked reversed
--                          (reversed_payment_id) so the late capture can never
--                          grant a period for money already returned.
--
-- How the time is taken away. Each paid order recorded the period it added
-- (period_start .. period_end, see sub_apply_order_payment). On a FULL
-- reversal the part of that period that is not used up yet
-- (from max(period_start, now) to period_end) is removed: the subscription's
-- expires_at moves back by that much, and the periods of later orders that
-- were stacked after this one move back by the same amount. Time already
-- used cannot be taken back, so an old payment reversed after its period
-- ended removes nothing from a later renewal. The subscription is set to
-- p_kind only when no paid time is left.
--
-- A partial reversal (total < order amount) records the amount and leaves
-- access unchanged; reversals that add up to the full amount count as full.
--
-- Returns json with 'result':
--   not_ours        no subscription payment with this id and no subscription
--                   order with p_gateway_order_id: nothing written.
--   reversed_before_capture
--                   the payment's order is ours but no payment was applied to
--                   it yet: the order is marked reversed; nothing was granted
--                   and nothing ever will be for it.
--   other_payment   the order is ours but was paid by a DIFFERENT payment:
--                   this reversal is of a payment that granted nothing (e.g. a
--                   quarantined duplicate). Nothing written; a human checks.
--   no_ledger       a subscription payment of ours, but recorded without an
--                   order period (before this ledger existed, or activated
--                   by hand): status recorded, time NOT changed, a human
--                   must decide.
--   unknown_amount  ours, but the reversed amount is unknown: nothing written.
--   partial         partial reversal recorded, access unchanged.
--   reversed        period removed (see removed_seconds / expires_at).
--   already_applied this payment was already fully reversed.
--
-- Lock order (same as sub_apply_order_payment): subscription row, then the
-- order row.
-- Actor: system (subscription write path, called by the payment webhook as the platform service account)
CREATE OR REPLACE FUNCTION sub_reverse_order_payment(
    p_actor UUID,
    p_scope TEXT,
    p_platform_code VARCHAR,
    p_gateway_payment_id VARCHAR,
    p_kind VARCHAR,
    p_reversed_total_cents INTEGER,
    p_gateway_order_id VARCHAR
)
RETURNS JSON
LANGUAGE plpgsql
AS $$
DECLARE
    v_order RECORD;
    v_sub RECORD;
    v_total INTEGER;
    v_from TIMESTAMPTZ;
    v_removed INTERVAL;
    v_new_expires TIMESTAMPTZ;
    v_new_status VARCHAR;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'system', NULL, NULL, NULL);

    IF p_kind IS NULL OR p_kind NOT IN ('refunded', 'chargeback') THEN
        RAISE EXCEPTION 'sub_reverse_order_payment: p_kind must be refunded or chargeback, got %', p_kind;
    END IF;

    IF COALESCE(p_gateway_payment_id, '') = '' THEN
        RETURN json_build_object('result', 'not_ours');
    END IF;

    SELECT * INTO v_order
    FROM subscription_orders
    WHERE platform_code = p_platform_code AND gateway_payment_id = p_gateway_payment_id;

    IF NOT FOUND THEN
        IF EXISTS (
            SELECT 1 FROM subscription_payments
            WHERE platform_code = p_platform_code AND gateway_payment_id = p_gateway_payment_id
        ) THEN
            RETURN json_build_object('result', 'no_ledger');
        END IF;

        IF COALESCE(p_gateway_order_id, '') = '' THEN
            RETURN json_build_object('result', 'not_ours');
        END IF;

        -- The reversal may have arrived before the capture was applied.
        -- Only the order row is locked here (no subscription row may exist
        -- yet); sub_apply_order_payment re-reads the order under its lock.
        SELECT * INTO v_order
        FROM subscription_orders
        WHERE platform_code = p_platform_code AND gateway_order_id = p_gateway_order_id
        FOR UPDATE;

        IF NOT FOUND THEN
            RETURN json_build_object('result', 'not_ours');
        END IF;

        IF v_order.gateway_payment_id IS NOT NULL THEN
            IF v_order.gateway_payment_id = p_gateway_payment_id THEN
                -- Applied by a concurrent delivery between the two reads:
                -- roll back and let the caller retry / review.
                RAISE EXCEPTION 'sub_reverse_order_payment: payment % was applied concurrently; retry', p_gateway_payment_id;
            END IF;
            RETURN json_build_object('result', 'other_payment', 'tenant_id', v_order.tenant_id,
                'paid_by', v_order.gateway_payment_id);
        END IF;

        v_total := CASE WHEN p_kind = 'chargeback' THEN v_order.amount_cents
                        ELSE GREATEST(v_order.amount_reversed_cents, COALESCE(p_reversed_total_cents, 0)) END;

        IF v_order.reversed_payment_id IS NOT NULL THEN
            -- Already marked (replay, or a lost dispute after the refund).
            UPDATE subscription_orders
            SET amount_reversed_cents = GREATEST(amount_reversed_cents, v_total),
                status = CASE WHEN p_kind = 'chargeback' THEN 'chargeback' ELSE status END,
                updated_at = NOW()
            WHERE id = v_order.id;
            RETURN json_build_object('result', 'already_applied', 'tenant_id', v_order.tenant_id);
        END IF;

        -- Any reversal (also a partial refund) blocks the order: what the
        -- late capture should grant is then a human decision.
        UPDATE subscription_orders
        SET status = p_kind,
            reversed_payment_id = p_gateway_payment_id,
            amount_reversed_cents = v_total,
            reversed_at = NOW(),
            updated_at = NOW()
        WHERE id = v_order.id;
        RETURN json_build_object(
            'result', 'reversed_before_capture',
            'tenant_id', v_order.tenant_id,
            'plan_code', v_order.plan_code,
            'amount_cents', v_order.amount_cents,
            'amount_reversed_cents', v_total
        );
    END IF;

    SELECT * INTO v_sub
    FROM subscriptions
    WHERE platform_code = v_order.platform_code AND tenant_id = v_order.tenant_id
    FOR UPDATE;

    IF v_sub IS NULL THEN
        RAISE EXCEPTION 'sub_reverse_order_payment: payment % (platform_code %) has no subscription row', p_gateway_payment_id, p_platform_code;
    END IF;

    SELECT * INTO v_order FROM subscription_orders WHERE id = v_order.id FOR UPDATE;

    IF v_order.status IN ('refunded', 'chargeback') THEN
        -- Already fully reversed: the time is already gone. A lost dispute
        -- after a refund only relabels it.
        IF p_kind = 'chargeback' AND v_order.status = 'refunded' THEN
            UPDATE subscription_orders SET status = 'chargeback', updated_at = NOW() WHERE id = v_order.id;
            UPDATE subscription_payments SET status = 'chargeback'
            WHERE platform_code = p_platform_code AND gateway_payment_id = p_gateway_payment_id;
            IF v_sub.status = 'refunded' THEN
                UPDATE subscriptions SET status = 'chargeback', updated_at = NOW() WHERE id = v_sub.id
                RETURNING * INTO v_sub;
            END IF;
        END IF;
        RETURN json_build_object(
            'result', 'already_applied',
            'tenant_id', v_sub.tenant_id,
            'status', v_sub.status,
            'expires_at', v_sub.expires_at
        );
    END IF;

    IF p_kind = 'chargeback' THEN
        -- A lost dispute takes the whole payment back.
        v_total := v_order.amount_cents;
    ELSE
        IF p_reversed_total_cents IS NULL OR p_reversed_total_cents <= 0 THEN
            RETURN json_build_object('result', 'unknown_amount', 'tenant_id', v_order.tenant_id);
        END IF;
        v_total := GREATEST(v_order.amount_reversed_cents, p_reversed_total_cents);
    END IF;

    IF v_total < v_order.amount_cents THEN
        UPDATE subscription_orders
        SET amount_reversed_cents = v_total, updated_at = NOW()
        WHERE id = v_order.id;
        RETURN json_build_object(
            'result', 'partial',
            'tenant_id', v_order.tenant_id,
            'amount_cents', v_order.amount_cents,
            'amount_reversed_cents', v_total,
            'status', v_sub.status,
            'expires_at', v_sub.expires_at
        );
    END IF;

    UPDATE subscription_payments SET status = p_kind
    WHERE platform_code = p_platform_code AND gateway_payment_id = p_gateway_payment_id;

    IF v_order.period_start IS NULL OR v_order.period_end IS NULL THEN
        UPDATE subscription_orders
        SET status = p_kind, amount_reversed_cents = v_total, reversed_at = NOW(), updated_at = NOW()
        WHERE id = v_order.id;
        RETURN json_build_object('result', 'no_ledger', 'tenant_id', v_order.tenant_id);
    END IF;

    -- The unused part of this payment's period, never past the current expiry.
    v_from := GREATEST(v_order.period_start, NOW());
    v_removed := GREATEST(INTERVAL '0', LEAST(v_order.period_end, v_sub.expires_at) - v_from);

    IF v_removed > INTERVAL '0' THEN
        -- Later orders were stacked after this one: move them back too.
        UPDATE subscription_orders
        SET period_start = period_start - v_removed,
            period_end = period_end - v_removed,
            updated_at = NOW()
        WHERE platform_code = v_order.platform_code
          AND tenant_id = v_order.tenant_id
          AND id <> v_order.id
          AND status = 'paid'
          AND period_start >= v_order.period_end;
    END IF;

    UPDATE subscription_orders
    SET status = p_kind,
        amount_reversed_cents = v_total,
        period_end = period_end - v_removed,
        reversed_at = NOW(),
        updated_at = NOW()
    WHERE id = v_order.id;

    v_new_expires := v_sub.expires_at - v_removed;
    v_new_status := CASE WHEN v_new_expires <= NOW() THEN p_kind ELSE v_sub.status END;

    UPDATE subscriptions
    SET expires_at = v_new_expires,
        status = v_new_status,
        updated_at = NOW()
    WHERE id = v_sub.id
    RETURNING * INTO v_sub;

    RETURN json_build_object(
        'result', 'reversed',
        'tenant_id', v_sub.tenant_id,
        'removed_seconds', FLOOR(EXTRACT(EPOCH FROM v_removed))::BIGINT,
        'status', v_sub.status,
        'expires_at', v_sub.expires_at,
        'is_active', (v_sub.expires_at > NOW() AND v_sub.status NOT IN ('suspended', 'refunded', 'chargeback'))
    );
END;
$$;
