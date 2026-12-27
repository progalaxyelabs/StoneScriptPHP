<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

use StoneScriptPHP\Env;

/**
 * HybridApiTokenJwtHandler — validates BOTH platform-minted API tokens and auth-service auth tokens.
 *
 * ## The problem it solves
 *
 * In the auth-token/API-token model (framework-spec.md §6) the platform mints two
 * completely different kinds of JWTs:
 *
 *   - **Auth token** — identity JWT issued by the central auth service.
 *     Signed with the auth service's private key, `iss` = AUTH_ISSUER.
 *     Validated via JWKS fetched from the auth service.
 *
 *   - **API token** — platform token issued by THIS platform's API.
 *     Signed with THIS platform's RSA key (JWT_PRIVATE_KEY_PATH), `iss` = JWT_ISSUER.
 *     Validated with the platform's own public key.
 *
 * The old `MultiAuthJwtAdapter` (JWKS-only) rejects platform-minted API tokens because it
 * only knows the auth service's public key — NOT the platform's. Using `RsaJwtHandler`
 * alone rejects auth tokens because their issuer and signature don't match the platform key.
 *
 * `HybridApiTokenJwtHandler` solves this by chaining both:
 *   1. Try platform RSA first (fast, no network) → succeeds for API tokens.
 *   2. Fall back to JWKS validation → succeeds for auth tokens.
 *
 * ## Validation order
 *
 * Platform RSA is tried first because:
 *   - It is fast (local key file, no network).
 *   - In steady state (all clients hold an API token), RSA succeeds immediately.
 *   - RSA gracefully returns `false` on key mismatch — NEVER throws beyond Exception.
 *
 * JWKS is the fallback for:
 *   - Auth tokens on protected routes (rare — usually exchange is the only auth-token-bearing route).
 *   - Transition period when old clients still hold auth tokens from a prior session.
 *
 * ## Usage in Application::run()
 *
 * Platforms do NOT need to instantiate this directly. It is the default JWT handler
 * for AUTH_MODE=external|hybrid when a platform RSA key exists. Override via the
 * `jwt.handler` injection key if needed:
 *
 *   Application::run([
 *       'jwt' => ['handler' => new HybridApiTokenJwtHandler(...)],
 *       'auth' => ['mode' => 'external', ...],
 *   ]);
 *
 * @package StoneScriptPHP\Auth
 * @since   5.4.0
 */
class HybridApiTokenJwtHandler implements JwtHandlerInterface, StrictTokenVerifier, FreshRevocationCheck
{
    private RsaJwtHandler $platformHandler;
    private ?LocalSigningIdentity $identity;
    private JwtHandlerInterface $authServiceHandler;
    private ?IdentityRevocationFeed $revocations;

    /**
     * @param string $authServiceUrl Auth service base URL (used for JWKS fetch — container URL in Docker)
     * @param string $authIssuer     Auth service JWT 'iss' claim (public URL — NOT the container URL)
     * @param string $jwksPath       JWKS endpoint path on the auth service (default: /api/auth/jwks)
     * @param LocalSigningIdentity|null $identity this API's own issuer + keys; null = the process identity / environment
     * @param (callable(string): ?string)|null $feedFetcher reads the turned-off identity list, replaced in tests
     */
    public function __construct(
        string $authServiceUrl,
        string $authIssuer,
        string $jwksPath = '/api/auth/jwks',
        ?LocalSigningIdentity $identity = null,
        ?callable $feedFetcher = null
    ) {
        $this->identity = $identity;
        $this->revocations = IdentityRevocationFeed::forJwksUrl(rtrim($authServiceUrl, '/') . $jwksPath, null, $feedFetcher);
        $this->platformHandler = new RsaJwtHandler($identity);

        $validator = new MultiAuthJwtValidator([
            'primary' => [
                'issuer'    => $authIssuer,
                'jwks_url'  => rtrim($authServiceUrl, '/') . $jwksPath,
                'audience'  => null,
                'cache_ttl' => 3600,
            ],
        ]);
        $this->authServiceHandler = new MultiAuthJwtAdapter($validator);
    }

    /** True when this handler checks the auth service's turned-off identity list (so tokens must name their identity). */
    public function checksRevocations(): bool
    {
        return $this->revocations !== null;
    }

    /**
     * The list is read from auth for this call; auth unreachable throws. A handler without a list (a third-party
     * JWKS) never refuses.
     */
    public function refusesFresh(string $jwt): bool
    {
        if ($this->revocations === null) {
            return false;
        }
        $claims = $this->peekPayload($jwt) ?? [];
        // Only `identity_id` names a person in the list; a platform token's `sub` is a per-tenant user id that the list
        // never contains, so a token without `identity_id` would pass unchecked for ever. It is refused instead.
        if (!is_string($claims['identity_id'] ?? null) || $claims['identity_id'] === '') {
            return true;
        }
        return $this->revocations->refusesFresh($claims);
    }

    public function signInTimeOf(string $jwt): ?int
    {
        return IdentityRevocationFeed::signInTime($this->peekPayload($jwt) ?? []);
    }

