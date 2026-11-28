<?php
namespace App\Lib\Harvester\Port;

use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Domain\Dataset;

interface CostEstimator
{
    /**
     * Estimate costs for a plan.
     *
     * Returns array with keys:
     * - perCycle: float (cost per execution cycle)
     * - perRow: float (cost per row returned)
     */
    public function estimate(PlanVersion $p, Dataset $d): array;

    /**
     * Check if adding nextCost would exceed budget caps.
     *
     * @param Dataset $d Budget configuration (max_credits, max_credits_monthly)
     * @param float $spentRun Total credits spent in current run
     * @param float $spentMonth Total credits spent this month
     * @param float $nextCost Cost of next operation
     * @return bool True if would exceed any active cap
     */
    public function wouldExceed(Dataset $d, float $spentRun, float $spentMonth, float $nextCost): bool;
}
