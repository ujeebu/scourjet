<?php
namespace App\Lib\Harvester\Port\Default;

use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Port\FeasibilityEstimator;

class HeuristicFeasibilityEstimator implements FeasibilityEstimator
{
    public function assess(PlanVersion $p, Dataset $d): array
    {
        $queryCount = count($p->body['queries'] ?? []);
        $seedCount = count($p->body['seeds'] ?? []);
        $sourceCount = $queryCount + $seedCount;

        // Supply range: min 8, max 20 per source
        $minPerSource = 8;
        $maxPerSource = 20;

        $supplyMin = max(0, $sourceCount * $minPerSource);
        $supplyMax = $sourceCount * $maxPerSource;

        // Verdict: pass when min >= 1, else warn
        $verdict = $supplyMin >= 1 ? 'pass' : 'warn';
        $reason = '';
        $signals = [];

        // Feasibility gate on the OBJECTIVE shape: competitive/comparison research is a poor fit
        // for a row-extractor — the richest sources (review aggregators, comparison sites) are bot-walled,
        // so yield is low and cost high. Flag it BEFORE the user spends. Non-blocking (a caution).
        $obj = strtolower((string) $d->objective);
        $researchSignals = ['competitor', 'alternative', ' vs ', ' versus ', 'sentiment', 'brand mention'];
        foreach ($researchSignals as $sig) {
            if (str_contains($obj, $sig)) {
                if ($verdict === 'pass') { $verdict = 'caution'; }   // don't soften a 'warn'
                $signals[] = 'competitive_research';
                $reason = 'This reads as competitive/comparison research. Its richest sources (review and comparison sites) are often bot-walled, so yield tends to be lower and cost higher than a directory-style objective. ScourJet mixes in category queries to reach open pages, but set expectations accordingly.';
                break;
            }
        }

        return [
            'verdict' => $verdict,
            'supplyRange' => [
                'min' => $supplyMin,
                'max' => $supplyMax,
            ],
            'confidence' => 'low',
            'reason' => $reason,
            'signals' => $signals,   // machine-readable causes, e.g. 'competitive_research'
        ];
    }
}
