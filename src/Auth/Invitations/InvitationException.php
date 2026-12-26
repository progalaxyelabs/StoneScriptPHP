<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Invitations;

/**
 * InvitationException
 *
 * Typed exception raised by {@see InvitationCompletionService}, carrying the
 * error-code taxonomy this design defines for accept-invite
 * failures. The first four codes are the taxonomy inherited from
 * the external auth service's now-removed `accept-invite` handlers (kept
 * byte-for-byte identical so any client-side salvage work
 * needs zero code-mapping changes for those
 * four). `EMAIL_MISMATCH` is new —
 * this failure mode did not exist under auth's old atomic accept.
 *
 * Mirrors {@see \StoneScriptPHP\Auth\TokenExchangeException}'s shape
 * (message + short string error code + toArray()) rather than
 * {@see \StoneScriptPHP\Exceptions\FrameworkException}'s — this sits next to
 * TokenExchangeException conceptually (both are Auth-layer, code-driven
 * exceptions consumed by a route's own catch block, not the framework's
 * central error handler).
 *
 * @package StoneScriptPHP\Auth\Invitations
 */
class InvitationException extends \Exception implements \StoneScriptPHP\Exceptions\PublicMessage
{
    /** No invitation row matches the given token hash. */
    public const NOT_FOUND = 'invite_not_found';

    /** Invitation row exists, `expires_at` is in the past. */
    public const EXPIRED = 'invite_expired';

    /** Invitation row exists, `status` is not `pending` (already accepted or revoked). */
    public const ALREADY_USED = 'invite_already_used';

    /** Authenticated auth token's email does not match the invitation's email. */
    public const EMAIL_MISMATCH = 'invite_email_mismatch';

    /**
     * The Authorization: Bearer auth token failed JWKS/issuer/audience validation.
     *
     * NOTE: the PHP constant name was renamed from INVALID_PASSPORT (Passport ->
     * Auth token terminology), but the string VALUE is deliberately left
     * unchanged — it is a machine-readable error code returned to API clients
     * over the wire (see InvitationCompletionService::complete()), not a
     * framework-internal identifier, so renaming it would be a breaking API
     * contract change out of scope for this rename.
     */
    public const INVALID_AUTH_TOKEN = 'invite_invalid_passport';

    /**
     * SECURITY: the auth token's `platform_code` claim does not admit it for
     * THIS platform — see {@see \StoneScriptPHP\Auth\PlatformCodeGuard}. The
     * token is otherwise validly signed/unexpired (that's INVALID_AUTH_TOKEN's
     * job); this is specifically the shared-issuer cross-platform-token guard.
     */
    public const WRONG_PLATFORM = 'wrong_platform';

    /** The auth service could not be asked about the auth token. Nothing was written; the accept can be retried. */
    public const VERIFIER_UNAVAILABLE = 'token_verifier_unavailable';

    /** The server-to-server create-membership call to auth failed. */
    public const MEMBERSHIP_FAILED = 'invite_membership_failed';

    /** Current tenancy flow: the invitation names a role this platform's privilege seed does not know (or none). Nothing was written. */
    public const INVALID_ROLE = 'invite_invalid_role';

    /** Current tenancy flow: the invitation records no inviter, so the member's role assignment cannot be attributed. Nothing was written. */
    public const MISSING_INVITER = 'invite_missing_inviter';

    /**
     * The member was added, but this API could not sign its own API token (signing key / issuer not configured, or
     * signing failed). The invitation stays pending, so the accept can be retried once signing works. The auth
     * service's identity token is never handed out in its place: it selects no tenant on this API.
     */
    public const API_TOKEN_UNAVAILABLE = 'api_token_unavailable';

    /** Required platform configuration (platform_secret, etc.) is missing. */
    public const CONFIG_ERROR = 'invite_config_error';

    private string $errorCode;
    private int $httpStatusCode;

    public function __construct(
        string $message,
        string $errorCode,
        int $httpStatusCode = 400,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
        $this->errorCode = $errorCode;
        $this->httpStatusCode = $httpStatusCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatusCode(): int
    {
        return $this->httpStatusCode;
    }

    /**
     * Convert to array for JSON API responses — same shape as
     * TokenExchangeException::toArray().
     */
    public function toArray(): array
    {
        return [
            'error'   => $this->errorCode,
            'message' => $this->getMessage(),
        ];
    }
}
