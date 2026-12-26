<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * TrustedIssuerVerifier — mandatory, issuer-selects-the-key JWT verification.
 *
 * ## Why this exists
 *
 * The single-key `RsaJwtHandler::verifyToken()` performs an `iss` **equality**
 * check (and skips it entirely when `JWT_ISSUER` is empty). It has NO notion of
 * *which* issuer is allowed to mint *which* class of token, and it verifies every
 * token its one public key signed. The `MultiAuthJwtValidator` DOES select a key
 * by `iss` — but only on the JWKS (federated-identity) path.
 *
 * This verifier unifies both into a single **trusted-issuer → key** map so that:
 *
 *   1. `iss` verification is MANDATORY — a token with no `iss`, or an `iss` not in
 *      the trusted set, is rejected outright (no "skip when unset" escape hatch).
 *   2. `iss` SELECTS the verification key. A token claiming `iss=X` is verified
 *      with X's key ONLY. Presenting an `iss=X` token that was actually signed by
 *      Y's key fails the signature check — closing the issuer-substitution hole.
 *
 * ## Configuration
 *
 * Keyed by the exact issuer string. Each entry declares how that issuer's tokens
 * are verified — a local RSA public key, or a federated JWKS endpoint:
 *
 * ```php
 * $verifier = new TrustedIssuerVerifier([
 *     // Builtin/standalone platform: identity AND API token share one local key + iss.
 *     'https://api.exampleapp.in' => [
 *         'kind'       => 'local',
 *         'public_key' => file_get_contents('/keys/jwt-public.pem'),
 *         // or 'public_key_path' => '/keys/jwt-public.pem',
 *         'audience'   => null,          // optional strict audience check
 *     ],
 *     // Federated identity provider: auth tokens verified via JWKS (different key!).
 *     'https://auth.example.com' => [
 *         'kind'      => 'jwks',
 *         'jwks_url'  => 'https://auth.example.com/auth/jwks',
 *         'audience'  => 'my-api',
 *         'cache_ttl' => 3600,
 *         // platform_code claims this API accepts from this issuer (default: this API's PLATFORM_CODE).
 *         'platform_codes' => ['my-platform', 'my-platform-crm'],
 *         // Alternatively, for pinned/offline keys:
 *         // 'jwks_keys' => Firebase\JWT\JWK::parseKeySet($jwksArray),
 *     ],
 * ]);
 * ```
 *
 * This is the typed evolution of `MultiAuthJwtValidator.auth_servers[]`: that
 * structure expresses "acceptable JWKS issuers"; this one adds the local-key
 * issuers and makes the whole set the single source of "which issuer, which key".
 *
 * @package StoneScriptPHP\Auth
 * @since   6.2.0
 */
class TrustedIssuerVerifier
{
    private const DEFAULT_ALGORITHM = 'RS256';

    /** @var array<string, array<string, mixed>> issuer => entry */
    private array $issuers;

    private ?MultiAuthJwtValidator $jwksValidator = null;

    /** Why the last verify call returned null because of the platform binding ('' otherwise). */
    private string $lastRejection = '';

    public const REJECT_PLATFORM = 'platform_mismatch';
    public const REJECT_REVOKED = 'identity_revoked';

    /** @var array<string, IdentityRevocationFeed> turned-off identities, one feed per list URL; empty when no jwks issuer has one */
    private array $revocations = [];

