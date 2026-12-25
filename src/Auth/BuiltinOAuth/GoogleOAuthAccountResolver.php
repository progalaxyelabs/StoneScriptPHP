<?php

namespace StoneScriptPHP\Auth\BuiltinOAuth;

/**
 * App-supplied hook that turns a verified Google identity into the local account, with Login and Register kept apart:
 * the Login screen never creates an account and the Register screen never signs in to one that already exists.
 *
 * Implement this once per app and pass it to GoogleOAuthRoutes::register() as `user_resolver`. It replaces
 * GoogleOAuthUserResolver, whose single resolve() cannot tell the two screens apart.
 *
 * Both methods get the profile read from Google's VERIFIED ID token (never client-supplied data) and return the
 * account in the shape documented on GoogleOAuthUserResolver::resolve(). Throw to abort (the person sees a generic
 * message and no token is minted).
 */
interface GoogleOAuthAccountResolver
{
    /**
     * Login: the existing account, or null when there is none. MUST NOT create one. It may refresh the account it
     * found (photo, verified flag).
     *
     * @param array{sub:string,email:?string,email_verified:bool,name:?string,picture:?string} $profile
     * @return array<string,mixed>|null
     */
    public function find(array $profile): ?array;

    /**
     * Register: the newly created account, or null when one already exists. MUST NOT change an existing account.
     * Decide in one transaction: two taps at the same moment must give one account.
     *
     * @param array{sub:string,email:?string,email_verified:bool,name:?string,picture:?string} $profile
     * @return array<string,mixed>|null
     */
    public function create(array $profile): ?array;
}
