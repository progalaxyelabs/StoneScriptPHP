# Email + Password Authentication (scaffold)

`php stone generate auth:email-password` copies into your project:

| What | Where |
|------|-------|
| `001_create_users_table.sql`, `002_add_email_password_auth.sql` | main-database `migrations/` |
| `functions/auth_ep_*.pgsql` (one function per operation) | main-database `functions/` |
| `LoginRoute`, `RegisterRoute`, `VerifyEmailRoute`, `ResendVerificationRoute`, `PasswordResetRoute`, `PasswordResetConfirmRoute` | `src/App/Routes/Auth/` |

Apply the schema through the gateway:

```bash
php stone gateway:migrate-main
```

## How the routes reach the database

Only through `Database::fn()`, the framework's one database API. The routes never build SQL:

| Function | Used by | Does |
|----------|---------|------|
| `auth_ep_find_login(email)` | Login, PasswordReset, ResendVerification | the account for an email (case-insensitive) |
| `auth_ep_register(email, password_hash, display_name, email_verified)` | Register | creates the account; no row = email already registered (one statement, race-safe) |
| `auth_ep_save_verification_token(user_id, token_hash, expires_at)` | Register, ResendVerification | replaces the user's verification token |
| `auth_ep_verify_email(token_hash)` | VerifyEmail | consumes the token, marks the email verified (`verified` / `expired` / `invalid`) |
| `auth_ep_save_password_reset_token(user_id, token_hash, expires_at)` | PasswordReset | replaces the user's reset token |
| `auth_ep_reset_password(token_hash, password_hash)` | PasswordResetConfirm | consumes the token, sets the new password (`reset` / `expired` / `invalid`) |

Tokens sent by email are stored only as their SHA-256 hash.

## One account per email, case-insensitive

Register and login compare `lower(email)`, and `001_create_users_table.sql` adds a UNIQUE index on `lower(email)`.
If your `users` table already holds emails that differ only in case, that migration creates a plain index and logs
a WARNING instead, and login picks one of those accounts. Find them:

```sql
SELECT lower(email), count(*), string_agg(user_id::text, ', ') AS user_ids
FROM users WHERE email IS NOT NULL GROUP BY 1 HAVING count(*) > 1;
```

Keep one account per person, move their data onto it, delete the others (or give them a distinct email), then:
`CREATE UNIQUE INDEX idx_users_email_lower_unique ON users (lower(email)) WHERE email IS NOT NULL;`

## Multi-tenancy

This scaffold keeps its accounts in the **main database** only. Register, login, verify and reset are public
routes: the request carries no verified token, so nothing routes these calls to a tenant database, and since 17.0
a request header or host can never choose one. The `auth_ep_*` functions take no tenant id. Tenant membership
belongs in your own tables and functions, decided after login from the verified token.

## Environment

- `EMAIL_VERIFICATION_ENABLED` (default on): `false` creates accounts as verified and logs in on register.
- `APP_ENV=development` echoes verification/reset tokens in responses. Never set it in production.
- `APP_URL`, `APP_NAME`: used in the verification email.

## Upgrading from scaffolds generated before 17.0

The old routes used `tenant_db()` / `db_connection()` and raw SQL, which 17.0 removed. Regenerate the routes
(delete the old files first; the generator never overwrites) and add the `functions/auth_ep_*.pgsql` files.
Tokens issued by the old routes were stored in plain text and are not accepted by the new ones; users request
a new link. See `docs/upgrading/UPGRADE-17.md`.
