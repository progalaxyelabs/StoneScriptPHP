<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Analytics\TrackThrottle;

final class TrackThrottleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ssp-track-throttle-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testBlocksAfterTheLimitWithinOneMinute(): void
    {
        $t = 1_800_000_000;
        for ($i = 1; $i <= 3; $i++) {
            $this->assertTrue(TrackThrottle::allow('203.0.113.9', 3, $this->dir, $t), "request $i");
        }
        $this->assertFalse(TrackThrottle::allow('203.0.113.9', 3, $this->dir, $t));
        $this->assertFalse(TrackThrottle::allow('203.0.113.9', 3, $this->dir, $t + 30));
    }

    public function testLimitIsHeldAcrossSeparateCallsLikeSeparateRequests(): void
    {
        // The old RateLimiter lost its history with each new object, so a fresh call always passed. This must not.
        $t = 1_800_000_000;
        $allowed = 0;
        for ($i = 0; $i < 10; $i++) {
            $allowed += TrackThrottle::allow('198.51.100.7', 4, $this->dir, $t) ? 1 : 0;
        }
        $this->assertSame(4, $allowed);
    }

    public function testNextMinuteStartsFreshAndClientsAreIndependent(): void
    {
        $t = 1_800_000_000;
        TrackThrottle::allow('a', 1, $this->dir, $t);
        $this->assertFalse(TrackThrottle::allow('a', 1, $this->dir, $t));
        $this->assertTrue(TrackThrottle::allow('b', 1, $this->dir, $t));
        $this->assertTrue(TrackThrottle::allow('a', 1, $this->dir, $t + 60));
    }

    public function testSweepRemovesOldMinutesOnly(): void
    {
        $t = 1_800_000_000;
        TrackThrottle::allow('a', 5, $this->dir, $t);
        TrackThrottle::allow('a', 5, $this->dir, $t + 600);
        TrackThrottle::sweep($this->dir, intdiv($t + 600, 60));
        $left = glob($this->dir . '/*.cnt') ?: [];
        $this->assertCount(1, $left);
        $this->assertStringEndsWith('-' . intdiv($t + 600, 60) . '.cnt', $left[0]);
    }

    public function testFailsOpenWhenTheDirectoryCannotBeCreated(): void
    {
        $this->assertTrue(TrackThrottle::allow('a', 1, '/proc/ssp-no-such/dir', 1_800_000_000));
        $this->assertTrue(TrackThrottle::allow('a', 1, '/proc/ssp-no-such/dir', 1_800_000_000));
    }

    public function testClientKeyNeverAppearsInAFileName(): void
    {
        TrackThrottle::allow('203.0.113.9', 5, $this->dir, 1_800_000_000);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            $this->assertStringNotContainsString('203.0.113', $f);
        }
    }
}
