<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Repository\DatasetRepository;

final class FileDatasetRepository implements DatasetRepository
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    public function save(Dataset $d): void
    {
        AtomicFile::writeJson($this->baseDir . '/' . $d->id . '.json', $d->toArray());
    }

    public function find(string $id): ?Dataset
    {
        $f = $this->baseDir . '/' . $id . '.json';
        return is_file($f) ? Dataset::fromArray(AtomicFile::readJson($f)) : null;
    }

    public function allFor(string $workspaceId): array
    {
        // A corrupt file is skipped (and logged), so one bad dataset can't take Home/Searches down.
        $all = AtomicFile::readAll($this->baseDir . '/*.json', static fn(array $a) => Dataset::fromArray($a));
        return array_values(array_filter($all, static fn(Dataset $d) => $d->workspaceId === $workspaceId));
    }

    public function delete(string $id): void
    {
        $f = $this->baseDir . '/' . $id . '.json';
        if (is_file($f)) { @unlink($f); }
    }
}
