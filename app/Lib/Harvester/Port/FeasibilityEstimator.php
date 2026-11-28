<?php
namespace App\Lib\Harvester\Port;

use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Domain\Dataset;

interface FeasibilityEstimator
{
    /**
     * Assess feasibility of a plan against a dataset.
     *
     * Returns array with keys:
     * - verdict: 'pass' | 'warn' | 'fail'
     * - supplyRange: ['min' => int, 'max' => int]
     * - confidence: 'low' | 'medium' | 'high'
     */
    public function assess(PlanVersion $p, Dataset $d): array;
}
