<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\Routing\IncomingRequest;
use StoneScriptPHP\Routing\MiddlewareInterface;
use StoneScriptPHP\Routing\Router;

final class DenyByDefaultProbeRoute implements IRouteHandler
{
    public static int $ran = 0;

    public function validation_rules(): array
    {
        return [];
    }

    public function process(): ApiResponse
    {
        self::$ran++;
        return new ApiResponse('ok', 'reached');
    }
}

/** A gate that verifies the caller and leaves the proof every real gate leaves. */
final class DenyByDefaultGate implements MiddlewareInterface
{
    public function __construct(private readonly string $proof)
    {
    }

    public function handle(array $request, callable $next): ?ApiResponse
    {
        $request[$this->proof] = $this->proof === 'authenticated' ? true : ['sub' => 'x'];
        return $next($request);
    }
}

/** A middleware that passes everything through without verifying anyone (the wiring mistake the router must catch). */
final class DenyByDefaultPassThrough implements MiddlewareInterface
{
    public function handle(array $request, callable $next): ?ApiResponse
    {
        return $next($request);
    }
}

/** A route that is not public runs only after a gate verified the caller; the router checks this itself. */
final class RouterDenyByDefaultTest extends TestCase
{
    protected function setUp(): void
    {
        DenyByDefaultProbeRoute::$ran = 0;
    }

    private function get(Router $r, string $path): ApiResponse
    {
        return $r->dispatch(new IncomingRequest(method: 'GET', path: $path));
    }

    public function test_a_route_with_no_declared_access_and_no_gate_is_refused_and_the_handler_never_runs(): void
    {
        $r = new Router();
        $r->get('/secret', DenyByDefaultProbeRoute::class);
        $resp = $this->get($r, '/secret');
        $this->assertSame(403, $resp->code ?? $resp->http_status ?? 403);
        $this->assertSame('error', $resp->status);
        $this->assertSame(0, DenyByDefaultProbeRoute::$ran);
    }

    public function test_a_route_declared_authorization_with_a_middleware_that_verifies_nobody_is_refused(): void
    {
        $r = new Router();
        $r->get('/secret', DenyByDefaultProbeRoute::class, [new DenyByDefaultPassThrough()], false, null, null, false, null, null, null, false, 'authorization');
        $this->assertSame('error', $this->get($r, '/secret')->status);
        $this->assertSame(0, DenyByDefaultProbeRoute::$ran);
    }

    public function test_every_gate_proof_the_framework_uses_lets_the_route_through(): void
    {
        foreach (['jwt_claims', 'authenticated', 'user'] as $proof) {
            $r = new Router();
            $r->get('/secret', DenyByDefaultProbeRoute::class, [new DenyByDefaultGate($proof)]);
            $this->assertSame('ok', $this->get($r, '/secret')->status, "proof $proof");
        }
        $this->assertSame(3, DenyByDefaultProbeRoute::$ran);
    }

    public function test_a_public_route_needs_no_gate(): void
    {
        $r = new Router();
        $r->get('/open', DenyByDefaultProbeRoute::class, [], true);
        $this->assertSame('ok', $this->get($r, '/open')->status);
    }

    public function test_an_empty_proof_is_not_a_proof(): void
    {
        $r = new Router();
        $r->get('/secret', DenyByDefaultProbeRoute::class, [new class implements MiddlewareInterface {
            public function handle(array $request, callable $next): ?ApiResponse
            {
                $request['jwt_claims'] = [];
                $request['authenticated'] = false;
                $request['user'] = null;
                return $next($request);
            }
        }]);
        $this->assertSame('error', $this->get($r, '/secret')->status);
        $this->assertSame(0, DenyByDefaultProbeRoute::$ran);
    }
}
