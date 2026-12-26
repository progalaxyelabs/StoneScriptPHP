<?php

declare(strict_types=1);

namespace StoneScriptPHP\Support;

/**
 * A directory only the current OS user can read or write (0700), under a shared base such as the system temp dir.
 *
 * Anything the framework later TRUSTS (signing keys, the turned-off identity list) must never be read from a predictable
 * path in a shared directory: another local user could create that file first. Several APIs on one server, each with its
 * own OS user, share one /tmp.
 *
 * @since 17.9.0
 */
final class PrivateDir
{
    /** The directory `<base>/<prefix><uid>`, created when missing; null when it is not ours or cannot be made private. */
    public static function under(string $base, string $prefix): ?string
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : (int) (getmyuid() ?: 0);
        $dir = rtrim($base, '/') . '/' . $prefix . $uid;
        if (is_link($dir)) {
            return null;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            return null;
        }
        $owner = @fileowner($dir);
        $perms = @fileperms($dir);
        if ($owner === false || $perms === false || $owner !== $uid) {
            return null;
        }
        if (($perms & 0077) !== 0 && !@chmod($dir, 0700)) {
            return null;
        }
        return $dir;
    }

    /**
     * Where trusted auth data is cached: the directory the caller configured, else a private one in the system temp dir.
     * Null = no safe place, so the caller must work without a file cache.
     */
    public static function forAuthCache(?string $configured = null): ?string
    {
        if ($configured !== null && $configured !== '') {
            return rtrim($configured, '/');
        }
        $dir = self::under(sys_get_temp_dir(), 'ssp-auth-');
        if ($dir === null) {
            log_error('PrivateDir: no private directory in ' . sys_get_temp_dir()
                . ' for the auth cache (someone else owns ssp-auth-<uid>?); every request now asks the auth service.');
        }
        return $dir;
    }
}
