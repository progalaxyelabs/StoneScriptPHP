<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\Routing\Router;

class RequestPathProbeRoute implements IRouteHandler
{
    public function validation_rules(): array
    {
        return [];
    }

    public function process(): ApiResponse
    {
        return new ApiResponse('ok', 'reached', []);
    }
}

/** A raw `//x/api/y` is the path /x/api/y (as a front proxy reads it), never host `x` + path /api/y. */
class RouterRequestPathTest extends TestCase
{
    /** @dataProvider uris */
    public function testRequestPath(string $uri, string $expected): void
    {
        $this->assertSame($expected, Router::requestPath($uri));
    }

    public static function uris(): array
    {
        return [
            'plain'            => ['/api/admin/items', '/api/admin/items'],
            'query dropped'    => ['/api/a?x=//b', '/api/a'],
            'fragment dropped' => ['/api/a#f', '/api/a'],
            'double slash'     => ['//x/api/admin/items', '//x/api/admin/items'],
            'triple slash'     => ['///x/api/admin', '///x/api/admin'],
            'absolute form'    => ['http://h.example/api/a?q=1', '/api/a'],
            'absolute no path' => ['https://h.example', '/'],
            'empty'            => ['', '/'],
        ];
    }

    private function dispatch(string $uri): ApiResponse
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;
        $router = new Router();
        $router->get('/api/admin/items', RequestPathProbeRoute::class, [], true);
        return $router->dispatch();
    }

    public function testDoubleSlashPrefixDoesNotReachTheHandler(): void
    {
        $this->assertSame('ok', $this->dispatch('/api/admin/items')->status);
        $this->assertSame('error', $this->dispatch('//x/api/admin/items')->status);
        $this->assertSame('error', $this->dispatch('///x/api/admin/items')->status);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']);
    }
}
