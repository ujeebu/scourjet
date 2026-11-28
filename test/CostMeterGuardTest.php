<?php
namespace App\Test;

use App\Lib\Harvester\CostMeter;
use PHPUnit\Framework\TestCase;

class CostMeterGuardTest extends TestCase
{
    public function test_total_usd_sums_across_providers_for_the_guard(): void
    {
        $m = new CostMeter();
        $m->record('ujeebu-prod', 'extract', 6100, 6.10);
        $m->record('serper', 'serp', 0, 0.40);
        // the campaign's data-provider $ guard reads totalUsd(), not a single vendor
        $this->assertSame(6.50, round($m->totalUsd(), 2));
    }
}
