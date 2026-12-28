-- auth_rt_revoke_family - delete every token of one session family.
-- Actor: public (the token is the credential; anonymous caller)
CREATE OR REPLACE FUNCTION auth_rt_revoke_family(p_actor UUID, p_scope TEXT, p_family_id UUID)
RETURNS TABLE (o_deleted INT) LANGUAGE plpgsql AS $$
DECLARE n INT;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'service', NULL, NULL, NULL);
    DELETE FROM auth_refresh_tokens WHERE family_id = p_family_id;
    GET DIAGNOSTICS n = ROW_COUNT;
    RETURN QUERY SELECT n;
END;
$$;
