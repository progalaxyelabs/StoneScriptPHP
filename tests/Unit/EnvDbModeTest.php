<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Env;

/**
 * Unit tests for Env::$DB_MODE (gateway | pgandroid) — boot-time
 * mode selection + validation added alongside the pluggable DbTransport
 * refactor (see src/Db/DbTransport.php).
 *
 * Uses the same singleton-reset-via-reflection pattern as
 * EnvSecretResolutionTest so these tests don't leak state into (or inherit
 * state from) other test classes sharing the PHPUnit process.
 */
final class EnvDbModeTest extends TestCase
{
    /** @var list<string> env keys to clean up after each test */
    private array $touchedEnvKeys = [];

    protected function tearDown(): void
    {
        foreach ($this->touchedEnvKeys as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
        $this->touchedEnvKeys = [];
        $this->resetSingleton();
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $this->touchedEnvKeys[] = $key;
    }

    private function unsetEnv(string $key): void
    {
        putenv($key);
        unset($_ENV[$key]);
    }

    private function resetSingleton(): void
    {
        $prop = new \ReflectionProperty(Env::class, '_instance');
        $prop->setValue(null, null);
    }

    public function test_db_mode_defaults_to_gateway_when_unset(): void
    {
        $this->unsetEnv('DB_MODE');
        $this->setEnv('DB_GATEWAY_URL', 'http://gateway:9000');
        $this->setEnv('DB_GATEWAY_PLATFORM', 'testplatform');
        $this->resetSingleton();

        $env = Env::get_instance();

        $this->assertSame('gateway', $env->DB_MODE);
    }

    /**
     * DB_MODE=direct was removed in 17.0. An old .env that still sets it must
     * stop the boot with a message naming the replacement; it must never fall
     * back to another transport silently.
     */
    public function test_db_mode_direct_is_refused_at_boot_naming_the_gateway(): void
    {
        $this->setEnv('DB_MODE', 'direct');
        $this->setEnv('DB_GATEWAY_URL', 'http://gateway:9000');
        $this->setEnv('DB_GATEWAY_PLATFORM', 'testplatform');
        $this->resetSingleton();

        try {
            Env::get_instance();
            $this->fail('DB_MODE=direct must be refused at boot');
        } catch (\Exception $e) {
            $this->assertStringContainsString('DB_MODE=direct was removed', $e->getMessage());
            $this->assertStringContainsString('DB_MODE=gateway', $e->getMessage());
            $this->assertStringContainsString('UPGRADE-17.md', $e->getMessage());
        }
    }

    public function test_db_mode_direct_is_refused_even_with_odd_casing_and_spaces(): void
    {
        $this->setEnv('DB_MODE', ' Direct ');
        $this->setEnv('DB_GATEWAY_URL', 'http://gateway:9000');
        $this->setEnv('DB_GATEWAY_PLATFORM', 'testplatform');
        $this->resetSingleton();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('DB_MODE=direct was removed');

        Env::get_instance();
    }

    public function test_removed_direct_connection_settings_are_no_longer_read(): void
    {
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $gone) {
            $this->assertFalse(property_exists(Env::class, $gone), "$gone belonged to DB_MODE=direct and must be gone");
        }
        $this->assertSame(['gateway', 'pgandroid'], Env::DB_MODES);
    }

    public function test_db_mode_pgandroid_boots_without_gateway_or_db_secrets(): void
    {
        $this->setEnv('DB_MODE', 'pgandroid');
        $this->unsetEnv('DB_GATEWAY_URL');
        $this->unsetEnv('DB_GATEWAY_PLATFORM');
        $this->resetSingleton();

        // Must NOT throw — pgandroid has no eager requirement at all (the
        // bridge is host-provided, validated lazily on first real call).
        $env = Env::get_instance();

        $this->assertSame('pgandroid', $env->DB_MODE);
    }

    public function test_unknown_db_mode_fails_loud_at_boot(): void
    {
        $this->setEnv('DB_MODE', 'bogus-mode');
        $this->resetSingleton();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches("/Invalid DB_MODE 'bogus-mode'.*gateway, pgandroid\\./");

        Env::get_instance();
    }
}
