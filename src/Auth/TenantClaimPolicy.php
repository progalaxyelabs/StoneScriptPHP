<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

use StoneScriptPHP\Env;

/**
 * TenantClaimPolicy — which verified tokens may carry a tenant into this API (SECURITY).
 *
 * The tenant a request runs in is read from the verified token (`tenant_id`): NoTenantStrategy hands it to
 * GatewayTenantMiddleware, which routes every database call of the request to that tenant's database, and
 * TenantUrlMatchMiddleware compares the URL tenant with it. A valid signature only proves WHO issued the
 * token; it does not prove that THIS API ever checked that the holder belongs to that tenant. Two rules
 * close that gap. Both remove EVERY claim that can select a tenant ({@see self::isTenantClaim()}: every
 * `tenant_*` claim plus the short aliases `tid`, `tuid`, `tdb`, `tslug` that TenantResolver also reads) from
 * the verified claims; the token itself stays valid (identity, email, ...), it just carries no tenant, so the
 * request runs against the platform main database and every tenant-scoped guard refuses it.
 *
 *  1. Platform rule ({@see self::forPlatform()}): a token whose `platform_code` claim names ANOTHER platform
 *     than this server's configured platform code carries no tenant here. A tenant chosen on platform A
 *     means nothing on platform B, even when both trust the same auth service.
 *
 *  2. Issuer rule ({@see self::forForeignIssuer()}): in the API-token model this API signs its own tokens
 *     after its own membership check (token exchange). A token from ANY other issuer (an identity token of
 *     the central auth service, verified through JWKS) therefore never routes this API's database by its
 *     tenant claims; the holder exchanges it for this API's token first. Applied by the verifiers that
 *     know which key accepted the token: {@see HybridApiTokenJwtHandler} (JWKS fallback),
 *     {@see TrustedIssuerVerifier} (jwks entries) and {@see MultiAuthJwtValidator} (every token that this
 *     API's own signing key does not verify; an equal issuer string alone is not enough).
 *
 * A platform with no configured platform code skips rule 1 (it cannot judge; boot already refuses an
 * external-auth platform without one). A token with no `platform_code` claim also keeps its tenant under
 * rule 1 (fail open): tokens minted before the claim existed, or by a local signer that never stamps it,
 * must keep working; rule 2 still applies to them. A `platform_code` claim that is present but not a
 * non-empty string cannot name this platform and is treated as a mismatch.
 *
 * Every verifier the framework ships applies these rules. A custom verifier (a JwtHandlerInterface of your
 * own) must call {@see self::forPlatform()} on the claims of tokens it signs itself and
 * {@see self::forForeignIssuer()} on the claims of tokens accepted through another issuer's keys; the
 * generic middlewares (JwtAuthMiddleware, ValidateJwtMiddleware, AccessTokenMiddleware) apply rule 1 again
 * on whatever a verifier returns.
 *
 * Logging: a rule-1 strip (`platform_mismatch`) is a warning (a token of another platform reached this API);
 * a rule-2 strip (`foreign_issuer`) is debug only, because it is the normal case for every identity token of
 * the auth service.
 */
final class TenantClaimPolicy
{
    /** Prefix of claims that select or describe a tenant: every `tenant_*` claim is removed by a strip. */
    public const TENANT_CLAIM_PREFIX = 'tenant_';

    /** Short aliases of the tenant claims (read by TenantResolver / Tenant::fromJWT). */
    public const TENANT_CLAIM_ALIASES = ['tid', 'tuid', 'tdb', 'tslug'];

    /**
     * The named tenant claims TenantResolver and Tenant::fromJWT read. A strip removes these and, through the
     * prefix rule, any other `tenant_*` claim ({@see self::isTenantClaim()}).
     */
    public const TENANT_CLAIMS = ['tenant_id', 'tenant_uuid', 'tenant_slug', 'tenant_db', 'tid', 'tuid', 'tdb', 'tslug'];

    public const REASON_PLATFORM_MISMATCH = 'platform_mismatch';
    public const REASON_FOREIGN_ISSUER = 'foreign_issuer';

    private static ?string $platformCode = null;

    /** @var list<string> platform codes that wired verifiers accept besides this server's own code */
    private static array $acceptedCodes = [];

    /** @var (\Closure(string, string): void)|null */
    private static ?\Closure $logSink = null;

    private function __construct()
    {
    }

    /** Set this server's platform code (Application::run does this at boot). Null = read PLATFORM_CODE from Env. */
    public static function configure(?string $platformCode): void
    {
        self::$platformCode = $platformCode === null ? null : self::normalizePlatformCode($platformCode);
    }

    /**
     * Record platform codes a wired verifier accepts besides this server's own code (a TrustedIssuerVerifier
     * issuer entry's `platform_codes`). {@see self::namesAnotherPlatform()} admits them, so a generic middleware
     * running in front of that verifier never refuses a code the verifier was told to accept.
     *
     * @param list<string> $codes
     */
    public static function acceptPlatformCodes(array $codes): void
    {
        foreach ($codes as $code) {
            $code = self::normalizePlatformCode($code);
            if ($code !== '' && !in_array($code, self::$acceptedCodes, true)) {
                self::$acceptedCodes[] = $code;
            }
        }
    }

