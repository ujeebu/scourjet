<?php
namespace App\Test\Support;

/**
 * A fresh temp directory no other process can be given. uniqid() is the clock in microseconds:
 * unique within one process only, so two phpunit runs side by side (a gate and a second suite)
 * can draw the same name, share the directory, and one's tearDown deletes the other's records.
 * A random name, created with a plain mkdir that fails when the name is taken.
 */
final class TestDir
{
    public static function make(string $prefix): string
    {
        for ($try = 0; $try < 5; $try++) {
            $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));
            if (@mkdir($dir, 0777)) { return $dir; }
        }
        throw new \RuntimeException('Could not create a fresh temp directory for ' . $prefix);
    }

    /**
     * Deletes a directory make() gave for this prefix (anything else is left alone). A browser's
     * helper processes can still write to its profile for a moment after the browser itself has
     * exited, so a delete that leaves the directory behind is tried again, for up to 15 s.
     */
    public static function remove(string $dir, string $prefix): void
    {
        if (!preg_match('#^' . preg_quote(sys_get_temp_dir() . '/' . $prefix, '#') . '[0-9a-f]{16}$#', $dir)) { return; }
        $deadline = microtime(true) + 15;
        while (is_dir($dir)) {
            exec('rm -rf ' . escapeshellarg($dir) . ' 2>/dev/null');
            if (!is_dir($dir) || microtime(true) > $deadline) { return; }
            usleep(100000);
        }
    }
}
