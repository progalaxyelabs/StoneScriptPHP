-- StoneScriptPHP :: Subscriptions :: functions :: sub_record_order
--
-- Record, server-side, the payment order the app just created at the payment
-- gateway for (platform_code, tenant_id, plan_code). Called by
-- SubscriptionCheckout::createOrder() right after PaymentProvider::createOrder().
--
-- The webhook later resolves a payment ONLY through this record (by the
-- payment's order id), never through anything the payer sent.
--
--   - The plan must exist, be active and be priced, and the order's amount and
--     currency must equal the plan's: an order can only be recorded for the
--     price the server charges.
--   - duration_days is copied from the plan now, so a later plan edit does not
--     change what an already-created order grants.
--   - Idempotent: recording the same order again with the same values returns
--     the existing row; recording an existing order id with DIFFERENT values
--     raises (one gateway order id names exactly one purchase).
-- Actor: system (subscription write path, called by the platform service account from SubscriptionCheckout)
CREATE OR REPLACE FUNCTION sub_record_order(
    p_actor UUID,
    p_scope TEXT,
    p_platform_code VARCHAR,
    p_tenant_id TEXT,
    p_plan_code VARCHAR,
    p_gateway_order_id VARCHAR,
    p_amount_cents INTEGER,
    p_currency VARCHAR
)
RETURNS JSON
LANGUAGE plpgsql
AS $$
DECLARE
    v_plan RECORD;
    v_order RECORD;
    v_tid UUID;
    v_currency VARCHAR := UPPER(TRIM(COALESCE(p_currency, '')));
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'system', NULL, NULL, NULL);
    v_tid := _sub_tenant_uuid(p_actor, p_scope, p_tenant_id);

    IF v_tid IS NULL THEN
        RAISE EXCEPTION 'sub_record_order: tenant_id % is not a uuid', p_tenant_id;
    END IF;
    IF COALESCE(p_platform_code, '') = '' OR COALESCE(p_tenant_id, '') = ''
       OR COALESCE(p_plan_code, '') = '' OR COALESCE(p_gateway_order_id, '') = '' THEN
        RAISE EXCEPTION 'sub_record_order: platform_code, tenant_id, plan_code and gateway_order_id are required';
    END IF;

    SELECT plan_code, amount_cents, UPPER(TRIM(currency)) AS currency, duration_days
    INTO v_plan
    FROM subscription_plans
    WHERE platform_code = p_platform_code AND plan_code = p_plan_code AND is_active = true;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'sub_record_order: plan % is not an active plan on platform %', p_plan_code, p_platform_code;
    END IF;
    IF v_plan.amount_cents <= 0 OR v_plan.duration_days <= 0 THEN
        RAISE EXCEPTION 'sub_record_order: plan % has no price or no duration — it cannot be bought', p_plan_code;
    END IF;
    IF p_amount_cents IS DISTINCT FROM v_plan.amount_cents OR v_currency <> v_plan.currency THEN
        RAISE EXCEPTION 'sub_record_order: order % is for % %, but plan % costs % %', p_gateway_order_id, p_amount_cents, v_currency, p_plan_code, v_plan.amount_cents, v_plan.currency;
    END IF;

    INSERT INTO subscription_orders (
        platform_code, tenant_id, plan_code, gateway_order_id,
        amount_cents, currency, duration_days, status
    ) VALUES (
        p_platform_code, v_tid, p_plan_code, p_gateway_order_id,
        v_plan.amount_cents, v_plan.currency, v_plan.duration_days, 'created'
    )
    ON CONFLICT (platform_code, gateway_order_id) DO NOTHING;

    SELECT * INTO v_order
    FROM subscription_orders
    WHERE platform_code = p_platform_code AND gateway_order_id = p_gateway_order_id;

    IF v_order.tenant_id::text IS DISTINCT FROM v_tid::text
       OR v_order.plan_code IS DISTINCT FROM p_plan_code
       OR v_order.amount_cents IS DISTINCT FROM p_amount_cents
       OR v_order.currency IS DISTINCT FROM v_currency THEN
        RAISE EXCEPTION 'sub_record_order: order % is already recorded for a different tenant/plan/amount', p_gateway_order_id;
    END IF;

    RETURN json_build_object(
        'order_id', v_order.gateway_order_id,
        'platform_code', v_order.platform_code,
        'tenant_id', v_order.tenant_id,
        'plan_code', v_order.plan_code,
        'amount_cents', v_order.amount_cents,
        'currency', v_order.currency,
        'duration_days', v_order.duration_days,
        'status', v_order.status
    );
END;
$$;
