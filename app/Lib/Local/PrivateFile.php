<?php
namespace App\Lib\Local;

/**
 * Files only their owner may read: the gate's state (the password hash, the setup token's hash, the sessions), the app key
 * and the settings that hold provider keys. The code that writes a secret sets its mode itself, never the umask it was
 * started with: the directory is made 700, and each file is written to a temporary name created 600 (under umask 077, so
 * not even the temporary file is ever wider), flushed to disk, then renamed into place.
 *
 * update() reads and changes a JSON document under an exclusive lock on a separate, stable lock file (the document is
 * replaced by rename, so locking the document itself would lock an inode that is about to go away). A document that
 * exists but cannot be read throws: the gate fails closed on it.
 */
final class PrivateFile
{
    /** Writes $data to $path, mode 600. $onlyIfAbsent: leaves a file that is already there (two processes making it at once: the first wins). */
    public static function write(string $path, string $data, bool $onlyIfAbsent = false): void
    {
        self::dir(dirname($path));
        $old = umask(0077);
        try {
            $tmp = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $h = @fopen($tmp, 'xb');
            $ok = $h !== false && @fwrite($h, $data) === strlen($data) && @fflush($h) && @fsync($h);
            if ($h !== false) { @fclose($h); }
            if ($ok) { @chmod($tmp, 0600); }
            if ($ok && $onlyIfAbsent) {
                $ok = @link($tmp, $path) || is_file($path);
                @unlink($tmp);
            } elseif ($ok) {
                $ok = @rename($tmp, $path);
            }
            if (!$ok) {
                @unlink($tmp);
                throw new \RuntimeException('Could not write ' . basename($path));
            }
        } finally {
            umask($old);
        }
    }

    /** Makes $dir (and its parents) mode 700 when it is missing; tightens it to 700 when it is ours and wider. */
    public static function dir(string $dir): void
    {
        if (!is_dir($dir)) {
            $old = umask(0077);
            try {
                if (!@mkdir($dir, 0700, true) && !is_dir($dir)) { throw new \RuntimeException('Cannot make the directory ' . basename($dir)); }
            } finally {
                umask($old);
            }
        }
        if (function_exists('posix_geteuid') && @fileowner($dir) === posix_geteuid() && (fileperms($dir) & 0o077) !== 0) { @chmod($dir, 0700); }
    }

    /** @return array<mixed> the JSON document at $path ([] when there is none) @throws \RuntimeException when it is there but unreadable */
    public static function readJson(string $path): array
    {
        clearstatcache(true, $path);
        if (!is_file($path)) { return []; }
        $raw = @file_get_contents($path);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($d)) { throw new \RuntimeException('Unreadable record ' . basename($path)); }
        return $d;
    }

    /**
     * Applies $change to the document under the lock and saves what it returns (mode 600). $change may throw to save nothing.
     * @param callable(array<mixed>): array<mixed> $change @return array<mixed> the saved document
     */
    public static function update(string $path, callable $change): array
    {
        self::dir(dirname($path));
        $old = umask(0077);
        $lock = @fopen($path . '.lock', 'c');
        umask($old);
        if ($lock === false) { throw new \RuntimeException('Cannot lock ' . basename($path)); }
        try {
            flock($lock, LOCK_EX);
            $next = $change(self::readJson($path));
            self::write($path, json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return $next;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
