-- auth_standalone_users - accounts for AuthService standalone mode (AUTH_MODE=standalone).
-- See StoneScriptPHP\Auth\StandaloneAuth. Every read and write goes through the auth_sa_* functions.
--
-- Activate with: php stone gateway:migrate-vendor-main --only=StandaloneAuth
--
-- Before 17.0 StandaloneAuth created a table named `users` at runtime. That name is left alone here;
-- see docs/upgrading/UPGRADE-17.md for copying old rows into this table.
--
-- Idempotent: IF NOT EXISTS everywhere; safe to re-run on any DB at any state.

CREATE TABLE IF NOT EXISTS auth_standalone_users (
    id            BIGSERIAL PRIMARY KEY,
    email         TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    name          TEXT,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- One account per email, case-insensitive (lookups use lower(email) too).
CREATE UNIQUE INDEX IF NOT EXISTS auth_standalone_users_email_key ON auth_standalone_users (lower(email));
