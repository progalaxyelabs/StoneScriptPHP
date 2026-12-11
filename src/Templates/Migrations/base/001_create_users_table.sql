-- Base Users Table
-- Created by: php stone generate auth:* (first auth method)
-- Description: Core user table that all auth methods share

CREATE TABLE IF NOT EXISTS users (
    user_id SERIAL PRIMARY KEY,
    display_name TEXT,
    email TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Email must be unique across all users
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email_unique ON users(email) WHERE email IS NOT NULL;

-- Emails are also unique case-insensitively, and login looks them up by lower(email).
-- A new install gets a UNIQUE index. A database that already holds emails differing only in case cannot take one:
-- it gets a plain index (so lookups stay fast) and a WARNING; merge those accounts, then create the unique index.
-- Find them with:  SELECT lower(email), count(*) FROM users WHERE email IS NOT NULL GROUP BY 1 HAVING count(*) > 1;
DO $$
BEGIN
    IF to_regclass('idx_users_email_lower_unique') IS NOT NULL OR to_regclass('idx_users_email_lower') IS NOT NULL THEN
        RETURN;
    END IF;
    IF EXISTS (SELECT 1 FROM users WHERE email IS NOT NULL GROUP BY lower(email) HAVING count(*) > 1) THEN
        RAISE WARNING 'users has emails that differ only in case; created a non-unique index on lower(email). Merge them, then: CREATE UNIQUE INDEX idx_users_email_lower_unique ON users (lower(email)) WHERE email IS NOT NULL;';
        CREATE INDEX idx_users_email_lower ON users (lower(email)) WHERE email IS NOT NULL;
    ELSE
        CREATE UNIQUE INDEX idx_users_email_lower_unique ON users (lower(email)) WHERE email IS NOT NULL;
    END IF;
END $$;

-- Index for lookups
CREATE INDEX IF NOT EXISTS idx_users_created_at ON users(created_at);

-- Auto-update updated_at timestamp
CREATE OR REPLACE FUNCTION update_users_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS users_updated_at_trigger ON users;
CREATE TRIGGER users_updated_at_trigger
    BEFORE UPDATE ON users
    FOR EACH ROW
    EXECUTE FUNCTION update_users_updated_at();
