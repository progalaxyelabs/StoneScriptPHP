<?php

namespace StoneScriptPHP\Auth\BuiltinOAuth;

/**
 * The screen does not match what the person has here: Login without an account, or Register with one. Nothing was
 * created and no token may be issued. This is a question for the person, not a failure: the client asks it and
 * "Yes" only opens the other screen.
 */
final class AccountQuestion extends \RuntimeException
{
    public const NO_ACCOUNT_HERE = 'no_account_here';
    public const ACCOUNT_EXISTS_HERE = 'account_exists_here';

    private function __construct(public readonly string $error, string $question)
    {
        parent::__construct($question);
    }

    public static function noAccountHere(): self
    {
        return new self(self::NO_ACCOUNT_HERE, "You don't have an account here. Are you trying to register?");
    }

    public static function accountExistsHere(): self
    {
        return new self(self::ACCOUNT_EXISTS_HERE, 'You already have an account here. Are you trying to log in?');
    }

    /**
     * Ask the app's resolver what `$intent` allows. The one place that holds the rule, also for an app that runs its
     * own callback (another provider, a redirect flow).
     *
     * @param array<string,mixed> $profile verified provider profile
     * @return array<string,mixed> the account
     * @throws self when the screen does not match
     */
    public static function resolve(GoogleOAuthAccountResolver $resolver, string $intent, array $profile): array
    {
        if (OAuthIntent::from($intent) === OAuthIntent::SIGNUP) {
            return $resolver->create($profile) ?? throw self::accountExistsHere();
        }

        return $resolver->find($profile) ?? throw self::noAccountHere();
    }

    /**
     * What the client needs besides the message: the code and, for "Are you trying to register?", the e-mail and name
     * the person just proved, so the Register screen can show them.
     *
     * @param array<string,mixed> $profile verified provider profile
     * @return array<string,mixed>
     */
    public function payload(array $profile): array
    {
        $out = ['error' => $this->error];
        if ($this->error === self::NO_ACCOUNT_HERE) {
            $out['verified_profile'] = [
                'email' => $profile['email'] ?? null,
                'display_name' => $profile['name'] ?? null,
            ];
        }

        return $out;
    }
}
