<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Export;

use StoneScriptPHP\Export\CsvExporter;
use StoneScriptPHP\Export\ReportSpec;

/**
 * Builds the download ZIP on disk: every CSV is written page by page to a temporary file, so no dataset is ever held
 * in memory as a whole. {@see finish()} adds manifest.json and returns the path of the finished ZIP.
 */
final class TenantExportArchive
{
    /** Seconds after which a temporary file belongs to no running download. */
    public const ABANDONED_AFTER = 6 * 3600;

    private const CHUNK = 500;

    private readonly string $zipPath;
    private readonly \ZipArchive $zip;

    /** @var list<string> temporary CSV files, removed once the ZIP is written */
    private array $parts = [];

    /** @var array<string,int> file in the ZIP => data rows */
    private array $counts = [];

    public function __construct()
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension (ext-zip) is required for the data download');
        }
        $this->zipPath = self::temporaryFile();
        $this->zip = new \ZipArchive();
        if ($this->zip->open($this->zipPath, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the download archive');
        }
        // A memory or time-limit fatal skips every catch: the tenant's data must not stay behind on the server.
        register_shutdown_function($this->discard(...));
    }

    /** Files of a request that was killed outright (no shutdown handler ran). */
    public static function removeAbandoned(): void
    {
        foreach (glob(sys_get_temp_dir() . '/ssp_export_*') ?: [] as $path) {
            // Well beyond any export still running (time waiting on the database does not count against the limit).
            if ((int) @filemtime($path) < time() - self::ABANDONED_AFTER) {
                @unlink($path);
            }
        }
    }

    /**
     * @param list<array{key:string,label:string,type?:string,decimals?:int}> $columns
     * @param iterable<array<string,mixed>> $rows
     */
    public function csv(string $file, array $columns, iterable $rows): int
    {
        $this->assertFreeName($file);
        $spec = ReportSpec::fromArray([
            'version' => 1,
            'title' => $file,
            'columns' => array_map(static fn (array $c): array => $c + ['type' => 'text'], $columns),
        ]);
        $path = self::temporaryFile();
        $this->parts[] = $path;
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Could not write a temporary file');
        }
        $header = CsvExporter::render($spec, []);
        self::write($out, $header);
        $count = 0;
        $chunk = [];
        $flush = static function () use (&$chunk, $spec, $header, $out): void {
            self::write($out, substr(CsvExporter::render($spec, $chunk), strlen($header)));
            $chunk = [];
        };
        foreach ($rows as $row) {
            $chunk[] = $row;
            $count++;
            if (count($chunk) === self::CHUNK) {
                $flush();
            }
        }
        if ($chunk !== []) {
            $flush();
        }
        fclose($out);
        if (!$this->zip->addFile($path, $file)) {
            throw new \RuntimeException('Could not add a file to the download archive');
        }
        $this->counts[$file] = $count;
        return $count;
    }

    /** A file the platform rendered itself (a PDF, say). $rows is what the manifest reports for it. */
    public function file(string $file, string $content, int $rows = 0): void
    {
        $this->assertFreeName($file);
        if (!$this->zip->addFromString($file, $content)) {
            throw new \RuntimeException('Could not add a file to the download archive');
        }
        $this->counts[$file] = $rows;
    }

    public function totalRows(): int
    {
        return array_sum($this->counts);
    }

    public function fileCount(): int
    {
        return count($this->counts);
    }

    /** @param array<string,mixed> $about extra manifest fields (tenant id, ...) */
    public function finish(array $about, ?\DateTimeImmutable $at = null): string
    {
        $files = [];
        foreach ($this->counts as $file => $rows) {
            $files[] = ['file' => $file, 'rows' => $rows];
        }
        $this->zip->addFromString('manifest.json', json_encode(
            ['exported_at' => ($at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM)] + $about + ['files' => $files],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
        if (!$this->zip->close()) {
            throw new \RuntimeException('Could not finish the download archive');
        }
        $this->removeParts();
        return $this->zipPath;
    }

    /** Throw everything away after a failure. */
    public function discard(): void
    {
        // Nothing must be written by the ZipArchive destructor after the file is gone.
        try {
            @$this->zip->unchangeAll();
            @$this->zip->close();
        } catch (\ValueError) {
            // already closed, by finish() or by a close() that failed (disk full)
        }
        $this->removeParts();
        if (is_file($this->zipPath)) {
            @unlink($this->zipPath);
        }
    }

    private function assertFreeName(string $file): void
    {
        if (isset($this->counts[$file]) || $file === 'manifest.json') {
            throw new \InvalidArgumentException("Two files in the download have the name '$file'");
        }
    }

    private function removeParts(): void
    {
        foreach ($this->parts as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->parts = [];
    }

    /** @param resource $out */
    private static function write($out, string $data): void
    {
        if (fwrite($out, $data) !== strlen($data)) {
            throw new \RuntimeException('Could not write a temporary file (disk full?)');
        }
    }

    private static function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ssp_export_');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file');
        }
        return $path;
    }
}
