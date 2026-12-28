<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Service;

/**
 * A service's own identity towards the auth service: a short-lived token obtained by signing a one-shot client
 * assertion (RFC 7523, RS256, 30 s, unique jti) with the service's own private key, instead of sending a shared
 * secret on every call.
 *
 * The token is kept until shortly before it expires and is never written to a log or an exception message. After a 401
 * the caller drops it with {@see invalidate()} and asks once more. The key file is checked when the credential is
 * built ({@see self::assertUsable()}): present, readable, a real private key, and not readable by group or others.
 *
 * Configuration: SERVICE_CLIENT_ID, SERVICE_KEY_FILE, SERVICE_KEY_ID (the key's kid), and the issuer the auth service
 * stamps (AUTH_ISSUER) which is the assertion audience. When SERVICE_CLIENT_ID is set the legacy platform secret is
 * not read and not sent; setting both is a boot error ({@see ServiceCredentialConfig}).
 *
 * @since 19.0.0
 */
final class ServiceCredential
{
    /** Ask for a new token this many seconds before the kept one expires. */
    public const REFRESH_MARGIN = 60;

    private ?string $token = null;
    private int $until = 0;

    /** @var callable(string,string,array):array{0:int,1:string} (method, url, body) => [status, raw body] */
    private $transport;
    /** @var callable():int */
    private $clock;

    /**
     * @param callable(string,string,array):array{0:int,1:string}|null $transport JSON POST; throws on a network failure
     */
    public function __construct(
        private readonly string $authBaseUrl,
        private readonly string $clientId,
        private readonly string $keyFile,
        private readonly string $keyId,
        private readonly string $issuer,
        private readonly string $audience = 'auth',
        private readonly string $scope = '',
        ?callable $transport = null,
        ?callable $clock = null,
    ) {
        $this->transport = $transport ?? self::curlPost(...);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Fails closed: a missing, unreadable or loose key file is an error now, not on the first sign-up.
     *
     * @throws ServiceCredentialException
     */
    public function assertUsable(): void
    {
        if ($this->clientId === '' || $this->keyId === '' || $this->issuer === '') {
            throw new ServiceCredentialException('service credential needs SERVICE_CLIENT_ID, SERVICE_KEY_ID and AUTH_ISSUER');
        }
        if (!is_file($this->keyFile) || !is_readable($this->keyFile)) {
            throw new ServiceCredentialException('SERVICE_KEY_FILE is missing or not readable by the PHP user');
        }
        $perms = fileperms($this->keyFile);
        if ($perms !== false && ($perms & 0077) !== 0) {
            throw new ServiceCredentialException('SERVICE_KEY_FILE must be readable by its owner only (mode 0600 or 0400)');
        }
        $pem = (string) file_get_contents($this->keyFile);
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new ServiceCredentialException('SERVICE_KEY_FILE does not hold a usable private key');
        }
    }

    /**
     * The Authorization header value for the next call.
     *
     * @throws ServiceCredentialException retryable when auth cannot be reached or refuses
     */
    public function bearer(): string
    {
        $now = ($this->clock)();
        if ($this->token === null || $now >= $this->until - self::REFRESH_MARGIN) {
            $this->fetch($now);
        }
        return 'Bearer ' . $this->token;
    }

    /** Drop the kept token (after a 401); the next {@see bearer()} signs again. */
    public function invalidate(): void
    {
        $this->token = null;
        $this->until = 0;
    }

    private function fetch(int $now): void
    {
        $body = [
            'grant_type' => 'client_credentials',
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $this->assertion($now),
            'audience' => $this->audience,
        ];
        if ($this->scope !== '') {
            $body['scope'] = $this->scope;
        }
        try {
            [$status, $raw] = ($this->transport)('POST', rtrim($this->authBaseUrl, '/') . '/api/auth/service-token', $body);
        } catch (\Throwable) {
            throw new ServiceCredentialException('auth service could not be reached for a service token', true);
        }
        $decoded = json_decode($raw, true);
        $decoded = is_array($decoded) ? $decoded : [];
        $decoded = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
        $token = $decoded['access_token'] ?? null;
        if ($status !== 200 || !is_string($token) || $token === '') {
            throw new ServiceCredentialException("service token refused (HTTP $status)", $status >= 500 || $status === 0);
        }
        $this->token = $token;
        $this->until = $now + max(1, (int) ($decoded['expires_in'] ?? 300));
    }

    private function assertion(int $now): string
    {
        $head = self::b64u((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $this->keyId], JSON_THROW_ON_ERROR));
        $claims = self::b64u((string) json_encode([
            'iss' => $this->clientId, 'sub' => $this->clientId, 'aud' => $this->issuer,
            'iat' => $now, 'exp' => $now + 30, 'jti' => bin2hex(random_bytes(16)),
        ], JSON_THROW_ON_ERROR));
        $key = openssl_pkey_get_private((string) @file_get_contents($this->keyFile));
        if ($key === false) {
            throw new ServiceCredentialException('SERVICE_KEY_FILE does not hold a usable private key');
        }
        $signature = '';
        if (!openssl_sign($head . '.' . $claims, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new ServiceCredentialException('cannot sign the client assertion with the private key');
        }
        return $head . '.' . $claims . '.' . self::b64u($signature);
    }

    private static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @param array<string,mixed> $body @return array{0:int,1:string} */
    private static function curlPost(string $method, string $url, array $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($response === false) {
            throw new \RuntimeException('transport failure');
        }
        return [$status, (string) $response];
    }
}
