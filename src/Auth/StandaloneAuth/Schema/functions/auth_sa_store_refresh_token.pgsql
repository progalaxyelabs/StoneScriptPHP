-- auth_sa_store_refresh_token - persist one refresh token (by hash) for an account.
-- Also removes a few expired rows per call so abandoned tokens do not accumulate (bounded, SKIP LOCKED).
CREATE OR REPLACE FUNCTION auth_sa_store_refresh_token(
    p_user_id BIGINT,
    p_token_hash TEXT,
    p_expires_at TIMESTAMPTZ
) RETURNS TABLE (
    o_stored INT
) LANGUAGE plpgsql AS $$
DECLARE
    n INT;
BEGIN
    DELETE FROM auth_standalone_refresh_tokens
    WHERE token_hash IN (
        SELECT t.token_hash FROM auth_standalone_refresh_tokens t
        WHERE t.expires_at <= NOW()
        ORDER BY t.expires_at LIMIT 25
        FOR UPDATE SKIP LOCKED
    );

    INSERT INTO auth_standalone_refresh_tokens (token_hash, user_id, expires_at)
    VALUES (p_token_hash, p_user_id, p_expires_at)
    ON CONFLICT (token_hash) DO NOTHING;
    GET DIAGNOSTICS n = ROW_COUNT;

    RETURN QUERY SELECT n;
END;
$$;
