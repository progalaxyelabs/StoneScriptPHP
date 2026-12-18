<?php

declare(strict_types=1);

namespace StoneScriptPHP\Analytics;

/**
 * First-party analytics cookie: a random browser id minted by the SERVER and kept in one cookie, so a return visit hours
 * or days later can be told from a first visit, and a storage wipe in the page can be told from a never-signed-in browser.
 *
 * Not security and not login. It is read only from the cookie (never a URL or body) and only when it is a well-formed
 * v4 uuid. It carries no personal data. It is an analytics cookie, not a "necessary" one: Do-Not-Track and Global Privacy
 * Control mean nothing is set and nothing is stored ({@see optedOut()}). Opt-in per platform via the
 * `browser_cookie` option of {@see AnalyticsConfig}.
 *
 * @package StoneScriptPHP\Analytics
 */
final class BrowserCookie
{
    /** Browsers cap cookie life at about 400 days; the cookie is set again on every visit, which renews it. */
    public const MAX_AGE = 34560000;

    private const UUID4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public static function isValid(?string $v): bool
    {
        return $v !== null && preg_match(self::UUID4, $v) === 1;
    }

    /** A fresh random v4 uuid, lower case. */
    public static function mint(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /** The caller's id from the cookie array, or null when missing or malformed. */
    public static function read(array $cookies, string $name): ?string
    {
        $v = $cookies[$name] ?? null;
        $v = is_string($v) ? strtolower($v) : null;
        return self::isValid($v) ? $v : null;
    }

    /** Do-Not-Track or Global Privacy Control: set and store nothing. */
    public static function optedOut(array $server): bool
    {
        return ($server['HTTP_DNT'] ?? '') === '1' || ($server['HTTP_SEC_GPC'] ?? '') === '1';
    }

    /**
     * Attributes for setcookie(). Secure and HttpOnly (page script cannot read the id); SameSite=Lax; a Domain only when
     * one is configured and the request is not on localhost.
     */
    public static function options(?string $domain, bool $isLocal, ?int $now = null): array
    {
        $o = [
            'expires' => ($now ?? time()) + self::MAX_AGE,
            'path' => '/',
            'secure' => !$isLocal,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        if ($domain !== null && $domain !== '' && !$isLocal) {
            $o['domain'] = $domain;
        }
        return $o;
    }
}
