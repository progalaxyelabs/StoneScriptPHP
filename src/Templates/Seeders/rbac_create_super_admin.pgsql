-- rbac_create_super_admin - create one email/password user and give it the super_admin role, in one transaction.
-- Staged by `php stone seed rbac`; called by `php stone create:admin` through Database::fn().
-- Actor: system (the platform service runs the bootstrap; no human actor exists before the first admin)
--
--   o_status  created  the user was created and given super_admin
--             exists   a user with this email already exists (nothing changed)
--             no_role  the super_admin role is missing: the RBAC seed migration has not run (nothing changed)
--
-- LANGUAGE plpgsql on purpose: the gateway deploys functions BEFORE migrations, and the tables this reads
-- (users, roles, user_roles) may be created by a migration in the same deploy.
CREATE OR REPLACE FUNCTION rbac_create_super_admin(
    p_actor UUID,
    p_scope TEXT,
    p_email TEXT,
    p_display_name TEXT,
    p_password_hash TEXT
) RETURNS TABLE (
    o_status TEXT,
    o_user_id INTEGER
) LANGUAGE plpgsql AS $$
DECLARE
    v_role_id INTEGER;
    v_user_id INTEGER;
BEGIN
    PERFORM framework_assert_actor(p_actor, p_scope, 'system', NULL, NULL, NULL);
    SELECT r.role_id INTO v_role_id FROM roles r WHERE r.name = 'super_admin';
    IF v_role_id IS NULL THEN
        RETURN QUERY SELECT 'no_role'::TEXT, NULL::INTEGER;
        RETURN;
    END IF;

    -- Same case-insensitive email rule as auth_ep_register (same lock key).
    PERFORM pg_advisory_xact_lock(hashtext('auth_ep_email:' || lower(p_email)));
    IF EXISTS (SELECT 1 FROM users u WHERE lower(u.email) = lower(p_email)) THEN
        RETURN QUERY SELECT 'exists'::TEXT, NULL::INTEGER;
        RETURN;
    END IF;

    INSERT INTO users (email, display_name, password_hash, email_verified)
    VALUES (p_email, p_display_name, p_password_hash, TRUE)
    ON CONFLICT (email) WHERE email IS NOT NULL DO NOTHING
    RETURNING user_id INTO v_user_id;

    IF v_user_id IS NULL THEN
        RETURN QUERY SELECT 'exists'::TEXT, NULL::INTEGER;
        RETURN;
    END IF;

    INSERT INTO user_roles (user_id, role_id) VALUES (v_user_id, v_role_id);

    RETURN QUERY SELECT 'created'::TEXT, v_user_id;
END;
$$;
