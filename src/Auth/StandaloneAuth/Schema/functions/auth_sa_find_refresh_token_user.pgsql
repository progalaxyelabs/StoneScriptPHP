-- auth_sa_find_refresh_token_user - the account behind an unexpired refresh token (by hash).
-- No row = unknown, revoked or expired token.
CREATE OR REPLACE FUNCTION auth_sa_find_refresh_token_user(
    p_token_hash TEXT
) RETURNS TABLE (
    o_user_id BIGINT,
    o_email TEXT,
    o_name TEXT
) LANGUAGE plpgsql STABLE AS $$
BEGIN
    RETURN QUERY
    SELECT u.id, u.email, u.name
    FROM auth_standalone_refresh_tokens t
    JOIN auth_standalone_users u ON u.id = t.user_id
    WHERE t.token_hash = p_token_hash
      AND t.expires_at > NOW();
END;
$$;
