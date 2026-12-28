-- auth_rt_revoke_all_for_subject - logout-everywhere / password change / emergency revocation.
-- p_purpose NULL = every purpose.
-- Actor: system (password change / emergency revocation: never a self-service call from an anonymous caller)
CREATE OR REPLACE FUNCTION auth_rt_revoke_all_for_subject(p_actor UUID, p_scope TEXT, p_subject TEXT, p_purpose TEXT)
RETURNS TABLE (o_deleted INT) LANGUAGE plpgsql AS $$
DECLARE n INT;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'system', NULL, NULL, NULL);
    DELETE FROM auth_refresh_tokens
    WHERE subject = p_subject AND (p_purpose IS NULL OR purpose = p_purpose);
    GET DIAGNOSTICS n = ROW_COUNT;
    RETURN QUERY SELECT n;
END;
$$;
