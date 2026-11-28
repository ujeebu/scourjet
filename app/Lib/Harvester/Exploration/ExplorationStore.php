<?php
namespace App\Lib\Harvester\Exploration;

/** File-backed per-job persistence for the ExplorationProfile (no DB needed). */
final class ExplorationStore
{
    public function __construct(private readonly string $path) {}

    public static function pathFor(string $job, string $dir): string
    {
        return rtrim($dir, '/') . '/' . $job . '.exploration.json';
    }

    public function load(): ExplorationProfile
    {
        if (!is_readable($this->path)) {
            return ExplorationProfile::empty();
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        return is_array($data) ? ExplorationProfile::fromArray($data) : ExplorationProfile::empty();
    }

    public function save(ExplorationProfile $profile): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents(
            $this->path,
            json_encode($profile->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
