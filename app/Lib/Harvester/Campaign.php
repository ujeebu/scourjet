<?php
namespace App\Lib\Harvester;

use App\Lib\Clock;
use App\Lib\Harvester\Exploration\ExplorationProfile;

/**
 * Autonomous outer loop: run a harvest cycle, feed its retrospective into the
 * ExplorationProfile, re-plan, run again — zero human intervention — until it can't
 * grow or a hard guard fires.
 *
 * Guards (first to trip stops the campaign): max_cycles · cumulative max_credits ·
 * dry-streak (consecutive cycles adding 0 new rows) · wall-clock max_seconds ·
 * cumulative LLM $ · cumulative Ujeebu $.
 */
final class Campaign
{
    /** @var callable():int */
    private $now;

    public function __construct(
        private readonly int $maxCycles = 10,
        private readonly int $maxCredits = 20000,
        private readonly int $dryStreakLimit = 2,
        private readonly int $maxSeconds = 0,        // 0 = no wall-clock limit
        private readonly float $maxLlmUsd = 0.0,     // 0 = no LLM $ limit
        private readonly float $maxUjeebuUsd = 0.0,  // 0 = no Ujeebu $ limit
        ?callable $now = null,
    ) {
        $this->now = $now ?? static fn(): int => Clock::now();
    }

    /**
     * @param callable(int,ExplorationProfile):array{rows:int,credits:int,exploration:ExplorationProfile,llm_usd?:float,ujeebu_usd?:float} $runCycle
     * @param ?callable(array<string,mixed>):void $onCycle
     * @return array{cycles:int,stop:string,total_new:int,total_credits:int,llm_usd:float,ujeebu_usd:float,seconds:int}
     */
    public function run(ExplorationProfile $start, callable $runCycle, ?callable $onCycle = null): array
    {
        $t0 = ($this->now)();
        $exploration = $start;
        $cumCredits = 0;
        $cumLlmUsd = 0.0;
        $cumUjUsd = 0.0;
        $dry = 0;
        $totalNew = 0;
        $cycle = 0;
        $stop = 'max_cycles';

        while ($cycle < $this->maxCycles) {
            if ($cumCredits >= $this->maxCredits) { $stop = 'credit_count'; break; }
            if ($this->maxLlmUsd > 0 && $cumLlmUsd >= $this->maxLlmUsd) { $stop = 'llm_budget'; break; }
            if ($this->maxUjeebuUsd > 0 && $cumUjUsd >= $this->maxUjeebuUsd) { $stop = 'credit_budget'; break; }
            if ($this->maxSeconds > 0 && (($this->now)() - $t0) >= $this->maxSeconds) { $stop = 'time'; break; }

            $cycle++;
            $r = $runCycle($cycle, $exploration);
            $rows = (int) ($r['rows'] ?? 0);
            $cumCredits += (int) ($r['credits'] ?? 0);
            $cumLlmUsd += (float) ($r['llm_usd'] ?? 0);
            $cumUjUsd += (float) ($r['ujeebu_usd'] ?? 0);
            $totalNew += $rows;
            if (($r['exploration'] ?? null) instanceof ExplorationProfile) {
                $exploration = $r['exploration'];
            }

            if ($onCycle !== null) {
                $onCycle(['cycle' => $cycle, 'rows' => $rows, 'total_new' => $totalNew,
                    'cum_credits' => $cumCredits, 'cum_llm_usd' => round($cumLlmUsd, 4),
                    'cum_ujeebu_usd' => round($cumUjUsd, 4), 'elapsed' => ($this->now)() - $t0]);
            }

            if ($rows === 0) { $dry++; } else { $dry = 0; }
            if ($dry >= $this->dryStreakLimit) { $stop = 'exhausted'; break; }
        }

        return [
            'cycles' => $cycle, 'stop' => $stop, 'total_new' => $totalNew, 'total_credits' => $cumCredits,
            'llm_usd' => round($cumLlmUsd, 4), 'ujeebu_usd' => round($cumUjUsd, 4), 'seconds' => ($this->now)() - $t0,
        ];
    }
}
