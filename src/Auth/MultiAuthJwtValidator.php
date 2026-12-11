<?php

namespace StoneScriptPHP\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;

/**
 * Multi-Auth JWT Validator
 *
 * Validates JWT tokens from multiple authentication issuers.
 * Each issuer has its own JWKS endpoint and configuration.
 *
 * Use case: Shared platform APIs accepting tokens from:
 * - Customer auth server
 * - Employee/admin auth server
 *
 * Configuration:
 * ```php
 * 'auth_servers' => [
 *     'customer' => [
 *         'issuer' => 'https://auth.example.com',
 *         'jwks_url' => 'https://auth.example.com/auth/jwks',
 *         'audience' => 'my-api',
 *         'cache_ttl' => 3600,
 *     ],
 *     'employee' => [
 *         'issuer' => 'https://admin-auth.example.com',
 *         'jwks_url' => 'https://admin-auth.example.com/auth/jwks',
 *         'audience' => 'my-admin-api',
 *         'cache_ttl' => 3600,
 *     ],
 * ]
 * ```
 *
 * Authorization rules can be applied based on issuer type:
 * - Customer tokens: standard user permissions
 * - Employee tokens: elevated admin/support permissions
 */
class MultiAuthJwtValidator
{
    private array $authServers;
    private array $jwksCache = [];
    private array $jwksCacheTime = [];
    private string $cacheDir;

    /**
     * @param array $authServers Configuration array with issuer details
     * @param string|null $cacheDir Directory for persistent JWKS cache (defaults to system temp dir)
     */
    public function __construct(array $authServers, ?string $cacheDir = null)
    {
        $this->authServers = $authServers;
        $this->cacheDir = $cacheDir ?? sys_get_temp_dir();
    }

    /**
     * Validate JWT token against configured issuers
     *
     * @param string $jwt JWT token to validate
     * @return array|null Decoded claims with 'issuer_type' added, or null if invalid
     */
    public function validateJWT(string $jwt): ?array
    {
        return $this->validate($jwt, false);
    }

    /**
     * Like {@see validateJWT()}, but throws {@see TokenVerifierUnavailableException} when the issuer's JWKS cannot be
     * obtained (instead of reporting it as an invalid token).
     *
     * @throws TokenVerifierUnavailableException
     */
    public function validateJWTStrict(string $jwt): ?array
    {
        return $this->validate($jwt, true);
    }