    /** @internal Tests only: forget the codes recorded by {@see self::acceptPlatformCodes()}. */
    public static function resetAcceptedPlatformCodes(): void
    {
        self::$acceptedCodes = [];
    }

    /** True when the claim name can select a tenant (every `tenant_*` claim and the short aliases). */
    public static function isTenantClaim(string|int $claim): bool
    {
        $claim = (string) $claim;
        return str_starts_with($claim, self::TENANT_CLAIM_PREFIX) || in_array($claim, self::TENANT_CLAIM_ALIASES, true);
    }

    /**
     * The one normal form of a configured platform code (surrounding whitespace removed; a non-string is '').
     * Every place that reads the code from configuration (minting, checking, provisioning) uses it, so a token
     * is minted with exactly the string it is later compared with.
     */
    public static function normalizePlatformCode(mixed $code): string
    {
        return is_string($code) ? trim($code) : '';
    }

    /**
     * This server's platform code from configuration: `auth.platform.code` wins over the `PLATFORM_CODE`
     * environment variable. Normalised ({@see self::normalizePlatformCode()}); with $warn a value that had
     * surrounding whitespace is logged as a warning (fix the configuration; the trimmed value is used).
     *
     * @param array<string, mixed> $authConfig the `auth` section of the application config
     */
    public static function resolvePlatformCode(array $authConfig, ?object $env, bool $warn = false): string
    {
        $raw = $authConfig['platform']['code'] ?? ($env->PLATFORM_CODE ?? '');
        $code = self::normalizePlatformCode($raw);
        if ($warn && is_string($raw) && $raw !== $code) {
            self::log('warning', "TenantClaimPolicy: the configured platform code has surrounding whitespace; using '{$code}'. "
                . 'Remove the whitespace from auth.platform.code / PLATFORM_CODE.');
        }
        return $code;
    }

    /** This server's platform code ('' when none is configured). */
    public static function platformCode(): string
    {
        if (self::$platformCode !== null) {
            return self::$platformCode;
        }
        try {
            return self::normalizePlatformCode(Env::get_instance()->PLATFORM_CODE ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Rule 1. Returns the claims without tenant claims when the token names another platform.
     * No configured code, or no (null / empty string) claim: the claims are returned unchanged (fail open, see
     * the class doc). A claim that is not a string never matches.
     *
     * @param array<string, mixed> $claims verified claims
     * @return array<string, mixed>
     */
    public static function forPlatform(array $claims): array
    {
        $configured = self::platformCode();
        $claimed = $claims['platform_code'] ?? null;
        if ($configured === '' || $claimed === null || $claimed === '') {
            return $claims;
        }
        if (is_string($claimed) && hash_equals($configured, $claimed)) {
            return $claims;
        }
        return self::strip($claims, self::REASON_PLATFORM_MISMATCH);
    }

    /**
     * True when the token NAMES another platform than this server's configured one (configured code set, claim
     * present, not equal; a non-string claim never matches). Middlewares refuse such a token with 401.
     *
     * @param array<string, mixed> $claims verified claims
     */
    public static function namesAnotherPlatform(array $claims): bool
    {
        $claimed = $claims['platform_code'] ?? null;
        if ($claimed === null || $claimed === '') {
            return false;
        }
        if (!is_string($claimed)) {
            return true;
        }
        $own = self::platformCode();
        if ($own !== '' && hash_equals($own, $claimed)) {
            return false;
        }
        foreach (self::$acceptedCodes as $code) {
            if (hash_equals($code, $claimed)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Rule 2. Returns the claims without tenant claims: the token was accepted by another issuer's key.
     *
     * @param array<string, mixed> $claims verified claims
     * @return array<string, mixed>
     */
    public static function forForeignIssuer(array $claims): array
    {
        return self::strip($claims, self::REASON_FOREIGN_ISSUER);
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    private static function strip(array $claims, string $reason): array
    {
        $had = false;
        foreach (array_keys($claims) as $k) {
            if (!self::isTenantClaim($k)) {
                continue;
            }
            if ($claims[$k] !== null && $claims[$k] !== '') {
                $had = true;
            }
            unset($claims[$k]);
        }
        if (!$had) {
            return $claims;
        }
        $message = "TenantClaimPolicy: tenant claims ignored ({$reason}); the token carries no tenant on this API.";
        self::log($reason === self::REASON_PLATFORM_MISMATCH ? 'warning' : 'debug', $message);
        return $claims;
    }

    /**
     * @internal Tests only: receive (level, message) instead of the framework logger. Null restores the logger.
     */
    public static function setLogSink(?\Closure $sink): void
    {
        self::$logSink = $sink;
    }

    private static function log(string $level, string $message): void
    {
        if (self::$logSink !== null) {
            (self::$logSink)($level, $message);
            return;
        }
        $fn = $level === 'warning' ? 'log_warning' : 'log_debug';
        if (function_exists($fn)) {
            $fn($message);
        }
    }
}
