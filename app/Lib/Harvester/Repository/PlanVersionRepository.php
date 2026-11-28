<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\PlanVersion;

interface PlanVersionRepository
{
    public function save(PlanVersion $p): void;
    public function find(string $id): ?PlanVersion;
    public function forDataset(string $datasetId): array; /* PlanVersion[] ordered by version asc */
}
