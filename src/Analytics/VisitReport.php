<?php

declare(strict_types=1);

namespace StoneScriptPHP\Analytics;

/**
 * Whitelist for the "visit" analytics events (`visit_load`, `visit_boot`): device and storage facts a page sends so a
 * platform can see WHICH phones and browsers lose a person's sign-in, and why a returning visitor lands on the sign-in screen.
 *
 * Nothing in the request is trusted. Only the keys listed here survive, each with its own type, range and length; every
 * other key is dropped. Personal data cannot ride along: there is no field for a name, e-mail, phone number, token value,
 * typed text or location. The sign-in state is only a code (none / access_only / refresh_only / both).
 *
 * @package StoneScriptPHP\Analytics
 */
final class VisitReport
{
    /** Event names whose `data` goes through {@see clean()} instead of being stored as sent. */
    public const EVENTS = ['visit_load', 'visit_boot'];

    /** Largest accepted JSON text, in bytes. */
    public const MAX_JSON = 2000;

    /** key => max length. Free text, reduced to a safe character set. */
    private const TEXT = [
        'model' => 60, 'platform' => 30, 'platform_version' => 30, 'ua_full' => 40, 'brands' => 120,
        'arch' => 20, 'bitness' => 8, 'lang' => 20, 'tz' => 40,
    ];

    /** Route keys: kept only after {@see route()} has reduced them, so a token in a path can never be stored. */
    private const ROUTE = ['landed', 'path'];

    /** key => allowed values. */
    private const ENUM = [
        'display_mode' => ['browser', 'standalone', 'minimal-ui', 'fullscreen', 'window-controls-overlay', 'picture-in-picture'],
        'nav_type' => ['navigate', 'reload', 'back_forward', 'prerender'],
        'conn' => ['slow-2g', '2g', '3g', '4g'],
        'session' => ['none', 'access_only', 'refresh_only', 'both'],
    ];

    /** key => [min, max], whole numbers. */
    private const INT = [
        'sw' => [0, 10000], 'sh' => [0, 10000], 'vw' => [0, 10000], 'vh' => [0, 10000],
        'quota_mb' => [0, 100000000], 'usage_kb' => [0, 100000000], 'cores' => [0, 256], 'ms' => [0, 600000],
    ];

    /** key => [min, max], decimals kept to two places. */
    private const NUM = ['dpr' => [0.0, 10.0], 'mem_gb' => [0.0, 512.0]];

    private const BOOL = [
        'mobile', 'persisted', 'discarded', 'online', 'save_data', 'cookies', 'ls_ok', 'ss_ok',
        'ls_seen_before', 'has_api_token', 'has_user',
    ];

    /**
     * @param array<mixed>|string|null $input the event `data` as an array, or as a JSON object text
     * @return array<string, scalar> whitelisted, bounded values; empty for anything that is not a JSON object
     */
    public static function clean(array|string|null $input): array
    {
        if (is_string($input)) {
            if ($input === '' || strlen($input) > self::MAX_JSON) {
                return [];
            }
            $input = json_decode($input, true);
        }
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [];
        }
        if (strlen((string) json_encode($input)) > self::MAX_JSON) {
            return [];
        }

        $out = [];
        foreach (self::TEXT as $k => $max) {
            if (isset($input[$k]) && is_string($input[$k])) {
                $v = self::text($input[$k], $max);
                if ($v !== '') {
                    $out[$k] = $v;
                }
            }
        }
        foreach (self::ROUTE as $k) {
            if (isset($input[$k]) && is_string($input[$k])) {
                $out[$k] = self::route($input[$k]);
            }
        }
        foreach (self::ENUM as $k => $allowed) {
            if (isset($input[$k]) && is_string($input[$k]) && in_array($input[$k], $allowed, true)) {
                $out[$k] = $input[$k];
            }
        }
        foreach (self::INT as $k => [$lo, $hi]) {
            if (isset($input[$k]) && (is_int($input[$k]) || is_float($input[$k])) && $input[$k] >= $lo && $input[$k] <= $hi) {
                $out[$k] = (int) round($input[$k]);
            }
        }
        foreach (self::NUM as $k => [$lo, $hi]) {
            if (isset($input[$k]) && (is_int($input[$k]) || is_float($input[$k])) && $input[$k] >= $lo && $input[$k] <= $hi) {
                $out[$k] = round((float) $input[$k], 2);
            }
        }
        foreach (self::BOOL as $k) {
            if (isset($input[$k]) && is_bool($input[$k])) {
                $out[$k] = $input[$k];
            }
        }
        return $out;
    }

    /**
     * A route reduced so it cannot carry a secret: query and fragment dropped, at most three segments, and a segment that
     * looks like an id or token (longer than 16 characters, or containing a digit) becomes `:x`.
     * `/auth/login` stays; `/reset/9f3a1c7e5b2d` becomes `/reset/:x`. The client applies the same rule; the server
     * does not trust it.
     */
    public static function route(string $route): string
    {
        $route = (string) preg_replace('/[?#].*$/s', '', ltrim($route, '#'));
        $segments = [];
        foreach (explode('/', $route) as $s) {
            if ($s === '') {
                continue;
            }
            $s = (string) preg_replace('/[^A-Za-z0-9._\-]/', '', $s);
            if ($s === '') {
                continue;
            }
            $segments[] = (strlen($s) > 16 || preg_match('/\d/', $s) === 1) ? ':x' : $s;
            if (count($segments) === 3) {
                break;
            }
        }
        return '/' . implode('/', $segments);
    }

    public static function isVisitEvent(string $event): bool
    {
        return in_array($event, self::EVENTS, true);
    }

    /** Letters, digits, space and a few joiners; control characters and markup are removed; cut to $max characters. */
    private static function text(string $s, int $max): string
    {
        $s = (string) preg_replace('/[^\p{L}\p{N} ._\-+\/();,:]/u', '', $s);
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        return mb_substr($s, 0, $max);
    }
}
