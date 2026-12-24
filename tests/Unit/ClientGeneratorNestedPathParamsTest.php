<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Nested routes (/shop/{storeId}/orders/{orderId}/...) must get ONE
 * TypeScript parameter per path segment. The generator used to emit ${id} for every
 * placeholder, so the URL carried the same value in each slot.
 */
final class ClientGeneratorNestedPathParamsTest extends TestCase
{
    private string $tmp;
    private string $client;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/ssp-nested-' . uniqid();
        mkdir($this->tmp . '/src/config', 0755, true);
        $routes = [
            'GET' => [
                '/student/institute/{centreId}/{studentId}/exam/{examId}' => ['handler' => 'A', 'service' => 'student', 'group' => 'exams'],
                '/student/items/{id}' => ['handler' => 'B', 'service' => 'student', 'group' => 'items'],
                '/student/pairs/{id}/x/{id}' => ['handler' => 'C', 'service' => 'student', 'group' => 'pairs'],
            ],
            'POST' => [
                '/student/institute/{centreId}/{studentId}/start' => ['handler' => 'D', 'service' => 'student', 'group' => 'exams'],
            ],
        ];
        file_put_contents($this->tmp . '/src/config/routes.php', '<?php return ' . var_export($routes, true) . ";\n");

        $root = realpath(__DIR__ . '/../..');
        $wrapper = $this->tmp . '/wrap.php';
        $args = var_export(['generator', 'student', '--output=' . $this->tmp . '/out', '--tenancy=T2'], true);
        file_put_contents($wrapper, "<?php\n"
            . "define('ROOT_PATH','{$this->tmp}/'); define('SRC_PATH','{$this->tmp}/src/'); define('CONFIG_PATH','{$this->tmp}/src/config/'); define('DEBUG_MODE',1); define('INDEX_START_TIME',microtime(true));\n"
            . "require_once '$root/vendor/autoload.php';\n"
            . "\$argv = $args; \$_SERVER['argv'] = \$argv; \$_SERVER['argc'] = count(\$argv);\n"
            . "require '$root/cli/generate-client.php';\n");
        exec(PHP_BINARY . ' ' . escapeshellarg($wrapper) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->client = (string) file_get_contents($this->tmp . '/out/student/src/client.ts');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->tmp);
        }
    }

    public function test_nested_get_has_one_parameter_per_segment(): void
    {
        $this->assertStringContainsString('(centreId: string | number, studentId: string | number, examId: string | number, params?: HttpParams)', $this->client);
        $this->assertStringContainsString('/student/institute/${centreId}/${studentId}/exam/${examId}', $this->client);
    }

    public function test_nested_post_keeps_data_after_the_ids(): void
    {
        $this->assertStringContainsString('(centreId: string | number, studentId: string | number, data?:', $this->client);
        $this->assertStringContainsString('/student/institute/${centreId}/${studentId}/start', $this->client);
    }

    public function test_single_placeholder_still_uses_id(): void
    {
        $this->assertStringContainsString('(id: string | number)', $this->client);
        $this->assertStringContainsString('/student/items/${id}', $this->client);
    }

    public function test_duplicate_placeholder_names_are_made_unique(): void
    {
        $this->assertStringContainsString('(id: string | number, id2: string | number, params?: HttpParams)', $this->client);
        $this->assertStringContainsString('/student/pairs/${id}/x/${id2}', $this->client);
    }
}
