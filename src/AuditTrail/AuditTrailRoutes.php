<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

use StoneScriptPHP\Routing\Router;

/**
 * Registers the default audit-trail read endpoint (authenticated; owner only, enforced inside the handler):
 *
 *   AuditTrailRoutes::register($router);                          // GET /audit/records
 *   AuditTrailRoutes::register($router, ['prefix' => '/portal/audit']);
 *
 * There is deliberately no route that changes or deletes audit records.
 */
final class AuditTrailRoutes
{
    /** @param array{prefix?: string} $options */
    public static function register(Router $router, array $options = []): void
    {
        $prefix = rtrim((string) ($options['prefix'] ?? '/audit'), '/');
        $router->get("$prefix/records", AuditRecordsRoute::class, isPublic: false, group: 'audit');
    }
}
