-- auth_sa_find_user_by_email - the account for a login attempt (case-insensitive email). No row = unknown email.
-- Actor: public (login attempt; the caller is anonymous at that point)
CREATE OR REPLACE FUNCTION auth_sa_find_user_by_email(
    p_actor UUID,
    p_scope TEXT,
    p_email TEXT
) RETURNS TABLE (
    o_id BIGINT,
    o_email TEXT,
    o_password_hash TEXT,
    o_name TEXT
) LANGUAGE plpgsql STABLE AS $$
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'service', NULL, NULL, NULL);
    RETURN QUERY
    SELECT u.id, u.email, u.password_hash, u.name
    FROM auth_standalone_users u
    WHERE lower(u.email) = lower(p_email);
END;
$$;
