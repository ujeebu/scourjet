<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;

interface RunExecutor
{
    /**
     * Execute a discovery/extraction run driven by the given plan.
     *
     * @param Dataset $d The dataset being populated.
     * @param PlanVersion $plan The approved plan driving the run.
     * @param callable $onEvent fn(RunStage $stage, string $type, string $message, float $credits, array $metrics): void
     * @param callable $onRow   fn(array $fields, array $source): ?string — what became of the row:
     *                          'inserted', 'merged' (into a stored row) or 'dropped'; null = inserted
     * @return array{credits: float}
     */
    public function execute(Dataset $d, PlanVersion $plan, callable $onEvent, callable $onRow): array;
}
