<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ActorsRegisterCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testStoneListsTheCommandAndItsFileExists(): void
    {
        $stone = (string) file_get_contents($this->root . '/stone');
        $this->assertStringContainsString("'actors:register' => [", $stone);
        $this->assertStringContainsString("'file' => 'cli/actors-register.php'", $stone);
        $this->assertFileExists($this->root . '/cli/actors-register.php');
    }

    public function testRefusesATenantThatIsNotAUuid(): void
    {
        $env = ['PATH' => (string) getenv('PATH'), 'PLATFORM_ACTOR_ID' => 'aaaaaaaa-0000-4000-8000-00000000a001'];
        $proc = proc_open(
            [PHP_BINARY, $this->root . '/cli/actors-register.php', '--tenant=all'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $env
        );
        $this->assertIsResource($proc);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);

        $this->assertSame(1, $code, $out . $err);
        $this->assertStringContainsString('--tenant must be the tenant UUID', $err);
    }

    public function testRefusesWithoutPlatformActorId(): void
    {
        $env = ['PATH' => (string) getenv('PATH')];
        $proc = proc_open(
            [PHP_BINARY, $this->root . '/cli/actors-register.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $env
        );
        $this->assertIsResource($proc);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);

        $this->assertSame(1, $code, $out . $err);
        $this->assertStringContainsString('PLATFORM_ACTOR_ID is not set', $err);
    }
}
