<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Repository\CorruptRecordException;

/**
 * Crash-safe JSON file I/O for the file repositories.
 *
 * write() puts the bytes in a temp file in the same directory, then rename()s it over the
 * target: a reader sees the old file or the new one, never a half-written one, and a worker
 * killed mid-write (Pause SIGKILLs workers) leaves the previous version intact. The temp name
 * is dot-prefixed and ends in .tmp, so the repositories' *.json globs never pick it up.
 */
final class AtomicFile
{
    public static function write(string $path, string $data): void
    {
        $dir = dirname($path);
        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Could not write {$path}");
        }
    }

    /** JSON-encode $value and write it atomically; $flags are added to json_encode's (JSON_PRETTY_PRINT). */
    public static function writeJson(string $path, mixed $value, int $flags = 0): void
    {
        self::write($path, (string) json_encode($value, JSON_PRETTY_PRINT | $flags));
    }

    /**
     * Decode a JSON object file. Throws CorruptRecordException (a RuntimeException) when the
     * file is unreadable or does not hold a JSON object, so callers never feed null to fromArray.
     *
     * @return array<string,mixed>
     */
    public static function readJson(string $path): array
    {
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            throw new CorruptRecordException("Unreadable or corrupt record file: {$path}");
        }
        return $data;
    }

    /**
     * Decode every file matching $pattern with $build, skipping (and logging) any file that is
     * unreadable, corrupt or rejected by $build — one bad file must not break a whole listing.
     *
     * @template T
     * @param callable(array):T $build
     * @param ?callable(string):array $read how a file is read (a test counts the reads); readJson by default
     * @return list<T>
     */
    public static function readAll(string $pattern, callable $build, ?callable $read = null): array
    {
        $out = [];
        foreach (glob($pattern) ?: [] as $f) {
            try {
                $out[] = $build($read !== null ? $read($f) : self::readJson($f));
            } catch (\Throwable $e) {
                error_log('SJ skipped unreadable record ' . $f . ': ' . $e->getMessage());
            }
        }
        return $out;
    }
}
