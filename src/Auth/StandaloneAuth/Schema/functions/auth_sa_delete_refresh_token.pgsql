-- auth_sa_delete_refresh_token - revoke one refresh token (hard delete, by hash). Absent hash = no-op (0).
CREATE OR REPLACE FUNCTION auth_sa_delete_refresh_token(
    p_token_hash TEXT
) RETURNS TABLE (
    o_deleted INT
) LANGUAGE plpgsql AS $$
DECLARE
    n INT;
BEGIN
    DELETE FROM auth_standalone_refresh_tokens WHERE token_hash = p_token_hash;
    GET DIAGNOSTICS n = ROW_COUNT;
    RETURN QUERY SELECT n;
END;
$$;