    /**
     * @param array<string, array<string, mixed>> $issuers issuer => verification config
     * @param string|null $jwksCacheDir Cache dir passed through to the JWKS validator
     */
    public function __construct(array $issuers, private readonly ?string $jwksCacheDir = null, ?callable $feedFetcher = null)
    {
        if (empty($issuers)) {
            throw new \InvalidArgumentException(
                'TrustedIssuerVerifier requires at least one trusted issuer. An empty '
                . 'trusted-issuer set would reject every token — configure the platform\'s '
                . 'own issuer (and any federated identity issuers) explicitly.'
            );
        }

        foreach ($issuers as $issuer => $entry) {
            if (!is_string($issuer) || $issuer === '') {
                throw new \InvalidArgumentException('Trusted-issuer keys must be non-empty issuer strings.');
            }
            $codes = $entry['platform_codes'] ?? null;
            if ($codes !== null && (!is_array($codes) || $codes === []
                || array_filter($codes, fn($c) => !is_string($c) || trim($c) === '') !== [])) {
                throw new \InvalidArgumentException(
                    "Trusted issuer '$issuer': 'platform_codes' must be a non-empty list of non-empty platform code strings."
                );
            }
            $kind = $entry['kind'] ?? null;
            if (!in_array($kind, ['local', 'jwks'], true)) {
                throw new \InvalidArgumentException(
                    "Trusted issuer '$issuer' must declare 'kind' => 'local' or 'jwks', got "
                    . var_export($kind, true) . '.'
                );
            }
        }

        foreach ($issuers as $entry) {
            TenantClaimPolicy::acceptPlatformCodes($entry['platform_codes'] ?? []);
        }
        $this->issuers = $issuers;
        $this->revocations = $this->buildRevocationFeeds($issuers, $feedFetcher);
    }

    /**
     * Central auth publishes its turned-off identities next to its JWKS (`/api/auth/jwks` -> `/api/auth/revocations`).
     * A jwks issuer whose `jwks_url` ends in `/api/auth/jwks`, or that names `revocations_url`, gets the feed; every
     * token this verifier accepts (that issuer's and this API's local ones) is then checked against every such list.
     * A jwks issuer with neither (a third-party IdP) has no such list.
     *
     * @param array<string, array<string, mixed>> $issuers
     * @return array<string, IdentityRevocationFeed>
     */
    private function buildRevocationFeeds(array $issuers, ?callable $fetcher): array
    {
        $feeds = [];
        foreach ($issuers as $entry) {
            if (($entry['kind'] ?? null) !== 'jwks') {
                continue;
            }
            $url = (string) ($entry['revocations_url'] ?? '');
            $jwks = (string) ($entry['jwks_url'] ?? '');
            $feeds[$url !== '' ? $url : $jwks] ??= $url !== ''
                ? new IdentityRevocationFeed($url, $this->jwksCacheDir, fetcher: $fetcher)
                : IdentityRevocationFeed::forJwksUrl($jwks, $this->jwksCacheDir, $fetcher);
        }
        return array_filter($feeds);
    }

    /** @param array<string, mixed> $claims */
    private function identityRevoked(array $claims): bool
    {
        foreach ($this->revocations as $feed) {
            if ($feed->refuses($claims)) {
                log_error('TrustedIssuerVerifier: the identity of this token was turned off; token refused.');
                return true;
            }
        }
        return false;
    }

