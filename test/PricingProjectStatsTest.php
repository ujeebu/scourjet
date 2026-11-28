<?php
namespace App\Test;

use App\Lib\Harvester\Pricing;
use App\Lib\Harvester\ProjectStats;
use PHPUnit\Framework\TestCase;

class PricingProjectStatsTest extends TestCase
{
    public function test_ujeebu_and_llm_cost(): void
    {
        $p = Pricing::fromArray(['ujeebu_usd_per_1000_credits' => 2.0]);
        $this->assertTrue($p->ujeebuRateSet());
        $this->assertSame(1.5, $p->ujeebuUsd(750));   // 750/1000 * 2

        $byRole = ['planner' => ['calls' => 1, 'in' => 1_000_000, 'out' => 1_000_000, 'model' => 'claude-sonnet-4-6']];
        $this->assertSame(18.0, $p->llmUsd($byRole));  // 3/1m in + 15/1m out
    }

    public function test_ujeebu_rate_unset_by_default(): void
    {
        $p = Pricing::fromArray([]);
        $this->assertFalse($p->ujeebuRateSet());
        $this->assertSame(0.0, $p->ujeebuUsd(5000));
    }

    public function test_project_stats_accumulate(): void
    {
        $path = sys_get_temp_dir() . '/stats_' . uniqid() . '.json';
        $ps = new ProjectStats($path);
        $this->assertSame(0, $ps->load()['runs']);

        $ps->recordRun(208, 747, 765, 830, 1.23);
        $t = $ps->recordRun(50, 200, 100, 100, 0.5);
        @unlink($path);

        $this->assertSame(2, $t['runs']);
        $this->assertSame(258, $t['rows']);
        $this->assertSame(947, $t['credits']);
        $this->assertSame(1.73, $t['cost_usd']);
    }
}
