<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Method signatures for the path shapes that must not change, and placeholder names
 * that cannot be used as TypeScript parameter names.
 */
final class ClientGeneratorPathParamSignaturesTest extends TestCase
{
    /** Arguments the generated methods declare themselves. */
    private const OWN_ARGUMENTS = ['data', 'params', 'options'];

    private const RESERVED_WORDS = [
        'arguments', 'await', 'break', 'case', 'catch', 'class', 'const', 'continue', 'debugger',
        'default', 'delete', 'do', 'else', 'enum', 'eval', 'export', 'extends', 'false', 'finally',
        'for', 'function', 'if', 'implements', 'import', 'in', 'instanceof', 'interface', 'let',
        'new', 'null', 'of', 'package', 'private', 'protected', 'public', 'return', 'static',
        'super', 'switch', 'this', 'throw', 'true', 'try', 'typeof', 'var', 'void', 'while',
        'with', 'yield',
    ];

    private string $tmp = '';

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

    public function test_tenant_route_with_one_item_id_takes_only_id(): void
    {
        $client = $this->generate(['GET' => [
            '/portal/tenant/{tenantId}/items/{id}' => $this->route('items'),
        ]]);

        $this->assertStringContainsString(
            "get: (id: string | number) =>\n      this.http.get<T.ApiResponse>(`\${this.t}/items/\${id}`),",
            $client
        );
    }

    public function test_single_placeholder_post_takes_id_then_data(): void
    {
        $client = $this->generate(['POST' => [
            '/portal/tenant/{tenantId}/items/{itemId}' => $this->route('items'),
        ]]);

        $this->assertStringContainsString(
            "update: (id: string | number, data?: T.ApiRequestBody) =>\n      this.http.post<T.ApiResponse>(`\${this.t}/items/\${id}`, data),",
            $client
        );
    }

    public function test_list_without_placeholders_takes_only_params(): void
    {
        $client = $this->generate(['GET' => [
            '/portal/tenant/{tenantId}/items' => $this->route('items'),
        ]]);

        $this->assertStringContainsString(
            "list: (params?: HttpParams) =>\n      this.http.get<T.ApiResponse>(`\${this.t}/items`, params),",
            $client
        );
    }

    public function test_public_single_id_get_passes_undefined_before_token_mode(): void
    {
        $client = $this->generate(['GET' => [
            '/portal/catalog/{id}' => $this->route('catalog') + ['access' => 'public'],
        ]]);

        $this->assertStringContainsString(
            "get: (id: string | number) =>\n      this.http.get<T.ApiResponse>(`/portal/catalog/\${id}`, undefined, { tokenMode: 'public' }),",
            $client
        );
    }

    public function test_nested_get_passes_params_then_options(): void
    {
        $client = $this->generate(['GET' => [
            '/portal/tenant/{tenantId}/orders/{orderId}/lines/{lineId}' => $this->route('orders') + ['client_timeout_ms' => 5000],
        ]]);

        $this->assertStringContainsString(
            "lines: (orderId: string | number, lineId: string | number, params?: HttpParams) =>\n"
            . '      this.http.get<T.ApiResponse>(`${this.t}/orders/${orderId}/lines/${lineId}`, params, { timeoutMs: 5000 }),',
            $client
        );
    }

    public function test_placeholders_named_like_arguments_or_reserved_words_are_prefixed(): void
    {
        $words = array_merge(self::OWN_ARGUMENTS, self::RESERVED_WORDS);
        $path = '/portal/tenant/{tenantId}/probe/' . implode('/', array_map(static fn(string $w): string => "{{$w}}", $words));
        $expected = array_map(static fn(string $w): string => 'p_' . $w, $words);

        $client = $this->generate([
            'GET' => [$path => $this->route('probe') + ['client_timeout_ms' => 5000]],
            'POST' => [$path => $this->route('probe')],
        ]);

        $signatures = $this->groupSignatures($client);
        $this->assertSame(
            [
                array_merge($expected, ['params']),
                array_merge($expected, ['data']),
            ],
            $signatures
        );
        foreach ($signatures as $names) {
            $this->assertSame(array_values(array_unique($names)), $names, 'duplicate parameter name in the emitted TS');
        }
        $url = '`${this.t}/probe/' . implode('/', array_map(static fn(string $n): string => '${' . $n . '}', $expected)) . '`';
        $this->assertSame(2, substr_count($client, $url));
    }

    public function test_prefixed_name_does_not_collide_with_a_placeholder_already_so_named(): void
    {
        $client = $this->generate(['POST' => [
            '/portal/tenant/{tenantId}/probe/{p_data}/{data}' => $this->route('probe'),
        ]]);

        $this->assertSame([['p_data', 'p_data2', 'data']], $this->groupSignatures($client));
        $this->assertStringContainsString('`${this.t}/probe/${p_data}/${p_data2}`', $client);
    }

    public function test_collision_is_resolved_in_path_order_when_reversed(): void
    {
        $client = $this->generate(['POST' => [
            '/portal/tenant/{tenantId}/probe/{data}/{p_data}' => $this->route('probe'),
        ]]);

        $this->assertSame([['p_data', 'p_data2', 'data']], $this->groupSignatures($client));
        $this->assertStringContainsString('`${this.t}/probe/${p_data}/${p_data2}`', $client);
    }

    /** @return array{handler: string, service: string, group: string} */
    private function route(string $group): array
    {
        return ['handler' => 'SampleRoute', 'service' => 'portal', 'group' => $group];
    }

    /**
     * Parameter names of every group method (the escape hatches are class methods, not arrows).
     *
     * @return list<list<string>>
     */
    private function groupSignatures(string $client): array
    {
        preg_match_all('/^    \w+: \((.*)\) =>$/m', $client, $m);

        return array_map(
            static fn(string $signature): array => array_map(
                static fn(string $param): string => rtrim(trim(explode(':', $param, 2)[0]), '?'),
                explode(', ', $signature)
            ),
            $m[1]
        );
    }

    private function generate(array $routes): string
    {
        $this->tmp = sys_get_temp_dir() . '/ssp-signatures-' . uniqid();
        mkdir($this->tmp . '/src/config', 0755, true);
        file_put_contents($this->tmp . '/src/config/routes.php', '<?php return ' . var_export($routes, true) . ";\n");

        $root = realpath(__DIR__ . '/../..');
        $wrapper = $this->tmp . '/wrap.php';
        $args = var_export(['generator', 'portal', '--output=' . $this->tmp . '/out', '--tenancy=T3'], true);
        file_put_contents($wrapper, "<?php\n"
            . "define('ROOT_PATH','{$this->tmp}/'); define('SRC_PATH','{$this->tmp}/src/'); define('CONFIG_PATH','{$this->tmp}/src/config/'); define('DEBUG_MODE',1); define('INDEX_START_TIME',microtime(true));\n"
            . "require_once '$root/vendor/autoload.php';\n"
            . "\$argv = $args; \$_SERVER['argv'] = \$argv; \$_SERVER['argc'] = count(\$argv);\n"
            . "require '$root/cli/generate-client.php';\n");
        exec(PHP_BINARY . ' ' . escapeshellarg($wrapper) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        return (string) file_get_contents($this->tmp . '/out/portal/src/client.ts');
    }
}
