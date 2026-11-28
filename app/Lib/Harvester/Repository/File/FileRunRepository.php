<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\Run;
use App\Lib\Harvester\Repository\RunRepository;

final class FileRunRepository implements RunRepository
{
    public function __construct(private readonly string $baseDir)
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
        return is_file($f) ? Run::fromArray(AtomicFile::readJson($f)) : null;
    }

    public function forDataset(string $datasetId): array
    {
        $out = array_values(array_filter(
            AtomicFile::readAll($this->baseDir . '/*.json', static fn(array $a) => Run::fromArray($a)),
            static fn(Run $r) => $r->datasetId === $datasetId,
        ));
        // Newest first: callers (Run tab's $runs[0], reviewCycle) treat [0] as the latest
        // run. Cycle is strictly monotonic per dataset, so it orders runs reliably;
        // startedAt breaks ties. glob() order is arbitrary and must not be relied on.
        usort($out, static fn(Run $a, Run $b): int => [$b->cycle, (string) $b->startedAt] <=> [$a->cycle, (string) $a->startedAt]);
        return $out;
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) { return; }
        $f = $this->baseDir . '/' . $id . '.json';
        if (is_file($f)) { @unlink($f); }
    }
}
