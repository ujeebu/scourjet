<?php
namespace App\Lib\Harvester\Port\Default;

use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Port\CostEstimator;

class PricingCostEstimator implements CostEstimator
{
    public function __construct(private float $perPageCredits = 1.0)
    {
    }

    public function estimate(PlanVersion $p, Dataset $d): array
    {
        $queryCount = count($p->body['queries'] ?? []);
        $seedCount = count($p->body['seeds'] ?? []);
        $pages = 10;

        // perCycle = (count(queries) * pages + count(seeds)) * perPageCredits
        $perCycle = ($queryCount * $pages + $seedCount) * $this->perPageCredits;

        // perRow = round(perCycle / max(1, supplyMid), 2)
        // supplyMid = average of feasibility range, or 1.2 if not available
        $supplyMid = 1.2;
        if (isset($d->budget['supplyRange']) && is_array($d->budget['supplyRange'])) {
            $min = $d->budget['supplyRange']['min'] ?? 0;
            $max = $d->budget['supplyRange']['max'] ?? 0;
            if ($min > 0 || $max > 0) {
                $supplyMid = ($min + $max) / 2;
            }
        }

        $perRow = round($perCycle / max(1, $supplyMid), 2);

        return [
            'perCycle' => $perCycle,
            'perRow' => $perRow,
        ];
    }

    public function wouldExceed(Dataset $d, float $spentRun, float $spentMonth, float $nextCost): bool
    {
        $maxCredits = $d->budget['max_credits'] ?? 0;
        $maxCreditsMonthly = $d->budget['max_credits_monthly'] ?? 0;

        if ($maxCredits > 0 && ($spentRun + $nextCost) > $maxCredits) {
            return true;
        }

        if ($maxCreditsMonthly > 0 && ($spentMonth + $nextCost) > $maxCreditsMonthly) {
            return true;
        }

        return false;
    }
}
