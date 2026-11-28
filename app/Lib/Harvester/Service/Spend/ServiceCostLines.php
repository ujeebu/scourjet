<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Service\RunService;

/** The cost lines the run service keeps (its cost ledger, read a dataset at a time). */
final class ServiceCostLines implements CostLines
{
    public function __construct(private readonly RunService $svc) {}

    public function lines(string $datasetId): array
    {
        return array_values($this->svc->cost('dataset', $datasetId)->entries);
    }

    public function writeMark(string $datasetId, string $exceptRun = ''): ?string
    {
        return $this->svc->costMark($datasetId, $exceptRun);
    }
}
