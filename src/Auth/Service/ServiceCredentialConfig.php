<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Service;

use StoneScriptPHP\Env;

/**
 * Chooses how this service is known to the auth service: its own key (SERVICE_CLIENT_ID + SERVICE_KEY_FILE) or the
 * legacy shared secret. Both configured is a boot error (no silent preference); a half-configured key is a boot error.
 * When the key is configured the legacy secret is never read.
 *
 * @since 19.0.0
 */
final class ServiceCredentialConfig
{
    private function __construct()
    {
    }

    /** True when any SERVICE_* variable is set: the platform has moved to its own credential. */
    public static function configured(Env $env): bool
    {
        return ($env->SERVICE_CLIENT_ID ?? '') !== '' || ($env->SERVICE_KEY_FILE ?? '') !== '';
    }

    /**
     * @return ServiceCredential|null null when the platform still uses the legacy secret
     * @throws ServiceCredentialException on any inconsistent or unusable configuration
     */
    public static function fromEnv(Env $env, string $authBaseUrl, string $scope = '', ?callable $transport = null): ?ServiceCredential
    {
        if (!self::configured($env)) {
            return null;
        }
        $legacy = ($env->PLATFORM_CLIENT_SECRET ?? '') !== '' || ($env->EXTERNAL_AUTH_CLIENT_SECRET ?? '') !== '';
        if ($legacy) {
            throw new ServiceCredentialException('both SERVICE_CLIENT_ID/SERVICE_KEY_FILE and a shared platform secret are set: remove the secret');
        }
        $credential = new ServiceCredential(
            $authBaseUrl,
            (string) $env->SERVICE_CLIENT_ID,
            (string) $env->SERVICE_KEY_FILE,
            (string) $env->SERVICE_KEY_ID,
            $env->AUTH_ISSUER,
            'auth',
            $scope,
            $transport
        );
        $credential->assertUsable();
        return $credential;
    }
}
