<?php

declare(strict_types=1);

namespace StoneScriptPHP\Analytics\Routes;

use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Database;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Analytics\AnalyticsConfig;
use StoneScriptPHP\Analytics\BrowserCookie;
use StoneScriptPHP\Analytics\VisitReport;
use StoneScriptPHP\Analytics\TrackThrottle;

/**
 * POST /portal/analytics/track
 *
 * Receives a single analytics event from the Angular frontend and stores it
 * in the analytics_events table via the gateway.
 *
 * Public endpoint (no JWT required) — secured by IP-based rate limiting only.
 * Optionally attaches user_id and tenant_id if a valid JWT is present.
 *
 * Events named `visit_load` / `visit_boot` carry device and storage diagnostics: their `data` goes through
 * {@see VisitReport::clean()} (whitelist), no IP or referrer is stored, Do-Not-Track / Global Privacy Control store
 * nothing, and with the `browser_cookie` option a server-issued first-party browser id is used as the session id.
 *
 * Expected request body:
 * {
 *   "event":      "page_view",
 *   "data":       { "page": "dashboard" },
 *   "session_id": "uuid-v4",
 *   "timestamp":  "ISO-8601"
 * }
 *
 * @package StoneScriptPHP\Analytics\Routes
 */
class PostTrackEventRoute implements IRouteHandler
{
    public string $event = '';
    public array $data = [];
    public string $session_id = '';
    public string $timestamp = '';

    public function __construct(private readonly AnalyticsConfig $config)
    {
    }

    public function validation_rules(): array
    {
        return [
            'event'      => 'required|string|max:100',
            'data'       => 'optional',
            'session_id' => 'optional|string|max:36',
            'timestamp'  => 'optional|string|max:50',
        ];
    }

    public function process(): ApiResponse
    {
        // Rate limit: N events per minute per IP, shared by every FPM worker (RateLimiter keeps no state between requests).
        if (!TrackThrottle::allow((string) client_ip(), $this->config->rateLimit)) {
            return res_error('Rate limit exceeded', 429);
        }

        // Attach user_id and tenant_id from JWT when present (optional auth)
        $userId   = null;
        $tenantId = null;
        if (AuthContext::check()) {
            $user     = AuthContext::getUser();
            $userId   = (string) ($user->user_id ?? '');
            $tenantId = (string) ($user->tenant_id ?? '');
        }

        // Resolve session_id — accept from body or fall back to null
        $sessionId = $this->session_id ?: null;

        // Parse session_id: must be a valid UUID to store as UUID type
        if ($sessionId !== null && !$this->isValidUuid($sessionId)) {
            $sessionId = null;
        }

        $ip        = client_ip();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $referrer  = $_SERVER['HTTP_REFERER'] ?? null;
        $data      = $this->data;
        $newBrowser = null;

        // visit_load / visit_boot: device + storage diagnostics. Only whitelisted fields are kept, no IP is stored, and the
        // optional first-party browser cookie (if the platform configured one) becomes the session id.
        if (VisitReport::isVisitEvent($this->event)) {
            if (BrowserCookie::optedOut($_SERVER)) {
                return res_ok(['tracked' => false]);
            }
            $data = VisitReport::clean($data);
            $ip = null;
            $referrer = null;
            $userAgent = $userAgent === null ? null : substr($userAgent, 0, 300);
            if ($this->config->browserCookie !== null) {
                $existing = BrowserCookie::read($_COOKIE, $this->config->browserCookie);
                $sessionId = $existing ?? BrowserCookie::mint();
                $newBrowser = $existing === null;
                $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
                // Plain-http local development only: a request that arrived over https (directly, or through a proxy that says
                // so) always gets a Secure cookie, even if the proxy rewrote Host to localhost.
                $overHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
                $isLocal = !$overHttps && ($host === 'localhost' || str_starts_with($host, 'localhost:')
                    || str_starts_with($host, '127.0.0.1') || str_starts_with($host, '[::1]'));
                setcookie($this->config->browserCookie, $sessionId, BrowserCookie::options($this->config->browserCookieDomain, $isLocal));
            }
        }

        try {
            Database::fn('ana_insert_event', [
                $this->event,
                !empty($data) ? json_encode($data) : '{}',
                $sessionId,
                $userId,
                $tenantId,
                $ip,
                $userAgent,
                $referrer,
            ], \StoneScriptPHP\Auth\Actor::publicReader());
        } catch (\Throwable $e) {
            // Log but return ok — analytics failures must not disrupt the caller
            log_error('[Analytics] Failed to store event "' . $this->event . '": ' . $e->getMessage());
        }

        return $newBrowser === null ? res_ok(['tracked' => true]) : res_ok(['tracked' => true, 'new_browser' => $newBrowser]);
    }

    /**
     * Validate UUID v4 format (xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx).
     */
    private function isValidUuid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value
        );
    }
}