    private function validate(string $jwt, bool $strict): ?array
    {
        // First decode without verification to get the issuer claim
        try {
            // Manually decode JWT payload to extract issuer (avoids "empty key" error in jwt v6+)
            $parts = explode('.', $jwt);
            if (count($parts) !== 3) {
                log_warning("JWT validation failed: Invalid JWT format");
                return null;
            }

            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[0]));
            $payload = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[1]));
            $kid = $header->kid ?? null;
            $issuer = $payload->iss ?? null;

            if (!$issuer) {
                log_warning("JWT validation failed: Token has no 'iss' claim");
                return null;
            }

            // Find matching auth server by issuer
            $issuerType = $this->findIssuerType($issuer);
            if (!$issuerType) {
                log_warning("JWT validation failed: Unknown issuer '$issuer'");
                return null;
            }

            $serverConfig = $this->authServers[$issuerType];

            // Fetch JWKS for this issuer (kid enables cache-miss detection for key rotation)
            $jwks = $this->getJWKS($issuerType, $serverConfig, $kid);

            // Decode and verify with proper JWKS
            $decoded = JWT::decode($jwt, $jwks);

            // Verify audience if configured
            if (isset($serverConfig['audience'])) {
                $audience = $decoded->aud ?? null;
                if ($audience !== $serverConfig['audience']) {
                    log_warning("JWT validation failed: Invalid audience. Expected '{$serverConfig['audience']}', got '$audience'");
                    return null;
                }
            }

            // Convert to array and add issuer type for authorization rules
            $claims = (array) $decoded;
            $claims['issuer_type'] = $issuerType;

            return $this->applyTenantClaimPolicy($claims, (string) $issuer, $jwt);
        } catch (\Firebase\JWT\ExpiredException $e) {
            log_debug("JWT validation failed: Token expired - " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        } catch (\Firebase\JWT\SignatureInvalidException $e) {
            log_warning("JWT validation failed: Invalid signature - " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        } catch (TokenVerifierUnavailableException $e) {
            log_error("JWT validation could not be completed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            if ($strict) {
                throw $e;
            }
            return null;
        } catch (\Exception $e) {
            log_error("JWT validation failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }

    /**
     * Tenant claims ({@see TenantClaimPolicy}). Rule 1 (platform) always applies. Every issuer here is verified
     * through its JWKS, i.e. through keys this API does not hold, so such a token never selects a tenant on this
     * API (rule 2). The one exception: the token is ALSO verified by this API's own local signing key (an API that
     * publishes its own JWKS and lists itself). Only that proves this API minted it after its own membership
     * check. Matching the issuer STRING is not enough: if JWT_ISSUER were configured equal to the auth service's
     * issuer, every auth-service token would otherwise keep its tenant.
     *
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    private function applyTenantClaimPolicy(array $claims, string $issuer, string $jwt): array
    {
        $claims = TenantClaimPolicy::forPlatform($claims);
        if ($this->isSignedByLocalKey($jwt, $issuer)) {
            return $claims;
        }
        return TenantClaimPolicy::forForeignIssuer($claims);
    }

    /** True only when this API's own signing key verifies the token and the token names this API as its issuer. */
    private function isSignedByLocalKey(string $jwt, string $issuer): bool
    {
        try {
            $local = LocalSigningIdentity::current();
        } catch (\Throwable $e) {
            return false; // No local signing identity: every issuer is foreign.
        }
        $localIssuer = (string) $local->issuer;
        if ($localIssuer === '' || !hash_equals($localIssuer, $issuer)) {
            return false;
        }
        // From here the token names this API as its issuer, so a failure is worth a warning: a misconfigured
        // public key would otherwise quietly run every own token without its tenant.
        try {
            $pem = $local->publicKeyContents();
            if (!is_string($pem) || $pem === '' || @openssl_pkey_get_public($pem) === false) {
                log_warning('Tenant claims stripped: the token names this API as its issuer, but this API\'s public signing key is not readable');
                return false;
            }
            JWT::decode($jwt, new Key($pem, 'RS256'));
            return true;
        } catch (\Throwable $e) {
            log_warning('Tenant claims stripped: the token names this API as its issuer, but this API\'s signing key does not verify it - ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return false;
        }
    }

    /**
     * Find issuer type by matching issuer URL
     *
     * @param string $issuer Issuer claim from JWT
     * @return string|null Issuer type key or null if not found
     */
    private function findIssuerType(string $issuer): ?string
    {
        foreach ($this->authServers as $type => $config) {
            if (isset($config['issuer']) && $config['issuer'] === $issuer) {
                return $type;
            }
        }
        return null;
    }

    /**
     * Fetch JWKS from issuer's endpoint with persistent caching.
     *
     * Cache strategy:
     * 1. In-memory cache (same PHP-FPM worker, within TTL)
     * 2. Persistent cache (APCu if available, file-based fallback)
     * 3. Fresh fetch from auth service
     *
     * Smart refresh: if JWT's kid is NOT in cached JWKS, force-refetch
     * (signals key rotation). On fetch failure, fall back to stale cache.
     *
     * @param string $issuerType Issuer type key
     * @param array $config Server configuration
     * @param string|null $requiredKid JWT kid header — triggers refetch if missing from cache
     * @return array Parsed JWKS keyed by kid
     * @throws \Exception if JWKS cannot be fetched and no cache exists
     */
    private function getJWKS(string $issuerType, array $config, ?string $requiredKid = null): array
    {
        $now = time();
        $cacheTTL = $config['cache_ttl'] ?? 3600;

        // 1. In-memory cache (same PHP-FPM worker, within TTL)
        if (
            isset($this->jwksCache[$issuerType]) &&
            isset($this->jwksCacheTime[$issuerType]) &&
            ($now - $this->jwksCacheTime[$issuerType]) < $cacheTTL
        ) {
            $keys = $this->jwksCache[$issuerType];
            if ($requiredKid === null || isset($keys[$requiredKid])) {
                return $keys;
            }
            // kid-miss: fall through to refetch
        }

        // 2. Persistent cache (APCu or file-based)
        $staleKeys = null;
        $staleAge = null;
        $persistentData = $this->readPersistentCache($issuerType);

        if ($persistentData !== null) {
            try {
                $keys = JWK::parseKeySet($persistentData['jwks']);
                $age = $now - $persistentData['time'];

                if ($age < $cacheTTL && ($requiredKid === null || isset($keys[$requiredKid]))) {
                    // Valid persistent cache hit
                    $this->jwksCache[$issuerType] = $keys;
                    $this->jwksCacheTime[$issuerType] = $persistentData['time'];
                    return $keys;
                }

                // Keep for fallback (stale or kid-miss)
                $staleKeys = $keys;
                $staleAge = $age;
            } catch (\Exception $e) {
                log_error("JWKS persistent cache parse error for '$issuerType': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            }
        }

        // 3. Fetch fresh JWKS from auth service
        $jwksUrl = $config['jwks_url'];
        $response = @file_get_contents($jwksUrl);

        if ($response !== false) {
            $jwksData = json_decode($response, true);

            if ($jwksData && isset($jwksData['keys'])) {
                try {
                    $keys = JWK::parseKeySet($jwksData);

                    // Update both caches
                    $this->jwksCache[$issuerType] = $keys;
                    $this->jwksCacheTime[$issuerType] = $now;
                    $this->writePersistentCache($issuerType, $jwksData);

                    return $keys;
                } catch (\Exception $e) {
                    log_error("JWKS parse error from '$jwksUrl': " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
                }
            } else {
                log_error("Invalid JWKS response from '$jwksUrl' for issuer type '$issuerType'");
            }
        } else {
            log_error("Failed to fetch JWKS from '$jwksUrl' for issuer type '$issuerType'");
        }

        // 4. Graceful degradation: use stale cache if fetch failed — but BOUNDED.
        // Serving a stale key set indefinitely means a rotated/compromised key stays
        // trusted for as long as the auth server is unreachable. `max_stale_ttl`
        // (seconds) caps that window; past it we fail closed rather than trust a key
        // that may have been revoked. Unset ⇒ unbounded (prior behavior preserved).
        if ($staleKeys !== null) {
            $maxStale = $config['max_stale_ttl'] ?? null;
            if ($maxStale !== null && $staleAge !== null && $staleAge > $maxStale) {
                throw new TokenVerifierUnavailableException(
                    "Refusing stale JWKS for '$issuerType': cache age {$staleAge}s exceeds "
                    . "max_stale_ttl {$maxStale}s and the auth service is unreachable (fail-closed)."
                );
            }
            log_error("Using stale JWKS cache for '$issuerType' (fetch failed)");
            $this->jwksCache[$issuerType] = $staleKeys;
            return $staleKeys;
        }

        throw new TokenVerifierUnavailableException("Failed to fetch JWKS from '$jwksUrl' for issuer type '$issuerType' and no cache available");
    }

    /**
     * Read JWKS from persistent cache (APCu or file).
     *
     * @return array{jwks: array, time: int}|null Cached data or null
     */
    private function readPersistentCache(string $issuerType): ?array
    {
        $cacheKey = 'stonescriptphp_jwks_' . md5($issuerType);

        // Try APCu first
        if (function_exists('apcu_fetch')) {
            $data = apcu_fetch($cacheKey, $success);
            if ($success && is_array($data) && isset($data['jwks'], $data['time'])) {
                return $data;
            }
        }

        // File-based fallback
        $filePath = $this->cacheDir . '/' . $cacheKey . '.json';
        if (!is_file($filePath)) {
            return null;
        }

        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            return null;
        }

        $data = json_decode($contents, true);
        if (!is_array($data) || !isset($data['jwks'], $data['time'])) {
            return null;
        }

        return $data;
    }

    /**
     * Write JWKS to persistent cache (APCu and file).
     */
    private function writePersistentCache(string $issuerType, array $jwksData): void
    {
        $cacheKey = 'stonescriptphp_jwks_' . md5($issuerType);
        $data = ['jwks' => $jwksData, 'time' => time()];

        // Write to APCu if available
        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $data, 86400); // 24h max TTL in APCu
        }

        // Write to file (atomic via temp + rename)
        $filePath = $this->cacheDir . '/' . $cacheKey . '.json';
        $tmpPath = $filePath . '.' . getmypid() . '.tmp';

        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($tmpPath, $json, LOCK_EX) !== false) {
            @rename($tmpPath, $filePath);
        }
    }

    /**
     * Get configured auth servers
     *
     * @return array
     */
    public function getAuthServers(): array
    {
        return $this->authServers;
    }

    /**
     * Check if an issuer type is configured
     *
     * @param string $issuerType
     * @return bool
     */
    public function hasIssuerType(string $issuerType): bool
    {
        return isset($this->authServers[$issuerType]);
    }
}
