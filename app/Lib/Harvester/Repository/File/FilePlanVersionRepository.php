<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Repository\PlanVersionRepository;

final class FilePlanVersionRepository implements PlanVersionRepository
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    public function save(PlanVersion $p): void
    {
        $dir = $this->baseDir . '/' . $p->datasetId;
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        AtomicFile::writeJson($dir . '/' . $p->id . '.json', $p->toArray());
    }

    public function find(string $id): ?PlanVersion
    {
        $pattern = $this->baseDir . '/*/' . $id . '.json';
        $files = glob($pattern);
        if (empty($files)) { return null; }
        return PlanVersion::fromArray(AtomicFile::readJson($files[0]));
    }

    public function forDataset(string $datasetId): array
    {
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { return []; }

        $out = AtomicFile::readAll($dir . '/*.json', static fn(array $a) => PlanVersion::fromArray($a));

        usort($out, fn($a, $b) => $a->version <=> $b->version);
        return $out;
    }
}
