-- Actor: system (helper; asserts the actor itself, its callers are all system-scope functions). Now STABLE, not IMMUTABLE:
-- framework_assert_actor reads the actor tables, so an IMMUTABLE declaration would be a lie to the planner.
-- Tenant id as handed over by callers (text: a JWT claim, a route parameter) -> the uuid the subscription tables key on
-- (17.8.0: subscriptions / subscription_payments / subscription_orders .tenant_id are uuid so a platform can reference its tenants table).
-- NULL for anything that is not a uuid: a read with a malformed id finds nothing; a write fails on NOT NULL, never stores a guess.
CREATE OR REPLACE FUNCTION _sub_tenant_uuid(
    p_actor UUID,
    p_scope TEXT,
    p_text TEXT
)
RETURNS UUID
LANGUAGE plpgsql
STABLE
AS $$
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'helper', NULL, NULL, NULL);
    RETURN CASE
        WHEN p_text ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' THEN p_text::uuid
        ELSE NULL
    END;
END;
$$;
