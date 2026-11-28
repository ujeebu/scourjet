<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\Dataset;

interface DatasetRepository
{
    public function save(Dataset $d): void;
    public function find(string $id): ?Dataset;
    public function allFor(string $workspaceId): array; /* Dataset[] */
    public function delete(string $id): void;
}
