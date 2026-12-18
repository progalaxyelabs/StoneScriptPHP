<?php

declare(strict_types=1);

namespace StoneScriptPHP\Analytics;

/**
 * Per-client request limit for the public `/track` endpoint that really holds across requests and PHP-FPM workers.
 *
 * `Security\RateLimiter` keeps its history in the object, and a new object is built per request, so it never limits
 * anything there. This keeps one small counter file per (client, minute) in a directory, locked while it is updated, so
 * every worker sees the same count. Old minutes are removed now and then. Needs no APCu or Redis.
 *
 * It fails OPEN: if the directory cannot be written the request is allowed, because analytics must never break an app.
 */
final class TrackThrottle
{
    /**
     * @param string      $client  stable client key (the IP address); only its hash touches the disk
     * @param int         $limit   most requests allowed in one minute
     * @param string|null $dir     counter directory; null = a folder in the system temp dir
     * @param int|null    $now     unix time (tests)
     */
    public static function allow(string $client, int $limit, ?string $dir = null, ?int $now = null): bool
    {
        $now ??= time();
        $dir ??= rtrim(sys_get_temp_dir(), '/') . '/ssp-track-throttle';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return true;
        }
        $minute = intdiv($now, 60);
        $file = $dir . '/' . substr(hash('sha256', $client), 0, 24) . '-' . $minute . '.cnt';
        $h = @fopen($file, 'c+');
        if ($h === false) {
            return true;
        }
        try {
            if (!flock($h, LOCK_EX)) {
                return true;
            }
            $count = (int) stream_get_contents($h) + 1;
            rewind($h);
            ftruncate($h, 0);
            fwrite($h, (string) $count);
            fflush($h);
            flock($h, LOCK_UN);
        } finally {
            fclose($h);
        }
        if (random_int(1, 200) === 1) {
            self::sweep($dir, $minute);
        }
        return $count <= $limit;
    }

    /** Remove counter files older than two minutes. */
    public static function sweep(string $dir, int $currentMinute): void
    {
        foreach (glob($dir . '/*.cnt') ?: [] as $f) {
            if (preg_match('/-(\d+)\.cnt$/', $f, $m) === 1 && (int) $m[1] < $currentMinute - 2) {
                @unlink($f);
            }
        }
    }
}
