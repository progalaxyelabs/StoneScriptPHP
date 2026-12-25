<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How a request ends when PHP itself gives up, each in a process of its own as only a real one can show. */
final class ExceptionHandlerFatalTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ssp-handler-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return iterable<string,array{string,string,string,string}> code, public message, cause, logged class */
    public static function endings(): iterable
    {
        $fatal = ['A fatal error occurred', 'FatalError'];
        yield 'memory' => ['$a = []; while (true) { $a[] = str_repeat("x", 100000); }', $fatal[0], 'Allowed memory size', $fatal[1]];
        yield 'time limit' => ['set_time_limit(1); while (true) { md5("x"); }', $fatal[0], 'Maximum execution time', $fatal[1]];
        yield 'compile error' => [
            'file_put_contents(__DIR__ . "/twice.php", "<?php class Twice {} class Twice {}"); require __DIR__ . "/twice.php";',
            $fatal[0],
            'Cannot redeclare class Twice',
            $fatal[1],
        ];
        yield 'uncaught exception' => ['throw new RuntimeException("internal");', 'An error occurred', 'internal', 'RuntimeException'];
    }

    /** register() runs twice here, as in an app that calls it although the bootstrap already did. */
    #[DataProvider('endings')]
    public function test_one_500_body_one_request_log_row_and_a_failing_exit_code(string $body, string $message, string $cause, string $class): void
    {
        file_put_contents("$this->dir/run.php", '<?php
            $_SERVER["REQUEST_METHOD"] = "GET";
            $_SERVER["REQUEST_URI"] = "/things";
            require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
            StoneScriptPHP\ExceptionHandler::getInstance()->register();
            StoneScriptPHP\ExceptionHandler::getInstance()->register();
            StoneScriptPHP\RequestLogging\RequestLogger::setWriteAdapter(static function (array $row): void {
                file_put_contents(__DIR__ . "/rows", json_encode($row) . "\n", FILE_APPEND);
            });
            StoneScriptPHP\RequestLogging\RequestLogger::arm([], microtime(true));
            ' . $body);
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', "$this->dir/run.php"],
            [1 => ['pipe', 'w'], 2 => ['file', "$this->dir/err", 'w']],
            $pipes,
            $this->dir,
            ['PATH' => getenv('PATH') ?: '/usr/bin', 'STONESCRIPTPHP_LOG_DIR' => $this->dir],
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $exit = proc_close($process);

        $response = json_decode($out, true);
        self::assertIsArray($response, "exactly one JSON body, got: $out");
        self::assertSame('error', $response['status']);
        self::assertSame($message, $response['message']);
        self::assertStringNotContainsString($cause, $out);
        if ($class === 'FatalError') {
            self::assertStringContainsString($cause, (string) file_get_contents("$this->dir/err"));
        }

        self::assertFileExists("$this->dir/rows");
        $rows = file("$this->dir/rows", FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $rows);
        $row = json_decode($rows[0], true);
        self::assertSame([500, 'GET', '/things'], [$row['status'], $row['method'], $row['path']]);
        self::assertSame($class, $row['error_class']);
        self::assertNotSame(0, $exit);
    }
}
