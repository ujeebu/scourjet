<?php
namespace App\Test;

use App\Lib\Harvester\Campaign;
use App\Lib\Harvester\Exploration\ExplorationProfile;
use PHPUnit\Framework\TestCase;

class CampaignTest extends TestCase
{
    /** @param list<int> $rowsPerCycle */
    private function cycler(array $rowsPerCycle, int $credits = 100, float $llmUsd = 0.0, float $ujUsd = 0.0): callable
    {
        $i = 0;
        return function (int $cycle, ExplorationProfile $expl) use (&$i, $rowsPerCycle, $credits, $llmUsd, $ujUsd): array {
            $rows = $rowsPerCycle[$i] ?? 0;
            $i++;
            return ['rows' => $rows, 'credits' => $credits, 'llm_usd' => $llmUsd, 'ujeebu_usd' => $ujUsd, 'exploration' => $expl];
        };
    }

    public function test_stops_on_dry_streak(): void
    {
        $r = (new Campaign(maxCycles: 10, maxCredits: 100000, dryStreakLimit: 2))
            ->run(ExplorationProfile::empty(), $this->cycler([50, 30, 0, 0, 99]));
        $this->assertSame('exhausted', $r['stop']);
        $this->assertSame(4, $r['cycles']);
        $this->assertSame(80, $r['total_new']);
    }

    public function test_stops_on_credit_count(): void
    {
        $r = (new Campaign(maxCycles: 100, maxCredits: 250, dryStreakLimit: 5))
            ->run(ExplorationProfile::empty(), $this->cycler([10, 10, 10, 10], 100));
        $this->assertSame('credit_count', $r['stop']);
        $this->assertSame(3, $r['cycles']);
    }

    public function test_stops_on_max_cycles(): void
    {
        $r = (new Campaign(maxCycles: 3, maxCredits: 100000, dryStreakLimit: 9))
            ->run(ExplorationProfile::empty(), $this->cycler([5, 5, 5, 5, 5]));
        $this->assertSame('max_cycles', $r['stop']);
        $this->assertSame(3, $r['cycles']);
    }

    public function test_stops_on_llm_budget(): void
    {
        $r = (new Campaign(maxCycles: 100, maxCredits: 1_000_000, dryStreakLimit: 99, maxLlmUsd: 2.0))
            ->run(ExplorationProfile::empty(), $this->cycler([5, 5, 5, 5], 100, llmUsd: 1.0));
        $this->assertSame('llm_budget', $r['stop']);
        $this->assertSame(2, $r['cycles']);          // $1 + $1 = $2 → stops before cycle 3
        $this->assertSame(2.0, $r['llm_usd']);
    }

    public function test_stops_on_ujeebu_dollar_budget(): void
    {
        $r = (new Campaign(maxCycles: 100, maxCredits: 1_000_000, dryStreakLimit: 99, maxUjeebuUsd: 10.0))
            ->run(ExplorationProfile::empty(), $this->cycler([5, 5, 5, 5], 100, ujUsd: 5.0));
        $this->assertSame('credit_budget', $r['stop']);
        $this->assertSame(2, $r['cycles']);          // $5 + $5 = $10 → stops before cycle 3
    }

    public function test_stops_on_time(): void
    {
        $times = [0, 10, 999];   // t0, cycle-1 top (<100, runs), cycle-2 top (>=100 → stop)
        $clock = function () use (&$times): int {
            return count($times) > 1 ? (int) array_shift($times) : (int) $times[0];
        };
        $r = (new Campaign(maxCycles: 100, maxCredits: 1_000_000, dryStreakLimit: 99, maxSeconds: 100, now: $clock))
            ->run(ExplorationProfile::empty(), $this->cycler([5, 5, 5]));
        $this->assertSame('time', $r['stop']);
        $this->assertSame(1, $r['cycles']);
    }
}
