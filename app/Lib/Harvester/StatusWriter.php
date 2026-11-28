<?php
namespace App\Lib\Harvester;

use App\Lib\Clock;

/** Writes/reads a run's live status as JSON (atomic write) for a status command to display. */
final class StatusWriter
{
    public function __construct(private readonly string $path) {}

    public static function pathFor(string $job, string $dir): string
    {
        return rtrim($dir, '/') . '/' . $job . '.status.json';
    }

    /** @param array<string,mixed> $status */
    public function write(array $status): void
    {
        $status['updated_at'] = Clock::now();
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $this->path . '.tmp';
        file_put_contents($tmp, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @rename($tmp, $this->path);
    }

    /** @return array<string,mixed>|null */
    public static function read(string $path): ?array
    {
        if (!is_readable($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : null;
    }
}
