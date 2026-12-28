-- Actor: system (deprecated, no caller; stricter scope chosen because it reads subscriptions by e-mail)
-- DEPRECATED (16.2.2): the framework no longer calls this. A payer can type any
-- e-mail at checkout, so never use it to decide whose subscription a payment
-- pays for; payments are bound through subscription_orders instead.
CREATE OR REPLACE FUNCTION sub_find_by_email(
    p_actor UUID,
    p_scope TEXT,
    p_email TEXT
)
RETURNS JSON
LANGUAGE plpgsql
AS $$
DECLARE
    v_sub RECORD;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'system', NULL, NULL, NULL);

    SELECT id, platform_code, tenant_id, owner_email, plan_code, status
    INTO v_sub
    FROM subscriptions
    WHERE LOWER(owner_email) = LOWER(p_email)
    ORDER BY created_at DESC
    LIMIT 1;

    IF NOT FOUND THEN
        RETURN NULL;
    END IF;

    RETURN json_build_object(
        'id', v_sub.id,
        'platform_code', v_sub.platform_code,
        'tenant_id', v_sub.tenant_id,
        'owner_email', v_sub.owner_email,
        'plan_code', v_sub.plan_code,
        'status', v_sub.status
    );
END;
$$;
