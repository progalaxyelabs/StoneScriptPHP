<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Subscriptions\Routes\PostAdminActivateRoute;
use StoneScriptPHP\Subscriptions\SubscriptionConfig;

/** 17.7.0: the subscription tables key on a uuid tenant id; a malformed one is a 400, never a database error. */
final class PostAdminActivateRouteTenantUuidTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_ADMIN_KEY']);
        parent::tearDown();
    }

    private function route(string $tenantId): PostAdminActivateRoute
    {
        $_SERVER['HTTP_X_ADMIN_KEY'] = 'k-123';
        $route = new PostAdminActivateRoute(new SubscriptionConfig([
            'platform_code' => 'exampleapp',
            'admin_api_key' => 'k-123',
        ]));
        $route->platform_code = 'exampleapp';
        $route->tenant_id = $tenantId;
        $route->plan_code = 'pro';
        return $route;
    }

    public function test_a_non_uuid_tenant_id_is_answered_with_400(): void
    {
        foreach (['not-a-uuid', '', "5b1c0f6e-0000-4000-8000-000000000001' OR 1=1"] as $bad) {
            $res = $this->route($bad)->process();
            $this->assertSame(400, $res->httpStatusCode, $bad);
            $this->assertSame('tenant_id must be a uuid', $res->message);
        }
    }

    public function test_the_admin_key_is_still_checked_first(): void
    {
        $route = $this->route('not-a-uuid');
        $_SERVER['HTTP_X_ADMIN_KEY'] = 'wrong';
        $this->assertSame(401, $route->process()->httpStatusCode);
    }
}