    /**
     * Verify a token: mandatory `iss`, key selected by `iss`, signature + exp.
     *
     * Does NOT check `type`/`purpose` — those are strict-equality assertions owned
     * by the access/refresh middleware (they read `route.access` + the token's type).
     * This method's sole job is the mode/federation-dependent iss→key verification.
     *
     * @param string $token Raw JWT
     * @return array<string, mixed>|null Decoded claims (incl. iss) on success, null on any failure
     */
    public function verify(string $token): ?array
    {
        try {
            return $this->verifyStrict($token);
        } catch (TokenVerifierUnavailableException $e) {
            log_error('TrustedIssuerVerifier: cannot verify - ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }

    /**
     * {@see verify()}, but a key that cannot be read or a JWKS that cannot be fetched throws
     * {@see TokenVerifierUnavailableException} instead of looking like a rejected token. Genuine rejections (untrusted
     * issuer, bad signature, expired, malformed) still return null.
     *
     * @return array<string, mixed>|null
     * @throws TokenVerifierUnavailableException
     */
    public function verifyStrict(string $token): ?array
    {
        $this->lastRejection = '';
        $issuer = $this->peekIssuer($token);
        if ($issuer === null) {
            log_error('TrustedIssuerVerifier: token has no readable iss claim — rejected.');
            return null;
        }

        $entry = $this->issuers[$issuer] ?? null;
        if ($entry === null) {
            // Mandatory: an untrusted issuer is a hard reject — never fall back to
            // "verify anyway with whatever key we have".
            log_error("TrustedIssuerVerifier: untrusted issuer '$issuer' — rejected.");
            return null;
        }

        try {
            if ($entry['kind'] === 'local') {
                $claims = $this->verifyLocal($token, $entry);
            } else {
                $claims = $this->verifyJwks($token, $issuer, $entry);
            }
        } catch (TokenVerifierUnavailableException $e) {
            throw $e;
        } catch (\Firebase\JWT\ExpiredException $e) {
            log_error('TrustedIssuerVerifier: token expired — ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        } catch (\Firebase\JWT\SignatureInvalidException $e) {
            // This is the issuer-substitution rejection: iss selected a key the
            // token was NOT signed with.
            log_error("TrustedIssuerVerifier: signature invalid for iss '$issuer' — rejected.");
            return null;
        } catch (\Throwable $e) {
            log_error('TrustedIssuerVerifier: verification failed — ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }

        if ($claims === null) {
            return null;
        }

        // Defence in depth: the decoded iss MUST equal the issuer whose key we used.
        if (($claims['iss'] ?? null) !== $issuer) {
            log_error('TrustedIssuerVerifier: decoded iss does not match key-selecting iss — rejected.');
            return null;
        }

        // Optional strict audience check.
        $expectedAud = $entry['audience'] ?? null;
        if ($expectedAud !== null) {
            $aud = $claims['aud'] ?? null;
            $ok = is_array($aud) ? in_array($expectedAud, $aud, true) : $aud === $expectedAud;
            if (!$ok) {
                log_error("TrustedIssuerVerifier: audience mismatch for iss '$issuer' — rejected.");
                return null;
            }
        }

        // Platform binding (SECURITY): the token must have been minted for THIS platform.
        if (!$this->platformAdmitted($claims, $entry, $issuer)) {
            $this->lastRejection = self::REJECT_PLATFORM;
            return null;
        }

        // Turned-off identity (SECURITY): a token issued before the identity was turned off is dead, even if unexpired.
        // An unreadable list throws TokenVerifierUnavailableException (never "nobody is revoked").
        if ($this->identityRevoked($claims)) {
            $this->lastRejection = self::REJECT_REVOKED;
            return null;
        }

        // Tenant claims (see TenantClaimPolicy): a token accepted through another issuer's JWKS never selects this
        // API's tenant database; a token of the local issuer does, unless it names another platform.
        return $entry['kind'] === 'local'
            ? TenantClaimPolicy::forPlatform($claims)
            : TenantClaimPolicy::forForeignIssuer($claims);
    }

    /** REJECT_PLATFORM when the last verify call refused a token minted for another platform, else ''. */
    public function lastRejection(): string
    {
        return $this->lastRejection;
    }

    /**
     * The platform codes this API accepts in a token's `platform_code` claim for an issuer: the entry's explicit
     * `platform_codes`, else this server's own PLATFORM_CODE. Empty = this API cannot say which platform it is.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function allowedPlatformCodes(array $entry): array
    {
        if (!empty($entry['platform_codes'])) {
            return array_values(array_map(
                fn($c) => TenantClaimPolicy::normalizePlatformCode($c),
                $entry['platform_codes']
            ));
        }
        $own = TenantClaimPolicy::platformCode();
        return $own === '' ? [] : [$own];
    }

    /**
     * Platform binding. Central auth signs tokens for EVERY platform with one key, so signature + iss prove nothing
     * about which platform a token is for. It always stamps `platform_code`; this API accepts only its own code(s)
     * (entry `platform_codes`, default PLATFORM_CODE).
     *  - jwks issuer (a token this API did not sign): the claim must be present and allowed; an API with no code to
     *    compare against accepts nothing from it (fail closed, like PlatformCodeGuard).
     *  - local issuer (signed with this API's own key): a missing claim is fine (a standalone signer may not stamp
     *    one); any claim that IS present must be allowed, so with no platform code configured it is refused.
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $entry
     */
    private function platformAdmitted(array $claims, array $entry, string $issuer): bool
    {
        $allowed = $this->allowedPlatformCodes($entry);
        $claim = $claims['platform_code'] ?? null;
        $has = $claim !== null && $claim !== '';

        if ($entry['kind'] === 'local' && !$has) {
            return true;
        }
        if ($has && is_string($claim)) {
            foreach ($allowed as $code) {
                if ($code !== '' && hash_equals($code, $claim)) {
                    return true;
                }
            }
        }
        $shown = is_string($claim) ? substr($claim, 0, 64) : ($has ? 'non-string' : 'none');
        log_error("TrustedIssuerVerifier: token for platform_code={$shown} refused by iss '$issuer' (this API accepts: "
            . ($allowed === [] ? 'none configured' : implode(',', $allowed)) . ').');
        return false;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function verifyLocal(string $token, array $entry): array
    {
        $publicKey = $entry['public_key'] ?? null;
        if ($publicKey === null && !empty($entry['public_key_path'])) {
            $publicKey = @file_get_contents($entry['public_key_path']);
            if ($publicKey === false) {
                throw new TokenVerifierUnavailableException("Cannot read public key: {$entry['public_key_path']}");
            }
        }
        if (empty($publicKey)) {
            throw new TokenVerifierUnavailableException("Local issuer entry needs 'public_key' or 'public_key_path'.");
        }
        if (openssl_pkey_get_public($publicKey) === false) {
            throw new TokenVerifierUnavailableException('The configured public key for a local issuer is not a valid public key.');
        }

        $algorithm = $entry['algorithm'] ?? self::DEFAULT_ALGORITHM;
        $decoded = JWT::decode($token, new Key($publicKey, $algorithm));
        return (array) $decoded;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>|null
     */
    private function verifyJwks(string $token, string $issuer, array $entry): ?array
    {
        // Offline / pinned-key path: keys supplied directly.
        if (!empty($entry['jwks_keys'])) {
            $decoded = JWT::decode($token, $entry['jwks_keys']);
            return (array) $decoded;
        }

        // Prod path: delegate to MultiAuthJwtValidator (iss→jwks_url fetch + cache).
        // It already selects the key by iss and rejects unknown issuers.
        $validator = $this->jwksValidator ??= $this->buildJwksValidator();
        $claims = $validator->validateJWTStrict($token);
        if ($claims === null) {
            return null;
        }
        // MultiAuthJwtValidator adds a synthetic 'issuer_type' — drop it; callers key on iss.
        unset($claims['issuer_type']);
        return $claims;
    }

    private function buildJwksValidator(): MultiAuthJwtValidator
    {
        $authServers = [];
        foreach ($this->issuers as $issuer => $entry) {
            if (($entry['kind'] ?? null) !== 'jwks' || empty($entry['jwks_url'])) {
                continue;
            }
            $authServers[$issuer] = array_filter([
                'issuer'        => $issuer,
                'jwks_url'      => $entry['jwks_url'],
                'audience'      => $entry['audience'] ?? null,
                'cache_ttl'     => $entry['cache_ttl'] ?? null,
                'max_stale_ttl' => $entry['max_stale_ttl'] ?? null,
            ], fn($v) => $v !== null);
        }
        return new MultiAuthJwtValidator($authServers, $this->jwksCacheDir);
    }

    /**
     * Read the `iss` claim WITHOUT verifying — used only to select the key. The
     * selected key then verifies the signature, so a forged iss cannot help an
     * attacker: it just routes the token to a key it was not signed with.
     */
    private function peekIssuer(string $token): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        try {
            $payload = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[1]));
        } catch (\Throwable $e) {
            return null;
        }
        $iss = $payload->iss ?? null;
        return (is_string($iss) && $iss !== '') ? $iss : null;
    }

    /**
     * @return array<string> The configured trusted issuers.
     */
    public function trustedIssuers(): array
    {
        return array_keys($this->issuers);
    }
}
