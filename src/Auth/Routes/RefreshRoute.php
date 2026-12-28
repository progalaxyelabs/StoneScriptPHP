<?php

namespace StoneScriptPHP\Auth\Routes;

use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\RsaJwtHandler;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\Auth\CookieHelper;
use StoneScriptPHP\Auth\CsrfHelper;
use StoneScriptPHP\Auth\AuthRoutes;
use StoneScriptPHP\Auth\RefreshClaims;
use StoneScriptPHP\Auth\RefreshTokens\RefreshRejectedException;
use StoneScriptPHP\Auth\RefreshTokens\RefreshTokenIssuer;
use StoneScriptPHP\Auth\RefreshTokens\RotatingRefreshTokenStore;

/**
 * Refresh Route
 *
 * Built-in route for refreshing access tokens using httpOnly cookies.
 *
 * Security features:
 * - Reads refresh token from httpOnly cookie (not request body)
 * - Validates CSRF token
 * - Issues new access token
 * - Rotates refresh token (invalidates old one)
 * - Sets new refresh token in httpOnly cookie
 *
 * Request:
 *   POST /auth/refresh
 *   Headers:
 *     Cookie: refresh_token=...
 *     X-CSRF-Token: ...
 *
 * Response:
 *   {
 *     "status": "ok",
 *     "data": {
 *       "access_token": "eyJ...",
 *       "expires_in": 900,
 *       "token_type": "Bearer"
 *     }
 *   }
 */
class RefreshRoute implements IRouteHandler
{
    private JwtHandlerInterface $jwtHandler;

    /** @var (callable(array<string,mixed>): (array<string,mixed>|null))|null */
    private $claimsProvider;

    /**
     * @param JwtHandlerInterface|null $jwtHandler Optional JWT handler (defaults to RsaJwtHandler)
     * @param (callable(array<string,mixed>): (array<string,mixed>|null))|null $claimsProvider Called with the verified
     *   refresh-token claims; returns the tenant and role claims read NOW from the database, or null when the member is
     *   gone (refresh refused). It may throw when the database cannot be read (answer 503, the old token stays usable).
     *   Without a provider the new tokens carry identity fields only: no tenant, no role.
     */
    public function __construct(?JwtHandlerInterface $jwtHandler = null, ?callable $claimsProvider = null)
    {
        $this->jwtHandler = $jwtHandler ?? new RsaJwtHandler();
        $this->claimsProvider = $claimsProvider;
    }

    /** A refused refresh: HTTP 401 with the stable machine code `invalid_grant` (message unchanged). */
    private static function refused(string $message, string $code = 'invalid_grant', int $status = 401): ApiResponse
    {
        $r = new ApiResponse('error', $message, null, $status);
        $r->errorCode = $code;
        return $r;
    }

