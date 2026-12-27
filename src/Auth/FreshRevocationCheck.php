<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

/**
 * A token verifier that can ask, for one verified token, whether its identity was turned off, reading the list from
 * the auth service for this call (never the copy kept for a few seconds). Every path that mints a new token from an
 * old one (refresh, exchange) uses it before minting.
 *
 * @since 18.0.1
 */
interface FreshRevocationCheck
{
    /**
     * True when the identity of this (already verified) token is turned off, or the token names no identity.
     * False when this verifier keeps no list.
     *
     * @throws TokenVerifierUnavailableException when auth cannot be asked
     */
    public function refusesFresh(string $jwt): bool;

    /** The sign-in time of a verified token: `auth_time`, else `iat`. */
    public function signInTimeOf(string $jwt): ?int;
}
