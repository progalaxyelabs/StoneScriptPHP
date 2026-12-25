<?php

namespace StoneScriptPHP\Auth\BuiltinOAuth;

use StoneScriptPHP\Routing\Router;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\Auth\RsaJwtHandler;
use StoneScriptPHP\Auth\RefreshTokens\RefreshTokenIssuer;

/**
 * Builtin (standalone, no central auth service) Google OAuth popup flow.
 *
 * Registers:
 *   GET {prefix}/oauth/google           - redirects to Google's consent screen
 *   GET {prefix}/oauth/google/callback  - completes the exchange, renders the
 *                                         postMessage-bridge HTML page
 *
 * This is the exact contract ngx-stonescriptphp-client's
 * StoneScriptPHPAuth.loginWithProvider('google') already calls out of the
 * box (`GET {accountsUrl}/oauth/google?...` opened as a popup) — once this
 * is registered, a consuming app needs NO custom AuthPlugin for Google
 * sign-in; the library's stock plugin works as-is.
 *
 * Usage (in your Application::run() config, AUTH_MODE=builtin):
 *   GoogleOAuthRoutes::register($router, [
 *       'client_id'     => $env->GOOGLE_CLIENT_ID,
 *       'client_secret' => $env->GOOGLE_CLIENT_SECRET,
 *       'redirect_uri'  => $env->GOOGLE_REDIRECT_URI,
 *       'user_resolver' => new MyAccountResolver(), // GoogleOAuthAccountResolver: find() = Login, create() = Register
 *   ]);
 *
 * Note: `prefix` intentionally defaults to '' (routes at the domain root,
 * NOT under /auth) — the frontend library calls `{apiHost}/oauth/google`
 * directly, not `{apiHost}/auth/oauth/google`. Override only if you also
 * change the frontend's configured accountsUrl accordingly.
 */
class GoogleOAuthRoutes
{
    public static function register(Router $router, array $options): void
    {
        $clientId = $options['client_id'] ?? null;
        $clientSecret = $options['client_secret'] ?? null;
        $redirectUri = $options['redirect_uri'] ?? null;
        $userResolver = $options['user_resolver'] ?? null;
        $jwtHandler = $options['jwt_handler'] ?? new RsaJwtHandler();
        $prefix = rtrim($options['prefix'] ?? '', '/');
        // Persisting issuer: explicit option, else the one Application::run() built from
        // auth.refresh_tokens / REFRESH_TOKEN_STORE (null = tokens minted but not persisted, as before).
        // Origins allowed to receive the popup's postMessage (never '*'); null = Env ALLOWED_ORIGINS.
        $allowedOrigins = $options['allowed_origins'] ?? null;
        if ($allowedOrigins !== null && !is_array($allowedOrigins)) {
            throw new \InvalidArgumentException('allowed_origins must be an array of origins');
        }
        $issuer = $options['refresh_token_issuer'] ?? RefreshTokenIssuer::configured();
        if ($issuer !== null && !($issuer instanceof RefreshTokenIssuer)) {
            throw new \InvalidArgumentException('refresh_token_issuer must be a RefreshTokenIssuer');
        }

        if (empty($clientId) || empty($clientSecret) || empty($redirectUri)) {
            throw new \InvalidArgumentException(
                'GoogleOAuthRoutes::register requires client_id, client_secret, and redirect_uri'
            );
        }

        if ($userResolver instanceof GoogleOAuthUserResolver) {
            \StoneScriptPHP\Support\DeprecationNotice::emit(
                'oauth:resolver-without-intent',
                'StoneScriptPHP: the OAuth user_resolver implements GoogleOAuthUserResolver, which cannot tell Login from '
                . 'Register: a login may create an account nobody asked for. This is DEPRECATED: implement '
                . 'GoogleOAuthAccountResolver (find() and create()). The old interface is removed in the next major version.'
            );
        } elseif (!($userResolver instanceof GoogleOAuthAccountResolver)) {
            throw new \InvalidArgumentException(
                'GoogleOAuthRoutes::register requires a user_resolver implementing GoogleOAuthAccountResolver'
            );
        }

        if (!($jwtHandler instanceof JwtHandlerInterface)) {
            throw new \InvalidArgumentException('jwt_handler must implement JwtHandlerInterface');
        }

        // Loud at boot: with no allowed origin, sign-in only works when the sign-in page is on the API's own origin.
        $originReport = OpenerOrigins::report($allowedOrigins);
        if (!$originReport['ok']) {
            log_error('GoogleOAuthRoutes: ' . $originReport['message'] . ' Verify with `php stone auth:check-origins`.');
        }

        $initiatePath = "$prefix/oauth/google";
        $callbackPath = "$prefix/oauth/google/callback";

        // Both public — no JWT exists yet when a user is trying to sign in.
        $router->get(
            $initiatePath,
            new GoogleOAuthInitiateRoute($clientId, $clientSecret, $redirectUri, $jwtHandler, $allowedOrigins),
            [],
            true,
            head: 'probe'
        );
        $router->get(
            $callbackPath,
            new GoogleOAuthCallbackRoute($clientId, $clientSecret, $redirectUri, $jwtHandler, $userResolver, $issuer, $allowedOrigins),
            [],
            true,
            head: 'probe'
        );

        log_info("GoogleOAuthRoutes: Registered GET $initiatePath and GET $callbackPath");
    }
}