    /**
     * The server could not verify tokens (key unreadable, JWKS unreachable): HTTP 503 and NO refusal code. Answering
     * `invalid_grant` here would make clients end every session during an outage.
     */
    private static function unavailable(\Throwable $e): ApiResponse
    {
        log_error('RefreshRoute: token verification unavailable: ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
        http_response_code(503);
        return self::refused('Token verification is temporarily unavailable. Try again shortly.', 'token_verifier_unavailable', 503);
    }

    public function validation_rules(): array
    {
        // No body validation needed - uses cookies and headers
        return [];
    }

    public function process(): ApiResponse
    {
        // 1. Validate CSRF token
        if (!CsrfHelper::validateRequest()) {
            log_error('RefreshRoute: CSRF validation failed');
            http_response_code(403);
            return new ApiResponse('error', 'CSRF token validation failed', null, 403);
        }

        // 2. Read refresh token from httpOnly cookie
        $refreshToken = CookieHelper::getRefreshToken();

        if (empty($refreshToken)) {
            log_error('RefreshRoute: No refresh token in cookie');
            http_response_code(401);
            return self::refused('No refresh token provided', 'invalid_request');
        }

        // 2b. Persisted sessions (REFRESH_TOKEN_STORE / auth.refresh_tokens): the issuer verifies the token, checks
        // its row, rotates it (a rotating store always rotates here: the cookie carries the successor
        // automatically) and revokes the whole session on replay of a spent token.
        $issuer = RefreshTokenIssuer::configured();
        if ($issuer !== null) {
            try {
                $issued = $issuer->refresh($refreshToken, null, $issuer->store() instanceof RotatingRefreshTokenStore);
            } catch (\StoneScriptPHP\Auth\TokenVerifierUnavailableException $e) {
                return self::unavailable($e);
            } catch (RefreshRejectedException $e) {
                log_info('RefreshRoute: refresh refused (' . $e->reason() . ')');
                http_response_code(401);
                return self::refused('Invalid or expired refresh token');
            }
            if ($issued->refreshToken !== null) {
                $cookieTtl = $issuer->refreshTtl();
                CookieHelper::setRefreshToken($issued->refreshToken, $cookieTtl);
                CookieHelper::setCsrfToken(CsrfHelper::generate(), $cookieTtl);
            }
            return new ApiResponse('ok', [
                'access_token' => $issued->accessToken,
                'expires_in' => $issued->expiresIn,
                'token_type' => 'Bearer'
            ]);
        }

        // 3. Verify refresh token using RsaJwtHandler
        try {
            $payload = $this->jwtHandler instanceof \StoneScriptPHP\Auth\StrictTokenVerifier
                ? $this->jwtHandler->verifyTokenStrict($refreshToken)
                : $this->jwtHandler->verifyToken($refreshToken);
        } catch (\StoneScriptPHP\Auth\TokenVerifierUnavailableException $e) {
            return self::unavailable($e);
        }

        if ($payload === false) {
            log_error('RefreshRoute: Invalid or expired refresh token');
            http_response_code(401);
            return self::refused('Invalid or expired refresh token');
        }

        // 4. Verify token type is 'refresh'
        if (!isset($payload['type']) || $payload['type'] !== 'refresh') {
            log_error('RefreshRoute: Token is not a refresh token');
            http_response_code(401);
            return self::refused('Invalid token type');
        }

        // 4b. Turned-off identity, asked of auth now (never the kept copy) and BEFORE the token storage marks the old
        // token as used: auth unreachable is a 503 and the old token stays usable. A token that names no identity
        // cannot be checked and is refused (the person signs in again and gets one that can).
        $signInTime = null;
        if ($this->jwtHandler instanceof \StoneScriptPHP\Auth\FreshRevocationCheck) {
            try {
                if ($this->jwtHandler->refusesFresh($refreshToken)) {
                    log_info('RefreshRoute: identity turned off or unnamed; refresh refused');
                    http_response_code(401);
                    return self::refused('Invalid or expired refresh token');
                }
            } catch (\StoneScriptPHP\Auth\TokenVerifierUnavailableException $e) {
                return self::unavailable($e);
            }
            $signInTime = $this->jwtHandler->signInTimeOf($refreshToken);
        }

        // 4c. What the person may do is read again, never copied from the old token: a removed or demoted member must
        // not keep tenant and role through a refresh (the token lives for months). Done BEFORE the old token is marked
        // used, so an unreadable database is a retryable 503 and the old token stays usable.
        $fresh = RefreshClaims::identityOnly($payload);
        if ($this->claimsProvider !== null) {
            try {
                $resolved = ($this->claimsProvider)($payload);
            } catch (\Throwable $e) {
                log_error('RefreshRoute: claims lookup failed: ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                http_response_code(503);
                return self::refused('Could not check access right now. Try again shortly.', 'token_verifier_unavailable', 503);
            }
            if ($resolved === null) {
                log_info('RefreshRoute: member is gone; refresh refused');
                http_response_code(401);
                return self::refused('Invalid or expired refresh token');
            }
            $fresh = RefreshClaims::identityOnly($payload) + $resolved;
        }

        // 5. Check token storage (if provided)
        $tokenStorage = AuthRoutes::getTokenStorage();
        if ($tokenStorage !== null) {
            $tokenHash = hash('sha256', $refreshToken);

            if (!$tokenStorage->validateRefreshToken($tokenHash)) {
                log_error('RefreshRoute: Refresh token revoked or not found in storage');
                http_response_code(401);
                return self::refused('Refresh token has been revoked');
            }

            // Update last used timestamp
            $tokenStorage->updateLastUsed($tokenHash);

            // Revoke old refresh token (rotation)
            $tokenStorage->revokeRefreshToken($tokenHash);
        }

        // 6. Extract user ID and claims
        $userId = $payload['user_id'] ?? $payload['sub'] ?? null;

        if ($userId === null) {
            log_error('RefreshRoute: No user_id in refresh token payload');
            http_response_code(401);
            return self::refused('Invalid token payload');
        }

        // 7. Generate new access token
        $env = \StoneScriptPHP\Env::get_instance();
        $accessTokenExpiry = $env->JWT_ACCESS_TOKEN_EXPIRY ?? 900; // 15 minutes

        $accessTokenPayload = [
            'user_id' => $userId,
            'sub' => $userId,
        ];

        // Only identity fields and what the claims provider just read ({@see RefreshClaims}).
        foreach ($fresh as $key => $value) {
            if (!in_array($key, ['user_id', 'sub', 'type', 'iat', 'exp', 'iss', 'nbf', 'aud', 'jti', 'purpose'], true)) {
                $accessTokenPayload[$key] = $value;
            }
        }

        if ($signInTime !== null) {
            $accessTokenPayload['auth_time'] = $signInTime;
        }
        $newAccessToken = $this->jwtHandler->generateToken($accessTokenPayload, $accessTokenExpiry, 'access');

        // 8. Generate new refresh token (rotation)
        $refreshTokenExpiry = $env->JWT_REFRESH_TOKEN_EXPIRY ?? 15552000; // 180 days

        // The identity claims travel with the rotated token, so the next refresh can still be checked against the
        // turned-off identity list. Tenant and role are the ones read again above, never the old token's.
        $refreshTokenPayload = [
            'user_id' => $userId,
            'sub' => $userId,
            'type' => 'refresh'
        ];
        foreach ($fresh as $key => $value) {
            if (!in_array($key, ['user_id', 'sub', 'type', 'iat', 'exp', 'iss', 'nbf', 'aud', 'jti', 'purpose'], true)) {
                $refreshTokenPayload[$key] = $value;
            }
        }

        if ($signInTime !== null) {
            $refreshTokenPayload['auth_time'] = $signInTime; // the original sign-in time, unchanged through every rotation
        }
        $newRefreshToken = $this->jwtHandler->generateToken($refreshTokenPayload, $refreshTokenExpiry, 'refresh');

        // 9. Store new refresh token (if storage provided)
        if ($tokenStorage !== null) {
            $newTokenHash = hash('sha256', $newRefreshToken);

            $metadata = [
                'ip_address' => client_ip(),
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
            ];

            $tokenStorage->storeRefreshToken(
                $newTokenHash,
                $userId,
                time() + $refreshTokenExpiry,
                $metadata
            );
        }

        // 10. Set new refresh token in httpOnly cookie
        CookieHelper::setRefreshToken($newRefreshToken, $refreshTokenExpiry);

        // 11. Generate new CSRF token
        $newCsrfToken = CsrfHelper::generate();
        CookieHelper::setCsrfToken($newCsrfToken, $refreshTokenExpiry);

        log_debug("RefreshRoute: Successfully refreshed token for user $userId");

        // 12. Return new access token
        return new ApiResponse('ok', [
            'access_token' => $newAccessToken,
            'expires_in' => $accessTokenExpiry,
            'token_type' => 'Bearer'
        ]);
    }
}
