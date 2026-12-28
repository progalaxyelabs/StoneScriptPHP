<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\Routing\IncomingRequest;
use StoneScriptPHP\Routing\MiddlewareInterface;
use StoneScriptPHP\Routing\Router;

/** Handler that must never run for a refused caller. */
class GateProbeRoute implements IRouteHandler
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

/**
 * Shaped like an app's ledger gate: it only acts on routes whose declared `group` is 'ledger'.
 * Before 17.6.1 the Router never put `group` in $request['route'], so a gate like this was a silent no-op.
 */
class GroupGateMiddleware implements MiddlewareInterface
{
    public function handle(array $request, callable $next): ?ApiResponse
    {
        if (($request['route']['group'] ?? null) !== 'ledger') {
            $request['authenticated'] = true; // a gate that lets a route through has verified it
            return $next($request);
        }
        $member = ($request['headers']['X-Member'] ?? $request['headers']['x-member'] ?? '') === '1';
        if (!$member) {
            return new ApiResponse('not ok', 'Forbidden', null, 403);
        }
        $request['authenticated'] = true; // this gate verified the caller: the router's deny-by-default accepts it
        return $next($request);
    }
}

class CapturingRouteMiddleware implements MiddlewareInterface
{
    public static ?array $route = null;

    public function handle(array $request, callable $next): ?ApiResponse
    {
        self::$route = $request['route'];
        return $next($request);
    }
}

class RouterPassesRouteKeysToMiddlewareTest extends TestCase
{
    private function router(): Router
    {
        $router = new Router();
        $router->get('/api/ledger/slips', GateProbeRoute::class, [new GroupGateMiddleware()], false, 'ledger', null, false, null, 'admin');
        $router->post('/api/ledger/run', GateProbeRoute::class, [new GroupGateMiddleware()], false, 'ledger', null, false, null, 'admin');
        $router->get('/api/other', GateProbeRoute::class, [new GroupGateMiddleware()], false, 'billing', null, false, null, 'admin');
        return $router;
    }

    private function call(Router $r, string $method, string $path, array $headers = []): ApiResponse
    {
        return $r->dispatch(new IncomingRequest(method: $method, path: $path, headers: $headers));
    }

    public function test_group_gate_refuses_non_member_on_read_and_write(): void
    {
        $r = $this->router();
        $this->assertSame(403, $this->call($r, 'GET', '/api/ledger/slips')->httpStatusCode);
        $this->assertSame(403, $this->call($r, 'POST', '/api/ledger/run')->httpStatusCode);
    }

    public function test_group_gate_allows_member(): void
    {
        $r = $this->router();
        $this->assertSame('ok', $this->call($r, 'GET', '/api/ledger/slips', ['X-Member' => '1'])->status);
        $this->assertSame('ok', $this->call($r, 'POST', '/api/ledger/run', ['X-Member' => '1'])->status);
    }

    public function test_other_group_is_not_gated(): void
    {
        $this->assertSame('ok', $this->call($this->router(), 'GET', '/api/other')->status);
    }

    public function test_ambiguous_paths_never_reach_another_route_ungated(): void
    {
        $r = $this->router();
        $r->get('/health', GateProbeRoute::class, [], true);
        $r->get('/api/ledger/x/{id}', GateProbeRoute::class, [new GroupGateMiddleware()], false, 'ledger', null, false, null, 'admin');
        foreach (['/api/ledger/x/1%2f..%2f..%2fhealth', '/api/ledger/x/1%2F%2e%2e%2fhealth', '/api/ledger/../health',
                  '/api/ledger/%2e%2e/health', '/api/ledger\\slips', '//api//ledger/slips'] as $path) {
            $this->assertSame(400, $this->call($r, 'GET', $path)->httpStatusCode, $path);
        }
        // Not refused, but they resolve to the ledger route and hit its gate.
        $this->assertSame(403, $this->call($r, 'GET', '/api//ledger/slips')->httpStatusCode);
        $this->assertSame(403, $this->call($r, 'GET', '/api/%6cedger/slips')->httpStatusCode);
        $this->assertSame('ok', $this->call($r, 'GET', '/api//ledger/slips', ['X-Member' => '1'])->status);
        $this->assertSame('ok', $this->call($r, 'GET', '/api/%6cedger/slips', ['X-Member' => '1'])->status);
    }

    /**
     * Guard against this class of bug returning: every key any framework middleware reads from
     * $request['route'] must be one the Router really passes.
     */
    public function test_every_route_key_read_in_src_is_passed_by_router(): void
    {
        $router = new Router();
        $router->get('/p', GateProbeRoute::class, [new CapturingRouteMiddleware()], true, 'g');
        $router->dispatch(new IncomingRequest(method: 'GET', path: '/p'));
        $passed = array_keys(CapturingRouteMiddleware::$route ?? []);

        $read = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src'));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            if (preg_match_all('/\$request\[\'route\'\]\[\'(\w+)\'\]/', $src, $m)) {
                array_push($read, ...$m[1]);
            }
            if (preg_match_all('/\$(?:route|routeMeta)\[\'(\w+)\'\]/', $src, $m) && str_contains($src, "\$request['route']")) {
                array_push($read, ...$m[1]);
            }
        }
        $missing = array_diff(array_unique($read), $passed);
        $this->assertSame([], array_values($missing), 'Middleware reads route keys the Router never passes: ' . implode(',', $missing));
    }
}