    /**
     * Verify a JWT — platform API token (RSA) or auth-service auth token (JWKS).
     *
     * Validation order: platform RSA → JWKS fallback.
     * Returns decoded claims (minus standard JWT fields) on success, false on failure.
     *
     * @param string $jwt
     * @return array|false
     */
    public function verifyToken(string $jwt): array|false
    {
        try {
            return $this->verifyTokenStrict($jwt);
        } catch (TokenVerifierUnavailableException $e) {
            log_error('Token verification unavailable: ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    /**
     * {@see verifyToken()}, but throws {@see TokenVerifierUnavailableException} when the key or JWKS needed to decide for
     * THIS token is unavailable (a token of this platform's own issuer needs the local key; any other needs the JWKS),
     * or the auth service's turned-off identity list. A token of a turned-off identity is refused, whoever signed it.
     *
     * @throws TokenVerifierUnavailableException
     */
    public function verifyTokenStrict(string $jwt): array|false
    {
        $claims = $this->verifySignature($jwt);
        // The handlers strip standard claims (iat, sub), so read them from the token, whose signature is proven now.
        if ($claims !== false && $this->revocations !== null && $this->revocations->refuses($this->peekPayload($jwt) ?? [])) {
            log_error('HybridApiTokenJwtHandler: the identity of this token was turned off; token refused.');
            return false;
        }
        return $claims;
    }

    /** @throws TokenVerifierUnavailableException */
    private function verifySignature(string $jwt): array|false
    {
        // Attempt platform RSA validation first (API tokens).
        // RsaJwtHandler::verifyToken() returns false on any failure — never throws.
        $platformIssuer = ($this->identity ?? LocalSigningIdentity::current())->issuer;

        // Route by the (unverified) `iss`: a token that names ANOTHER issuer (an auth-service token) cannot be ours,
        // so trying the local key first is a guaranteed miss that used to be written to the error log on every
        // exchange. The claim only SELECTS the verifier; the verifier still proves the signature and issuer.
        // A miss on one key while another key accepts the token is therefore never logged; a token that fails
        // every key is rejected (false) and logged once by the verifier that owned it.
        $peekedIssuer = $this->peekIssuer($jwt);
        if (!empty($platformIssuer) && $peekedIssuer !== null && $peekedIssuer !== $platformIssuer) {
            return $this->verifyAuthServiceToken($jwt);
        }

        try {
            $claims = $this->platformHandler->verifyTokenStrict($jwt);
        } catch (TokenVerifierUnavailableException $e) {
            // The local key is the problem: that only matters for tokens that claim to be ours; a foreign-issuer
            // token can still be decided by the JWKS below.
            if (!empty($platformIssuer) && $this->peekIssuer($jwt) === $platformIssuer) {
                throw $e;
            }
            $claims = false;
        }
        if ($claims !== false) {
            // This API's own token: it may route by its tenant, unless it names another platform.
            return TenantClaimPolicy::forPlatform($claims);
        }

        // An EXPIRED (or otherwise RSA-rejected) platform API token
        // — the overwhelmingly common case, happening every access-token TTL for
        // every active user — has `iss` = this platform's own JWT_ISSUER. Falling
        // through to the JWKS handler for it can never succeed (the JWKS handler
        // only knows the auth service's issuer) and only produces a misleading
        // "Unknown issuer '<platform>'" log line that masks the real, already-
        // known reason (RsaJwtHandler already logged expired/signature-invalid).
        // Skip the useless network-capable fallback for tokens self-identifying
        // as this platform's own issuer; only genuinely foreign-issuer tokens
        // (auth-service auth tokens) reach the JWKS path below.
        if (!empty($platformIssuer) && $this->peekIssuer($jwt) === $platformIssuer) {
            return false;
        }

        // Fall back to JWKS (auth tokens from the auth service).
        return $this->verifyAuthServiceToken($jwt);
    }

    /**
     * Verify an auth-service token through JWKS. Its tenant claims are removed
     * ({@see TenantClaimPolicy::forForeignIssuer()}): only a token this API signed after its own membership check
     * (token exchange) may choose the tenant database of a request.
     *
     * @throws TokenVerifierUnavailableException
     */
    private function verifyAuthServiceToken(string $jwt): array|false
    {
        $claims = $this->authServiceHandler instanceof StrictTokenVerifier
            ? $this->authServiceHandler->verifyTokenStrict($jwt)
            : $this->authServiceHandler->verifyToken($jwt);
        return is_array($claims) ? TenantClaimPolicy::forForeignIssuer($claims) : $claims;
    }

    /**
     * Read the `iss` claim WITHOUT verifying — used only to short-circuit the
     * JWKS fallback for tokens that already self-identify as this platform's
     * own issuer (see verifyToken() above). The claim is verified for real by
     * whichever handler actually processes the token; peeking it here never
     * grants trust on its own.
     */
    private function peekIssuer(string $jwt): ?string
    {
        $iss = $this->peekPayload($jwt)['iss'] ?? null;
        return (is_string($iss) && $iss !== '') ? $iss : null;
    }

    /** @return array<string, mixed>|null the claims as sent, NOT verified here */
    private function peekPayload(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        try {
            return (array) \Firebase\JWT\JWT::jsonDecode(\Firebase\JWT\JWT::urlsafeB64Decode($parts[1]));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Generate a platform JWT (API token) using the platform's RSA private key.
     *
     * Delegates to RsaJwtHandler — all API-token signing uses the platform key.
     *
     * @param array       $payload      Claims to stamp on the API token.
     * @param int|null    $expirySeconds Expiry in seconds (defaults to JWT_ACCESS_TOKEN_EXPIRY or 900).
     * @param string      $tokenType    'access' or 'refresh' — stamped as the `type` claim.
     * @param string      $purpose      'authentication'|'authorization' — stamped as the `purpose` claim.
     * @return string Signed JWT.
     * @throws \RuntimeException if JWT_ISSUER is unset/empty or private key is missing.
     */
    public function generateToken(
        array $payload,
        ?int $expirySeconds = null,
        string $tokenType = TokenClaims::TYPE_ACCESS,
        string $purpose = TokenClaims::PURPOSE_AUTHENTICATION
    ): string {
        return $this->platformHandler->generateToken($payload, $expirySeconds, $tokenType, $purpose);
    }
}
