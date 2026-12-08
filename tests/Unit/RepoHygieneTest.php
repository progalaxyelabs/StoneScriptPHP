<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Release hygiene: composer.lock must stay tracked, in step with composer.json, and free of private URLs.
 * (16.1.2 shipped with the lock untracked; 16.2.1 restored it. This test keeps it from happening again.)
 */
final class RepoHygieneTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function test_composer_lock_exists_and_is_not_gitignored(): void
    {
        $this->assertFileExists($this->root . '/composer.lock');

        $ignored = array_map('trim', file($this->root . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: []);
        foreach (['composer.lock', '/composer.lock', '*.lock'] as $pattern) {
            $this->assertNotContains($pattern, $ignored, ".gitignore must not ignore composer.lock ($pattern)");
        }
    }

    public function test_composer_lock_is_tracked_by_git(): void
    {
        if (!is_dir($this->root . '/.git') && !is_file($this->root . '/.git')) {
            $this->markTestSkipped('Not a git checkout (e.g. an installed package).');
        }
        $out = [];
        $code = 0;
        exec('git -C ' . escapeshellarg($this->root) . ' rev-parse --is-inside-work-tree 2>&1', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('git cannot read this checkout (copied worktree or no git binary).');
        }
        $out = [];
        exec('git -C ' . escapeshellarg($this->root) . ' ls-files --error-unmatch composer.lock 2>&1', $out, $code);
        $this->assertSame(0, $code, 'composer.lock must be tracked by git: ' . implode(' ', $out));
    }

    public function test_composer_lock_content_hash_matches_composer_json(): void
    {
        $json = json_decode((string) file_get_contents($this->root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode((string) file_get_contents($this->root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

        // Same algorithm as Composer's Locker::getContentHash().
        $relevant = [];
        foreach (['name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide', 'minimum-stability',
                  'prefer-stable', 'repositories', 'extra'] as $key) {
            if (isset($json[$key])) {
                $relevant[$key] = $json[$key];
            }
        }
        if (isset($json['config']['platform'])) {
            $relevant['config']['platform'] = $json['config']['platform'];
        }
        ksort($relevant);

        $this->assertSame(
            md5(json_encode($relevant)),
            $lock['content-hash'],
            'composer.lock is out of date with composer.json: run `composer update --lock` and commit it.'
        );
    }

    public function test_composer_lock_has_no_private_or_local_urls(): void
    {
        $lock = (string) file_get_contents($this->root . '/composer.lock');
        foreach (['127.0.0.1', 'localhost', 'verdaccio', 'local-git', 'file://', '/ssd', '/home/', '"type": "path"'] as $needle) {
            $this->assertStringNotContainsString($needle, $lock, "composer.lock must only reference public sources ($needle)");
        }
    }
}
