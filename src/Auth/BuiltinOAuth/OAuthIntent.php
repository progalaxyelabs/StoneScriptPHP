<?php

namespace StoneScriptPHP\Auth\BuiltinOAuth;

/**
 * Which screen the person started from. It travels in the signed OAuth state, so the callback can trust it.
 * Only an explicit "signup" registers; a missing or unknown value is a login, which never creates an account.
 */
final class OAuthIntent
{
    public const SIGNIN = 'signin';
    public const SIGNUP = 'signup';

    public static function from(mixed $value): string
    {
        return $value === self::SIGNUP ? self::SIGNUP : self::SIGNIN;
    }
}
