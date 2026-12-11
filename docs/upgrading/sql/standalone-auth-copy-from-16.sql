-- Copy StandaloneAuth accounts and live refresh tokens from the pre-17.0 tables into the 17.0 tables.
--
-- Before 17.0, AuthService standalone mode created `users` and `refresh_tokens` at runtime and stored refresh
-- tokens in plain text. 17.0 keeps its data in `auth_standalone_users` / `auth_standalone_refresh_tokens`
-- (src/Auth/StandaloneAuth/Schema) and stores only the SHA-256 hex of each token.
--
-- Run it ONCE, by hand (psql -f), on a database you have backed up, AFTER
--   php stone gateway:migrate-vendor-main --only=StandaloneAuth
-- and BEFORE the application serves any 17.0 traffic. STOP the 16.x application first and keep it stopped until
-- 17.0 takes over: an account it creates after the copy is not copied, and its id is handed to the next 17.0 sign-up. This is a MUST, not a recommendation: the 17.0 table numbers
-- accounts from 1, so an account registered on 17.0 before the copy gets an id that belongs to an old account,
-- and a JWT carries that id. The script therefore refuses when the 17.0 table holds any account it did not copy.
-- Do not put it in a gateway migration: it refuses on any database without the old tables.
--
-- It copies; it never changes or deletes the old tables. Drop them yourself once you have checked the copy.
--
-- It refuses (and copies nothing) when:
--   - the old tables are not the ones StandaloneAuth created;
--   - two old accounts differ only in the case of their email (17.0 allows one account per email, case-insensitive);
--   - auth_standalone_users holds any row that is not an exact copy of an old account (same id, email,
--     password_hash and created_at), i.e. someone already signed up on 17.0;
--   - it already ran and an account it copied has since been deleted (a re-run would restore it).
-- While it runs it holds an EXCLUSIVE lock on the 17.0 tables, so no sign-up or login can write in between.
--
-- Re-running copies nothing new: refresh tokens are copied only for accounts copied by THIS run, so a re-run never
-- brings back a session logged out on 17.0. Run a re-run in the same TimeZone as the first run (see below).
--
-- Old timestamps had no time zone; they are read in this session's TimeZone. Set it to the PHP time zone the
-- application ran with before running this file, e.g.  SET TIME ZONE 'UTC';

BEGIN;

CREATE TEMP TABLE standalone_auth_copied (id BIGINT PRIMARY KEY) ON COMMIT DROP;

DO $$
DECLARE
    v_list TEXT;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'password_hash')
       OR NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'id')
       OR NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'refresh_tokens' AND column_name = 'token')
    THEN
        RAISE EXCEPTION 'No pre-17.0 StandaloneAuth tables here (need users.id, users.password_hash, refresh_tokens.token). Nothing was copied.';
    END IF;

    IF to_regclass('auth_standalone_users') IS NULL OR to_regclass('auth_standalone_refresh_tokens') IS NULL THEN
        RAISE EXCEPTION 'The 17.0 StandaloneAuth tables are missing. Run php stone gateway:migrate-vendor-main --only=StandaloneAuth first. Nothing was copied.';
    END IF;

    -- Held until COMMIT: no sign-up (insert) and no token write can happen while we check and copy.
    -- Tokens first: a token write locks its table before the users row it references, so the same order here
    -- cannot deadlock with one.
    LOCK TABLE auth_standalone_refresh_tokens, auth_standalone_users IN EXCLUSIVE MODE;
    LOCK TABLE users, refresh_tokens IN SHARE MODE;

    SELECT string_agg(email, ', ') INTO v_list
    FROM (SELECT lower(email) AS email FROM users GROUP BY lower(email) HAVING count(*) > 1) d;
    IF v_list IS NOT NULL THEN
        RAISE EXCEPTION 'These emails belong to more than one old account (case-insensitive): %. Merge them first. Nothing was copied.', v_list;
    END IF;

    -- Every row already in the 17.0 table must be one this script copied before. Anything else is a 17.0 sign-up:
    -- its id may belong to an old account, and registration does not prove email ownership, so copying now could
    -- hand an old account's data or sessions to someone else.
    SELECT string_agg('id ' || n.id, ', ' ORDER BY n.id) INTO v_list
    FROM auth_standalone_users n
    WHERE NOT EXISTS (
        SELECT 1 FROM users o
        WHERE o.id = n.id
          AND o.email = n.email
          AND o.password_hash = n.password_hash
          AND (o.created_at IS NULL OR o.created_at = n.created_at)
    );
    IF v_list IS NOT NULL THEN
        RAISE EXCEPTION 'auth_standalone_users already holds accounts that were not copied from the old tables (%): the app served 17.0 sign-ups before this copy. Copying now could give old accounts to other people. If this is a re-run, first check that this session uses the same TimeZone as the first run (created_at is compared in it); otherwise restore the backup taken before the upgrade and run this file before serving 17.0 traffic, or move the accounts by hand. Nothing was copied.', v_list;
    END IF;

    -- The first run copies every old account in one transaction. So if the new table is not empty, every old
    -- account must be in it; a missing one was deleted on 17.0, and copying it again would bring back a removed
    -- account with its old sessions.
    IF EXISTS (SELECT 1 FROM auth_standalone_users) THEN
        SELECT string_agg('id ' || o.id, ', ' ORDER BY o.id) INTO v_list
        FROM users o
        WHERE NOT EXISTS (SELECT 1 FROM auth_standalone_users n WHERE n.id = o.id);
        IF v_list IS NOT NULL THEN
            RAISE EXCEPTION 'This copy already ran, and old accounts (%) are not in auth_standalone_users: either they were deleted after the copy (copying them again would restore removed accounts), or the 16.x app created them after the copy (their ids may already belong to 17.0 sign-ups). Resolve them by hand. Nothing was copied.', v_list;
        END IF;
    END IF;
END $$;

WITH ins AS (
    INSERT INTO auth_standalone_users (id, email, password_hash, name, created_at, updated_at)
    SELECT o.id, o.email, o.password_hash, o.name, COALESCE(o.created_at, NOW()), COALESCE(o.updated_at, NOW())
    FROM users o
    WHERE NOT EXISTS (SELECT 1 FROM auth_standalone_users n WHERE n.id = o.id)
    RETURNING id
)
INSERT INTO standalone_auth_copied (id) SELECT id FROM ins;

SELECT setval(pg_get_serial_sequence('auth_standalone_users', 'id'),
              (SELECT COALESCE(max(id), 0) + 1 FROM auth_standalone_users), false);

-- Live tokens, hashed, only for accounts copied by this run (a re-run never revives a session logged out on 17.0).
INSERT INTO auth_standalone_refresh_tokens (token_hash, user_id, expires_at, created_at)
SELECT encode(sha256(convert_to(rt.token, 'UTF8')), 'hex'), rt.user_id, rt.expires_at, COALESCE(rt.created_at, NOW())
FROM refresh_tokens rt
JOIN standalone_auth_copied c ON c.id = rt.user_id
WHERE rt.expires_at > NOW()
ON CONFLICT DO NOTHING;

COMMIT;
