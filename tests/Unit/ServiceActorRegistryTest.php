<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\ServiceActorRegistry;

final class ServiceActorRegistryTest extends TestCase
{
    private const P = 'aaaaaaaa-0000-4000-8000-00000000a001';
    private const V = 'aaaaaaaa-0000-4000-8000-00000000a002';

    /** @var array<string,string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['PLATFORM_ACTOR_ID', 'PUBLIC_READER_ACTOR_ID'] as $k) {
            $this->saved[$k] = getenv($k);
            putenv($k);   // each test sets exactly what it needs
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => $v) {
            putenv($v === false ? $k : "$k=$v");   // the bootstrap values come back for every other test
        }
    }

    public function test_registers_the_platform_first_then_the_public_reader(): void
    {
        putenv('PLATFORM_ACTOR_ID=' . self::P);
        putenv('PUBLIC_READER_ACTOR_ID=' . self::V);
        $calls = [];
        (new ServiceActorRegistry(function (string $f, array $a) use (&$calls): array {
            $calls[] = [$f, $a];
            return [];
        }))->ensure();
        $this->assertSame([
            ['framework_register_service_actor', [self::P, 'platform', 'platform']],
            ['framework_register_service_actor', [self::V, 'public-reader', 'public_reader']],
        ], $calls);
    }

    public function test_without_a_public_reader_only_the_platform_is_registered(): void
    {
        putenv('PLATFORM_ACTOR_ID=' . self::P);
        $n = 0;
        (new ServiceActorRegistry(function () use (&$n): array {
            $n++;
            return [];
        }))->ensure();
        $this->assertSame(1, $n);
    }

    public function test_no_platform_account_in_config_is_refused_before_any_call(): void
    {
        $n = 0;
        try {
            (new ServiceActorRegistry(function () use (&$n): array {
                $n++;
                return [];
            }))->ensure();
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('PLATFORM_ACTOR_ID', $e->getMessage());
        }
        $this->assertSame(0, $n);
    }

    public function test_a_database_refusal_is_not_swallowed(): void
    {
        putenv('PLATFORM_ACTOR_ID=' . self::P);
        $this->expectException(\RuntimeException::class);
        (new ServiceActorRegistry(static function (): array {
            throw new \RuntimeException('service_actor_conflict');
        }))->ensure();
    }
}
