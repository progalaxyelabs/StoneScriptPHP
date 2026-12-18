<?php

declare(strict_types=1);

namespace StoneScriptPHP\Analytics;

/**
 * Analytics Module Configuration
 *
 * Value object that validates and normalises options passed to
 * AnalyticsRoutes::register().
 *
 * Usage:
 *
 *   AnalyticsRoutes::register($router, [
 *       'enabled'      => true,
 *       'prefix'       => '/portal/analytics',  // optional, default shown
 *       'table_name'   => 'analytics_events',   // optional, default shown
 *       'rate_limit'   => 60,                   // events per minute per IP (soft limit)
 *       'browser_cookie'        => 'app_bid',   // optional: first-party browser id cookie for visit_* events
 *       'browser_cookie_domain' => '.example.com', // optional: share the id across subdomains
 *   ]);
 *
 * @package StoneScriptPHP\Analytics
 */
class AnalyticsConfig
{
    /** URL prefix for analytics routes */
    public readonly string $prefix;

    /** Database table name for stored events */
    public readonly string $tableName;

    /**
     * Maximum events per IP address per minute.
     *
     * Enforced by {@see TrackThrottle}: one counter file per client and minute, shared by every
     * PHP-FPM worker on the host (not across hosts). Fails open if the temp directory is not writable.
     */
    public readonly int $rateLimit;

    /** Whether the analytics module is enabled */
    public readonly bool $enabled;

    /**
     * Name of the first-party browser-id cookie, or null (default) for none. When set, the `visit_load` / `visit_boot`
     * events mint or reuse a server-issued random id in this cookie and use it as the event's session id, so visits
     * hours or days apart link up. See {@see BrowserCookie}.
     */
    public readonly ?string $browserCookie;

    /** Cookie Domain (e.g. `.example.com`) so subdomains share one id; null = host-only. Ignored on localhost. */
    public readonly ?string $browserCookieDomain;

    /**
     * @param array $options Raw options from AnalyticsRoutes::register()
     */
    public function __construct(array $options = [])
    {
        $this->enabled   = $options['enabled']    ?? true;
        $this->prefix    = rtrim($options['prefix'] ?? '/portal/analytics', '/');
        $this->tableName = $options['table_name'] ?? 'analytics_events';
        $this->rateLimit = max(1, (int) ($options['rate_limit'] ?? 60));

        $cookie = $options['browser_cookie'] ?? null;
        $this->browserCookie = is_string($cookie) && preg_match('/^[A-Za-z0-9_]{1,40}$/', $cookie) === 1 ? $cookie : null;
        $domain = $options['browser_cookie_domain'] ?? null;
        $this->browserCookieDomain = is_string($domain) && preg_match('/^\.?[A-Za-z0-9.\-]{1,253}$/', $domain) === 1 ? $domain : null;
    }
}
