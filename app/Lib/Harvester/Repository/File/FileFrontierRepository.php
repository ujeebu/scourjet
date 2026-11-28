<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Repository\LockOrder;

/**
 * Each dataset's search frontier in its own file, `<dir>/<datasetId>.json`, apart from the
 * dataset record: an engine step that saves the frontier never rewrites dataset.json, so it
 * can't clobber the search state or a user's edit (nor be clobbered by them).
 *
 * update() is a read-modify-write under the file's own flock, written atomically. Without a
 * directory the frontiers are kept in memory (one service object's lifetime; tests).
 */
final class FileFrontierRepository
{
    /** @var array<string, array> in-memory frontiers (no directory) */
    private array $memory = [];

    public function __construct(private readonly ?string $dir = null)
    {
        if ($this->dir !== null && !is_dir($this->dir)) { @mkdir($this->dir, 0777, true); }
    }

    /** The stored frontier, or null when there is none. */
    public function find(string $datasetId): ?array
    {
        if ($this->dir === null) {
            return $this->memory[$datasetId] ?? null;
        }
        $f = $this->path($datasetId);
        if (!is_file($f)) { return null; }
        try {
            return AtomicFile::readJson($f);
        } catch (\RuntimeException) {
            return null;   // a corrupt frontier only costs the walk position: start over
        }
    }

    /**
     * Read-modify-write under the frontier's lock: $change gets the stored frontier ([] when
     * none) and returns the one to store, or null to leave it as it is.
     *
     * @param callable(array):?array $change
     */
    public function update(string $datasetId, callable $change): void
    {
        LockOrder::beforeTaking('frontier');
        if ($this->dir === null) {
            $next = $change($this->memory[$datasetId] ?? []);
            if ($next !== null) { $this->memory[$datasetId] = $next; }
            return;
        }
        $h = fopen($this->path($datasetId) . '.lock', 'ce');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new \RuntimeException("Could not lock the frontier of dataset: {$datasetId}");
        }
        try {
            $next = $change($this->find($datasetId) ?? []);
            if ($next !== null) { AtomicFile::writeJson($this->path($datasetId), $next); }
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    public function delete(string $datasetId): void
    {
        unset($this->memory[$datasetId]);
        if ($this->dir === null) { return; }
        foreach ([$this->path($datasetId), $this->path($datasetId) . '.lock'] as $f) {
            if (is_file($f)) { @unlink($f); }
        }
    }

    private function path(string $datasetId): string
    {
        return $this->dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $datasetId) . '.json';
    }
}
