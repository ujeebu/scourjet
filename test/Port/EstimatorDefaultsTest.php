<?php
namespace Test\Port;

use App\Lib\Harvester\Domain\{PlanVersion, PlanStatus, Dataset, DatasetStatus};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator};
use PHPUnit\Framework\TestCase;

final class EstimatorDefaultsTest extends TestCase
{
    private function plan(): PlanVersion
    {
        return new PlanVersion('p', 'd', 1, 1, ['queries' => ['a', 'b', 'c'], 'seeds' => ['s1']], PlanStatus::Draft, [], [], [], null, null);
    }
    private function dataset(array $budget): Dataset
    {
        return new Dataset('d', 'w', 'n', 't', 'o', [], [], [], $budget, [], [], DatasetStatus::Draft, []);
    }
    private function datasetObj(string $obj): Dataset
    {
        return new Dataset('d', 'w', 'n', 't', $obj, [], [], [], [], [], [], DatasetStatus::Draft, []);
    }

    public function test_competitor_objective_flags_caution_with_reason(): void
    {
        $f = (new HeuristicFeasibilityEstimator())->assess($this->plan(), $this->datasetObj('Ujeebu competitors and what they offer'));
        $this->assertSame('caution', $f['verdict'], 'competitive research → caution');
        $this->assertNotSame('', $f['reason']);
        $this->assertDoesNotMatchRegularExpression('/G2|Capterra/', $f['reason'], 'the reason names no site');
        $this->assertSame(['competitive_research'], $f['signals']);
    }

    public function test_directory_objective_stays_pass_with_no_reason(): void
    {
        $f = (new HeuristicFeasibilityEstimator())->assess($this->plan(), $this->datasetObj('dentists in Casablanca'));
        $this->assertSame('pass', $f['verdict']);
        $this->assertSame('', $f['reason']);
        $this->assertSame([], $f['signals']);
    }

    public function test_feasibility_returns_supply_range_and_pass(): void
    {
        $f = (new HeuristicFeasibilityEstimator())->assess($this->plan(), $this->dataset([]));
        $this->assertSame('pass', $f['verdict']);
        $this->assertGreaterThan(0, $f['supplyRange']['min']);
        $this->assertGreaterThanOrEqual($f['supplyRange']['min'], $f['supplyRange']['max']);
        $this->assertSame('low', $f['confidence']);
    }

    public function test_cost_estimate_positive_and_cap_gate(): void
    {
        $est = new PricingCostEstimator(1.0);
        $e = $est->estimate($this->plan(), $this->dataset([]));
        $this->assertGreaterThan(0, $e['perCycle']);
        // 3 queries * 10 pages + 1 seed = 31 credits/cycle
        $this->assertSame(31.0, $e['perCycle']);
        $this->assertFalse($est->wouldExceed($this->dataset(['max_credits' => 100]), 50, 0, 40));
        $this->assertTrue($est->wouldExceed($this->dataset(['max_credits' => 100]), 80, 0, 40));
        $this->assertTrue($est->wouldExceed($this->dataset(['max_credits_monthly' => 100]), 0, 90, 20));
    }
}
