<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Repository\CancellationStore;

final class FileCancellationStore implements CancellationStore
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir)) {
            mkdir($this->baseDir, 0777, true);
        }
    }

    public function isCancelled(string $runId): bool
    {
        return is_file($this->flagPath($runId));
    }

    public function cancel(string $runId): void
    {
        file_put_contents($this->flagPath($runId), '1');
    }

    public function clear(string $runId): void
    {
        $path = $this->flagPath($runId);
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function flagPath(string $runId): string
    {
        return $this->baseDir . '/' . $runId . '.cancel';
    }
}
