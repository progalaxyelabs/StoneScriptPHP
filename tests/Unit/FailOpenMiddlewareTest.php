<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\Middleware\RequireIssuerMiddleware;
use StoneScriptPHP\Routing\Middleware\PermissionMiddleware;
use StoneScriptPHP\Routing\Middleware\RoleMiddleware;

/** A gate configured to restrict something must refuse when it cannot tell, never let the request through. */
final class FailOpenMiddlewareTest extends TestCase
{
    private function next(): callable
    {
        return static fn (array $r) => new \StoneScriptPHP\ApiResponse('ok', 'reached');
    }

    public function test_issuer_gate_refuses_a_token_that_does_not_state_its_issuer(): void
    {
        $gate = new RequireIssuerMiddleware(['external']);
        foreach ([[], ['issuer_type' => ''], ['issuer_type' => null], ['issuer_type' => 5]] as $claims) {
            $resp = $gate->handle(['jwt_claims' => $claims + ['sub' => 'x']], $this->next());
            $this->assertSame('error', $resp->status, json_encode($claims));
        }
    }

    public function test_issuer_gate_still_passes_the_allowed_issuer_and_refuses_another(): void
    {
        $gate = new RequireIssuerMiddleware(['external']);
        $this->assertSame('ok', $gate->handle(['jwt_claims' => ['issuer_type' => 'external']], $this->next())->status);
        $this->assertSame('error', $gate->handle(['jwt_claims' => ['issuer_type' => 'internal']], $this->next())->status);
        $this->assertSame('error', $gate->handle([], $this->next())->status, 'no claims at all');
    }

    /** @dataProvider emptyLists */
    public function test_permission_and_role_gates_cannot_be_built_with_nothing_to_require(array $list): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PermissionMiddleware($list);
    }

    /** @dataProvider emptyLists */
    public function test_role_gate_cannot_be_built_with_nothing_to_require(array $list): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RoleMiddleware($list);
    }

    /** @return array<string, array{0: array}> */
    public static function emptyLists(): array
    {
        return ['empty' => [[]], 'blank' => [['  ']], 'empty string' => [['']], 'non-string' => [[0]], 'one good, one blank' => [['a', '']]];
    }

    public function test_gates_with_real_requirements_still_build(): void
    {
        $this->assertInstanceOf(PermissionMiddleware::class, new PermissionMiddleware(['invoice.read']));
        $this->assertInstanceOf(RoleMiddleware::class, new RoleMiddleware(['owner']));
    }
}
