<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\Run;
use App\Lib\Harvester\Repository\RunRepository;

final class FileRunRepository implements RunRepository
{
    /** @param ?\Closure(string): array $read how a run file is read (a test counts the reads); AtomicFile::readJson by default */
    public function __construct(private readonly string $baseDir, private readonly ?\Closure $read = null)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    public function save(Run $r): void
    {
        AtomicFile::writeJson($this->baseDir . '/' . $r->id . '.json', $r->toArray());
    }

    public function find(string $id): ?Run
    {
        $f = $this->baseDir . '/' . $id . '.json';
        return is_file($f) ? Run::fromArray($this->readFile($f)) : null;
    }

    public function forDataset(string $datasetId): array
    {
        $out = array_values(array_filter($this->all(), static fn(Run $r) => $r->datasetId === $datasetId));
        usort($out, self::newestFirst(...));
        return $out;
    }

    public function byDataset(): array
    {
        $out = [];
        foreach ($this->all() as $r) { $out[$r->datasetId][] = $r; }
        return array_map(static function (array $runs): array { usort($runs, self::newestFirst(...)); return $runs; }, $out);
    }

    /**
     * Newest first: callers (Run tab's $runs[0], reviewCycle) treat [0] as the latest run. Cycle is strictly monotonic per
     * dataset, so it orders runs reliably; startedAt breaks ties. glob() order is arbitrary and must not be relied on.
     */
    private static function newestFirst(Run $a, Run $b): int
    {
        return [$b->cycle, (string) $b->startedAt] <=> [$a->cycle, (string) $a->startedAt];
    }

    /** @return list<Run> every run in the folder, in no order */
    private function all(): array
    {
        return AtomicFile::readAll($this->baseDir . '/*.json', static fn(array $a) => Run::fromArray($a), $this->read);
    }

    private function readFile(string $f): array
    {
        return $this->read !== null ? ($this->read)($f) : AtomicFile::readJson($f);
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) { return; }
        $f = $this->baseDir . '/' . $id . '.json';
        if (is_file($f)) { @unlink($f); }
    }
}
