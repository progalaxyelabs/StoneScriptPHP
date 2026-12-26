<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

/**
 * Exception thrown during token exchange operations.
 *
 * Error codes:
 * - INVALID_FORMAT: JWT has invalid format (not 3 parts)
 * - INVALID_ISSUER: Token issuer doesn't match expected
 * - INVALID_AUDIENCE: Token audience doesn't match expected
 * - INVALID_SIGNATURE: JWT signature verification failed
 * - TOKEN_EXPIRED: JWT has expired
 * - VALIDATION_FAILED: Generic validation failure
 * - ACCOUNT_TURNED_OFF: the auth service turned this identity off after the token was issued
 * - VERIFIER_UNAVAILABLE: the turned-off list cannot be read; not a verdict on the token, try again
 * - CONFIG_ERROR: Missing or invalid configuration
 * - KEY_ERROR: Cannot load private key for signing
 * - SIGNING_ERROR: Failed to sign platform token
 * - JWKS_FETCH_ERROR: Cannot fetch JWKS from endpoint
 * - JWKS_INVALID: JWKS response is invalid
 * - JWKS_PARSE_ERROR: Cannot parse JWKS keys
 */
class TokenExchangeException extends \Exception implements \StoneScriptPHP\Exceptions\PublicMessage
{
    private string $errorCode;

    public function __construct(string $message, string $errorCode, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->errorCode = $errorCode;
    }

    /** The auth service could not be asked (its keys or its turned-off list): no verdict on the token, answer 503. */
    public function isVerifierUnavailable(): bool
    {
        return in_array($this->errorCode, ['VERIFIER_UNAVAILABLE', 'JWKS_FETCH_ERROR', 'JWKS_INVALID', 'JWKS_PARSE_ERROR'], true);
    }

    /**
     * Get the error code for API responses.
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * Convert to array for JSON API responses.
     */
    public function toArray(): array
    {
        return [
            'error' => $this->errorCode,
            'message' => $this->getMessage(),
        ];
    }
}
