-- StoneScriptPHP :: Subscriptions :: tables :: subscription_orders
--
-- The SERVER-SIDE record of every payment order the app creates for a
-- subscription (SubscriptionCheckout::createOrder / sub_record_order), and
-- the ledger of what each paid order granted.
--
-- Why it exists: a payment webhook is signed by the payment gateway, but
-- everything inside a payment that the payer can influence in the browser
-- (checkout notes, e-mail, contact) is NOT trustworthy. The webhook resolves
-- a payment ONLY through payment.order_id -> this table, so the tenant, plan,
-- price and currency always come from what the server recorded when it
-- created the order. A payment whose order is not in this table is not a
-- subscription payment and is ignored.
--
-- The period columns record exactly which time a paid order added to the
-- subscription, so a refund / lost dispute can take away ONLY that time
-- (sub_reverse_order_payment) instead of revoking the whole subscription.
--
-- status: created -> paid -> refunded | chargeback
--         created -> refunded | chargeback when a refund / lost dispute
--         arrives BEFORE its capture was applied: reversed_payment_id is set
--         and the order can never be applied (sub_apply_order_payment returns
--         order_reversed).
--
-- New table, additive only: safe on existing installs.
CREATE TABLE IF NOT EXISTS subscription_orders (
    id SERIAL PRIMARY KEY,
    platform_code VARCHAR(50) NOT NULL,
    tenant_id UUID NOT NULL,
    plan_code VARCHAR(50) NOT NULL,
    payment_gateway VARCHAR(50) NOT NULL DEFAULT 'razorpay',
    gateway_order_id VARCHAR(100) NOT NULL,
    amount_cents INTEGER NOT NULL,
    currency VARCHAR(3) NOT NULL,
    duration_days INTEGER NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'created',
    gateway_payment_id VARCHAR(100),
    period_start TIMESTAMPTZ,
    period_end TIMESTAMPTZ,
    amount_reversed_cents INTEGER NOT NULL DEFAULT 0,
    reversed_payment_id VARCHAR(100),
    paid_at TIMESTAMPTZ,
    reversed_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE(platform_code, gateway_order_id)
);
CREATE INDEX IF NOT EXISTS idx_subscription_orders_tenant ON subscription_orders(platform_code, tenant_id);
CREATE INDEX IF NOT EXISTS idx_subscription_orders_tenant_id ON subscription_orders(tenant_id);

-- One gateway payment pays at most one order.
CREATE UNIQUE INDEX IF NOT EXISTS uq_subscription_orders_payment
    ON subscription_orders (platform_code, gateway_payment_id)
    WHERE gateway_payment_id IS NOT NULL;
