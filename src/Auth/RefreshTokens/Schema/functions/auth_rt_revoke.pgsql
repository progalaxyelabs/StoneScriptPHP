-- auth_rt_revoke - hard-delete one refresh token row. Absent hash = no-op (0).
-- Actor: public (the token is the credential; anonymous caller)
CREATE OR REPLACE FUNCTION auth_rt_revoke(p_actor UUID, p_scope TEXT, p_token_hash TEXT)
RETURNS TABLE (o_deleted INT) LANGUAGE plpgsql AS $$
DECLARE n INT;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'service', NULL, NULL, NULL);
    DELETE FROM auth_refresh_tokens WHERE token_hash = p_token_hash;
    GET DIAGNOSTICS n = ROW_COUNT;
    RETURN QUERY SELECT n;
END;
$$;
