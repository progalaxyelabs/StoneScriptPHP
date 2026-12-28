<?php

namespace StoneScriptPHP\Routing\Middleware;

use StoneScriptPHP\Routing\MiddlewareInterface;
use StoneScriptPHP\ApiResponse;
use App\Models\User;

class PermissionMiddleware implements MiddlewareInterface
{
    private array $requiredPermissions;
    private bool $requireAll;

    /**
     * @param array $requiredPermissions Array of permission names required
     * @param bool $requireAll If true, user must have ALL permissions. If false, ANY permission is sufficient
     */
    public function __construct(array $requiredPermissions, bool $requireAll = true)
    {
        // An empty list would let everyone through (every "all of nothing" check is true): a configuration error.
        if ($requiredPermissions === [] || array_filter($requiredPermissions, static fn ($p) => !is_string($p) || trim($p) === '') !== []) {
            throw new \InvalidArgumentException('PermissionMiddleware needs at least one non-blank permission name.');
        }
        $this->requiredPermissions = $requiredPermissions;
        $this->requireAll = $requireAll;
    }

    public function handle(array $request, callable $next): ?ApiResponse
    {
        // Check if user is in request context (should be set by auth middleware)
        if (!isset($request['user']) || !($request['user'] instanceof User)) {
            log_debug('Permission middleware: User not found in request context');
            http_response_code(401);
            return new ApiResponse('error', 'Unauthorized: Authentication required', null, 401);
        }

        $user = $request['user'];

        // Check permission requirements
        if ($this->requireAll) {
            if (!$user->hasAllPermissions($this->requiredPermissions)) {
                log_debug('Permission middleware: User does not have all required permissions');
                http_response_code(403);
                return new ApiResponse('error', 'Forbidden: Insufficient permissions', null, 403);
            }
        } else {
            if (!$user->hasAnyPermission($this->requiredPermissions)) {
                log_debug('Permission middleware: User does not have any required permission');
                http_response_code(403);
                return new ApiResponse('error', 'Forbidden: Insufficient permissions', null, 403);
            }
        }

        log_debug('Permission middleware: User has required permissions');
        return $next($request);
    }
}
