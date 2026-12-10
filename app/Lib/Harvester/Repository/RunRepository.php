<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\Run;

interface RunRepository
{
    public function save(Run $r): void;
    public function find(string $id): ?Run;
    public function forDataset(string $datasetId): array; /* Run[] */
    /** Every search's runs in one read, each newest first as forDataset gives them: for lists of many searches. @return array<string, list<Run>> */
    public function byDataset(): array;
    /** Remove one run's record (Start over). Nothing happens when there is none. */
    public function delete(string $id): void;
}
