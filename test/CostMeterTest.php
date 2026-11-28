<?php
namespace App\Test;

use App\Lib\Harvester\CostMeter;
use PHPUnit\Framework\TestCase;

class CostMeterTest extends TestCase
{
    public function test_aggregates_credits_usd_by_endpoint_and_instance(): void
    {
        $m = new CostMeter();
        $m->record('ujeebu-prod', 'serp', 25, 0.025);
        $m->record('ujeebu-prod', 'extract', 10, 0.010);
        $m->record('serper', 'serp', 0, 0.001);

        $this->assertSame(35, $m->total());
        $this->assertSame(0.036, round($m->totalUsd(), 4));
        $this->assertSame(['serp' => 25, 'extract' => 10], $m->byStep());
        $this->assertSame(0.001, round($m->byInstance()['serper']['usd'], 4));
        $this->assertSame(35, $m->byInstance()['ujeebu-prod']['credits']);
    }

    public function test_iteration_delta_and_remaining_match_credit_meter_api(): void
    {
        $m = new CostMeter();
        $m->record('ujeebu-prod', 'serp', 25, 0.025);
        $m->markIteration();
        $m->record('ujeebu-prod', 'extract', 10, 0.010);
        $this->assertSame(10, $m->iterationDelta());
        $this->assertSame(940, $m->remaining(975));
    }
}
