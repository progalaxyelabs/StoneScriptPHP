<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Second check in every layer: every SQL function the framework ships declares
 * (p_actor UUID, p_scope TEXT) as its first two parameters and its first statement asserts the actor
 * for the ONE scope the function handles ('system', 'service' or 'user'). A function whose name starts
 * with `_` is a helper: it handles 'helper' (any scope its caller passed), and the gateway never lets it
 * be an entry point. A function that is not a helper may call only helpers, and passes (p_actor, p_scope)
 * on unchanged. A function that skips any of this fails the build.
 */
final class SqlFunctionActorContractTest extends TestCase
{
    /** Functions that ARE the check, or that run only inside another already-checked function or a trigger. */
    private const EXEMPT = [
        'framework_assert_actor',
        'auth_assert_actor',
    ];

    /** @return list<string> */
    private static function files(): array
    {
        $root = dirname(__DIR__, 2) . '/src';
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = $f->getPathname();
            if (str_contains($p, '/functions/') && preg_match('/\.pgsql(\.template)?$/', $p)) {
                $out[] = $p;
            }
        }
        sort($out);
        return $out;
    }

    /** @return array<string, array{0:string}> */
    public static function functionFiles(): array
    {
        $cases = [];
        foreach (self::files() as $f) {
            $cases[substr($f, strlen(dirname(__DIR__, 2)) + 1)] = [$f];
        }
        return $cases;
    }

    public function testThereAreFunctionsToCheck(): void
    {
        $this->assertGreaterThan(100, count(self::files()));
    }

    /** @dataProvider functionFiles */
    public function testFunctionTakesTheActorFirstAndAssertsItFirst(string $file): void
    {
        $sql = (string) file_get_contents($file);
        // SQL fragments spliced into purge_expired_deletions: no CREATE FUNCTION of their own.
        if (str_contains(basename($file), '_purge_table_block')) {
            $this->assertStringNotContainsString('CREATE OR REPLACE FUNCTION', $sql);
            return;
        }
        if (!preg_match_all('/CREATE\s+OR\s+REPLACE\s+FUNCTION\s+([A-Za-z0-9_.\x22]+)\s*\(\s*(.*?)\)\s*(RETURNS|LANGUAGE)/is', $sql, $m, PREG_SET_ORDER)) {
            $this->fail("no function found in $file");
        }
        foreach ($m as $fn) {
            $name = trim($fn[1], '"');
            // A trigger function takes no parameters and runs only as the table's own trigger.
            $isTrigger = (bool) preg_match('/CREATE\s+OR\s+REPLACE\s+FUNCTION\s+' . preg_quote($fn[1], '/') . '\s*\(.*?\)\s*RETURNS\s+TRIGGER\b/is', $sql);
            if (in_array($name, self::EXEMPT, true) || $isTrigger) {
                $this->addToAssertionCount(1);
                continue;
            }
            $params = preg_split('/\s*,\s*(?![^()]*\))/', trim($fn[2]));
            $this->assertMatchesRegularExpression('/^p_actor\s+UUID\b/i', $params[0] ?? '', "$name: first parameter must be p_actor UUID");
            $this->assertMatchesRegularExpression('/^p_scope\s+TEXT\b/i', $params[1] ?? '', "$name: second parameter must be p_scope TEXT");
            $this->assertDoesNotMatchRegularExpression('/\bDEFAULT\b/i', ($params[0] ?? '') . ($params[1] ?? ''), "$name: actor parameters have no default");
            $this->assertMatchesRegularExpression('/LANGUAGE\s+plpgsql/i', $sql, "$name: must be plpgsql so it can assert first");

            $body = substr($sql, strpos($sql, $fn[0]) + strlen($fn[0]));
            // The function's FIRST BEGIN, then (optionally one nested BEGIN for an either/or check) the assert.
            preg_match('/\bBEGIN\b/i', $body, $bm, PREG_OFFSET_CAPTURE);
            $fromBegin = isset($bm[0]) ? substr($body, $bm[0][1]) : '';
            $this->assertMatchesRegularExpression(
                '/^BEGIN\s*(?:--[^\n]*\n\s*)*(?:BEGIN\s*(?:--[^\n]*\n\s*)*)?PERFORM\s+(framework_assert_actor|auth_assert_actor)\s*\(\s*p_actor\s*,\s*p_scope\s*,\s*\'(system|service|user|helper)\'/i',
                $fromBegin,
                "$name: first statement must be PERFORM framework_assert_actor(p_actor, p_scope, '<system|service|user|helper>', ...)"
            );
            preg_match('/PERFORM\s+\w+\s*\(\s*p_actor\s*,\s*p_scope\s*,\s*\'(\w+)\'/i', $fromBegin, $hm);
            $handles = $hm[1] ?? '';
            $isHelper = str_starts_with($name, '_');
            // this function's own body only: a file may hold several functions
            if (preg_match('/\$[A-Za-z_]*\$\s*(?:LANGUAGE\s+\w+\s*)?;/', $fromBegin, $endm, PREG_OFFSET_CAPTURE)) {
                $fromBegin = substr($fromBegin, 0, $endm[0][1]);
            }
            // calls are looked for in code only: comments and string literals may name any function
            $fromBegin = (string) preg_replace("/--[^\n]*/", '', $fromBegin);
            $fromBegin = (string) preg_replace("/'(?:[^']|'')*'/s", "''", $fromBegin);
            // a table or relation named like a helper (`INSERT INTO _t (`) is not a call
            $fromBegin = (string) preg_replace('/\b(INTO|FROM|JOIN|UPDATE|TABLE|EXISTS)\s+(_[a-z0-9_]+)/i', '$1 relation', $fromBegin);
            $this->assertSame($isHelper, $handles === 'helper', $isHelper ? "$name: a `_` function handles 'helper'" : "$name: only a `_` function may handle 'helper'");
            if (!$isHelper) {
                // a scoped function calls only helpers
                foreach (self::scopedNames() as $other) {
                    if ($other === $name) {
                        continue;
                    }
                    $this->assertDoesNotMatchRegularExpression('/(?<![\w.])' . preg_quote($other, '/') . '\s*\(/', $fromBegin, "$name: calls the non-helper function $other (only `_` helpers may be called)");
                }
            }
            // calls to helpers pass the actor and the scope on unchanged, never a literal scope
            if (preg_match_all('/(?<![\w.])(_[a-z0-9_]+)\s*\(\s*([^,)]*),\s*([^,)]*)/i', $fromBegin, $calls, PREG_SET_ORDER)) {
                foreach ($calls as $c) {
                    $this->assertSame('p_actor', trim($c[2]), "$name: call to {$c[1]} must pass p_actor first");
                    $this->assertSame('p_scope', trim($c[3]), "$name: call to {$c[1]} must pass p_scope second (never a literal scope)");
                }
            }
        }
    }

    /** @var list<string>|null */
    private static ?array $scoped = null;

    /** Names of every shipped function that is not a helper and not the check itself. @return list<string> */
    private static function scopedNames(): array
    {
        if (self::$scoped === null) {
            $names = [];
            foreach (self::files() as $f) {
                if (preg_match_all('/CREATE\s+OR\s+REPLACE\s+FUNCTION\s+([a-z0-9][A-Za-z0-9_]*)\s*\(/i', (string) file_get_contents($f), $mm)) {
                    foreach ($mm[1] as $n) {
                        if (!in_array($n, self::EXEMPT, true)) {
                            $names[$n] = true;
                        }
                    }
                }
            }
            self::$scoped = array_keys($names);
        }
        return self::$scoped;
    }
}
