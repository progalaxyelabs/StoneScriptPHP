<?php

namespace StoneScriptPHP\Auth;

/**
 * Token Storage Interface
 *
 * @deprecated since 6.2.0 — use {@see RefreshTokenStore} for the body-mode
 *   auth-token/API-token refresh flow the platforms actually uses. This interface serves ONLY
 *   the framework's cookie/CSRF `Routes/RefreshRoute`/`LogoutRoute` flow and its
 *   contract is INCOMPATIBLE with the settled model in two ways:
 *     1. Its `revokeRefreshToken()` docblock says "mark as revoked, don't delete —
 *        keep audit trail" (soft-delete). The settled model is REVOKE = DELETE the
 *        row (hard); see RefreshTokenStore.
 *     2. It has no `purpose` discriminator, so it cannot persist BOTH identity and
 *        API-token refresh tokens in one store.
 *   New code MUST implement RefreshTokenStore and gate refresh routes with
 *   RefreshTokenMiddleware. This interface is retained only so the legacy cookie
 *   routes keep compiling until they are removed.
 *
 * Optional interface for refresh token storage and blacklisting.
 * Implement this interface if you need to:
 * - Store refresh tokens in database
 * - Revoke tokens on logout
 * - Track token usage (IP, user agent, last used)
 * - Implement device management
 * - Support token rotation
 *
 * If you don't implement this interface, the framework will use
 * stateless JWT tokens (rely on expiry only, no revocation).
 *
 * Example implementation. Each operation is one PostgreSQL function of your app's schema, called through
 * Database::fn() (the framework's one database API; never build SQL in PHP):
 *
 * class PostgresTokenStorage implements TokenStorageInterface {
 *     public function storeRefreshToken(string $tokenHash, string $userId, int $expiresAt, array $metadata = []): void {
 *         Database::fn('app_refresh_token_store', [
 *             $tokenHash,
 *             $userId,
 *             gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
 *             $metadata['ip_address'] ?? null,
 *             $metadata['user_agent'] ?? null,
 *         ]);
 *     }
 *
 *     public function validateRefreshToken(string $tokenHash): bool {
 *         return (bool) (Database::fn('app_refresh_token_is_valid', [$tokenHash])[0]['o_valid'] ?? false);
 *     }
 *
 *     public function revokeRefreshToken(string $tokenHash): void {
 *         Database::fn('app_refresh_token_revoke', [$tokenHash]);
 *     }
 *
 *     public function revokeAllUserTokens(string $userId): void {
 *         Database::fn('app_refresh_token_revoke_all_for_user', [$userId]);
 *     }
 * }
 *
 * Usage with AuthRoutes:
 *   $tokenStorage = new PostgresTokenStorage();
 *   AuthRoutes::register($router, ['token_storage' => $tokenStorage]);
 */
interface TokenStorageInterface
{
    /**
     * Store a refresh token in persistent storage
     *
     * @param string $tokenHash SHA256 hash of the refresh token (never store plaintext!)
     * @param string $userId User ID associated with this token
     * @param int $expiresAt Unix timestamp when token expires
     * @param array $metadata Optional metadata (ip_address, user_agent, device_name, etc.)
     * @return void
     */
    public function storeRefreshToken(
        string $tokenHash,
        string $userId,
        int $expiresAt,
        array $metadata = []
    ): void;

    /**
     * Validate that a refresh token exists and is not revoked
     *
     * @param string $tokenHash SHA256 hash of the refresh token
     * @return bool True if token is valid and not revoked, false otherwise
     */
    public function validateRefreshToken(string $tokenHash): bool;

    /**
     * Revoke a specific refresh token
     *
     * This should mark the token as revoked (don't delete it - keep audit trail).
     *
     * @param string $tokenHash SHA256 hash of the refresh token
     * @return void
     */
    public function revokeRefreshToken(string $tokenHash): void;

    /**
     * Revoke all refresh tokens for a user
     *
     * Useful for:
     * - Forced logout from all devices
     * - Password change
     * - Security breach response
     *
     * @param string $userId User ID whose tokens should be revoked
     * @return void
     */
    public function revokeAllUserTokens(string $userId): void;

    /**
     * Update last used timestamp for a token (optional)
     *
     * Track when a token was last used for security monitoring.
     * Return false if not implemented.
     *
     * @param string $tokenHash SHA256 hash of the refresh token
     * @return bool True if updated, false if not implemented
     */
    public function updateLastUsed(string $tokenHash): bool;

    /**
     * Get all active tokens for a user (optional)
     *
     * Useful for device management UI.
     * Return empty array if not implemented.
     *
     * @param string $userId User ID
     * @return array Array of token metadata (id, created_at, last_used_at, ip_address, user_agent, etc.)
     */
    public function getUserTokens(string $userId): array;

    /**
     * Clean up expired tokens (optional)
     *
     * Should be called periodically (e.g., via cron job) to remove
     * expired tokens from storage.
     *
     * @param int|null $olderThanDays Delete tokens expired more than X days ago (default: 30)
     * @return int Number of tokens deleted
     */
    public function cleanupExpiredTokens(?int $olderThanDays = 30): int;
}
