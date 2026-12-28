-- auth_sa_create_user - register one account. The email check and the insert are one statement, so two
-- concurrent registrations of the same email cannot both succeed. No row = the email is already registered.
-- Actor: public (registration; the caller is anonymous at that point)
CREATE OR REPLACE FUNCTION auth_sa_create_user(
    p_actor UUID,
    p_scope TEXT,
    p_email TEXT,
    p_password_hash TEXT,
    p_name TEXT
) RETURNS TABLE (
    o_id BIGINT
) LANGUAGE plpgsql AS $$
DECLARE
    v_id BIGINT;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'service', NULL, NULL, NULL);
    INSERT INTO auth_standalone_users (email, password_hash, name)
    VALUES (p_email, p_password_hash, p_name)
    ON CONFLICT ((lower(email))) DO NOTHING
    RETURNING id INTO v_id;

    IF v_id IS NOT NULL THEN
        RETURN QUERY SELECT v_id;
    END IF;
END;
$$;
