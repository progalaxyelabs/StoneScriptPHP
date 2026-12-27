<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\Routing\Middleware\AuthMiddleware;
use StoneScriptPHP\Routing\Middleware\JwtAuthMiddleware;
use StoneScriptPHP\Routing\Router;

class SingleSourceProbeRoute implements IRouteHandler
{
    public static int $ran = 0;

    public function validation_rules(): array
    {
        return [];
    }

    public function process(): ApiResponse
    {
        self::$ran++;
        return new ApiResponse('ok', 'reached', []);
    }
}

/**
 * Every sign-in check reads the path the Router dispatched. `//items/health` must never be `/health` (public) for a
 * gate while being the protected `/items/{id}` for the Router.
 */
class RequestPathSingleSourceTest extends TestCase
{
    protected function setUp(): void
    {
        SingleSourceProbeRoute::$ran = 0;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '//items/health';
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    private static function noToken(): JwtHandlerInterface
    {
        return new class implements JwtHandlerInterface {
            public function generateToken(array $payload, int $expiryDays = 30): string
            {
                return 't';
            }

            public function verifyToken(string $token): array|false
            {
                return false;
            }
        };
    }

    /** @return array<string, array{0: callable(): \StoneScriptPHP\Routing\MiddlewareInterface}> */
    public static function gates(): array
    {
        return [
            'jwt, exact exclusion'    => [fn () => new JwtAuthMiddleware(self::noToken(), ['/health'])],
            'jwt, wildcard exclusion' => [fn () => new JwtAuthMiddleware(self::noToken(), ['/hea*'])],
            'auth, exact exclusion'   => [fn () => new AuthMiddleware(null, ['/health'])],
            'auth, wildcard exclusion' => [fn () => new AuthMiddleware(null, ['/hea*'])],
        ];
    }

    /** @dataProvider gates */
    public function testGateSeesTheDispatchedPathNotAReparsedUri(callable $make): void
    {
        $gate = $make();
        // What the Router hands the middleware for the raw URI `//items/health` before any refusal:
        $request = ['path' => '/items/health', 'route' => ['is_public' => false]];
        $reached = false;
        $res = $gate->handle($request, function () use (&$reached) {
            $reached = true;
            return new ApiResponse('ok', 'reached', []);
        });
        $this->assertFalse($reached, 'the handler must not run without a token');
        $this->assertSame(401, $res->httpStatusCode);
    }

    /** @dataProvider gates */
    public function testFullDispatchNeverReachesTheHandler(callable $make): void
    {
        $router = new Router();
        $router->use($make());
        $router->get('/items/{id}', SingleSourceProbeRoute::class);
        $res = $router->dispatch();
        $this->assertSame(0, SingleSourceProbeRoute::$ran);
        $this->assertContains($res->httpStatusCode, [400, 401]);
    }

    public function testRouterRefusesALeadingDoubleSlash(): void
    {
        $router = new Router();
        $router->get('/items/{id}', SingleSourceProbeRoute::class, isPublic: true);
        $this->assertSame(400, $router->dispatch()->httpStatusCode);
        $_SERVER['REQUEST_URI'] = '/items/health';
        $this->assertSame('ok', $router->dispatch()->status);
    }

    public function testPathOfPrefersTheDispatchedPathAndFallsBackToTheRoutersOwnFunction(): void
    {
        $this->assertSame('/a/b', Router::pathOf(['path' => '/a/b']));
        $_SERVER['REQUEST_URI'] = '//x/api/y?q=1';
        $this->assertSame('/x/api/y', Router::pathOf());
        $_SERVER['REQUEST_URI'] = 'http://h.example/api/z';
        $this->assertSame('/api/z', Router::pathOf([]));
    }

    public function testNoCodeInSrcRunsParseUrlOnRequestUri(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                $code = preg_replace('#^\s*(//|\*|/\*).*$#', '', $line);
                if (preg_match('/parse_url\s*\([^;]*REQUEST_URI/', (string) $code) === 1) {
                    $offenders[] = $file->getPathname() . ':' . ($n + 1);
                }
            }
        }
        $this->assertSame([], $offenders, 'use Router::pathOf(), never parse_url on REQUEST_URI');
    }
}
