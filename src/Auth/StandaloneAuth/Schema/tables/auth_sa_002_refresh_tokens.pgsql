-- auth_standalone_refresh_tokens - refresh tokens issued by AuthService standalone mode.
--
--   token_hash  SHA-256 hex of the token. The raw token is NEVER stored.
--
-- Idempotent: IF NOT EXISTS everywhere; safe to re-run on any DB at any state.

CREATE TABLE IF NOT EXISTS auth_standalone_refresh_tokens (
    token_hash TEXT PRIMARY KEY,
    user_id    BIGINT NOT NULL REFERENCES auth_standalone_users (id) ON DELETE CASCADE,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS auth_standalone_refresh_tokens_user_idx ON auth_standalone_refresh_tokens (user_id);
CREATE INDEX IF NOT EXISTS auth_standalone_refresh_tokens_expires_idx ON auth_standalone_refresh_tokens (expires_at);
