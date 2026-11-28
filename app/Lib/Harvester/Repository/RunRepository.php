<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\Run;

interface RunRepository
{
    public function save(Run $r): void;
    public function find(string $id): ?Run;
    public function forDataset(string $datasetId): array; /* Run[] */
    /** Remove one run's record (Start over). Nothing happens when there is none. */
    public function delete(string $id): void;
}
