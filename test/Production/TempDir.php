<?php

namespace App\Test\Production;

/**
 * A test's own directory under the temp directory: made with a fixed prefix and a random name,
 * and removed only when its path is exactly such a directory (never a parent, never a link).
 */
final class TempDir
{
    public static function make(string $prefix): string
    {
        $d = rtrim(sys_get_temp_dir(), '/') . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($d, 0700, true);
        return $d;
    }

    public static function remove(string $dir, string $prefix): void
    {
        $base = (string) realpath(sys_get_temp_dir());
        $real = realpath($dir);
        if ($real === false || is_link($dir) || !preg_match('#^' . preg_quote($base . '/' . $prefix, '#') . '[a-f0-9]{12}$#', $real)) {
            return;   // not one this class made: left alone
        }
        self::clear($real);
    }

    private static function clear(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') { continue; }
            $p = $dir . '/' . $item;
            is_dir($p) && !is_link($p) ? self::clear($p) : unlink($p);
        }
        rmdir($dir);
    }
}
