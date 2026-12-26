<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\MultiAuthJwtValidator;
use StoneScriptPHP\Support\PrivateDir;

/** @covers \StoneScriptPHP\Support\PrivateDir */
class PrivateDirTest extends TestCase
{
    private string $base;
    private string $expected;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/privdir-' . bin2hex(random_bytes(4));
        mkdir($this->base);
        $this->expected = $this->base . '/x-' . posix_geteuid();
    }

    protected function tearDown(): void
    {
        is_link($this->expected) ? unlink($this->expected) : @rmdir($this->expected);
        @rmdir($this->base . '/elsewhere');
        @rmdir($this->base);
    }

    public function test_creates_a_directory_only_the_user_can_use(): void
    {
        $this->assertSame($this->expected, PrivateDir::under($this->base, 'x-'));
        $this->assertSame(0700, fileperms($this->expected) & 0777);
    }

    public function test_a_symlink_in_its_place_is_refused(): void
    {
        mkdir($this->base . '/elsewhere');
        symlink($this->base . '/elsewhere', $this->expected);
        $this->assertNull(PrivateDir::under($this->base, 'x-'));
    }

    public function test_an_open_directory_is_closed_first(): void
    {
        mkdir($this->expected);
        chmod($this->expected, 0777);
        $this->assertSame($this->expected, PrivateDir::under($this->base, 'x-'));
        clearstatcache();
        $this->assertSame(0700, fileperms($this->expected) & 0777);
    }

    public function test_a_directory_of_another_user_is_refused(): void
    {
        if (posix_geteuid() !== 0) {
            $this->markTestSkipped('needs root to create a directory owned by someone else');
        }
        mkdir($this->expected, 0700);
        if (!@chown($this->expected, 1)) {
            $this->markTestSkipped('chown is not possible here');
        }
        clearstatcache();
        $this->assertNull(PrivateDir::under($this->base, 'x-'));
    }

    public function test_signing_keys_planted_in_the_shared_temp_dir_are_not_read(): void
    {
        $issuer = 'planted-' . bin2hex(random_bytes(4));
        $planted = sys_get_temp_dir() . '/stonescriptphp_jwks_' . md5($issuer) . '.json';
        file_put_contents($planted, json_encode(['jwks' => ['keys' => []], 'time' => time()]));
        try {
            $read = new \ReflectionMethod(MultiAuthJwtValidator::class, 'readPersistentCache');
            $this->assertNull($read->invoke(new MultiAuthJwtValidator([]), $issuer));
        } finally {
            unlink($planted);
        }
    }
}
