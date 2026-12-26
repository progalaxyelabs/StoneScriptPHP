<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Support;

/**
 * Tests that wire a central-auth issuer without a network: put a fresh, EMPTY revocation list in the file copy the
 * feed reads (the same file {@see \StoneScriptPHP\Auth\IdentityRevocationFeed} writes), so no identity is turned off.
 */
final class RevocationFixture
{
    public static function seedEmpty(string $authServiceUrl): void
    {
        $url = rtrim($authServiceUrl, '/') . '/api/auth/revocations';
        file_put_contents(
            \StoneScriptPHP\Support\PrivateDir::forAuthCache() . '/identity-revocations-' . md5($url) . '.json',
            json_encode(['at' => time(), 'list' => new \stdClass()])
        );
    }
}
