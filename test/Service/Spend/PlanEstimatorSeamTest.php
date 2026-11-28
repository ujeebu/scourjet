<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Service\{PlanCard, RunDispatcher, RunExecutor, RunServiceFactory, Workbook};
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\Spend\{PlanEstimator, SpendPricing, SpendSummary};
use App\Test\Support\{SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * The plan card's estimate is one replaceable source (Task 5c review 4): Workbook takes a PlanEstimator, and while a plan
 * waits, the card, the plan-ready line and the strip's run line all say its price, so a swapped estimator (the
 * large-datasets plan's) changes the three together.
 */
final class PlanEstimatorSeamTest extends TestCase
{
    private string $dir;

    protected function setUp(): void { $this->dir = TestDir::make('sj_plan_estimator_'); }

    protected function tearDown(): void { TestDir::remove($this->dir, 'sj_plan_estimator_'); }

    public function test_a_swapped_estimator_changes_the_card_the_ready_line_and_the_strip_together(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null,
            new class implements RunExecutor { public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; } },
            new class implements RunDispatcher { public function dispatch(string $runId): void {} });
        $id = SearchStates::ready($svc, $this->dir);
        $scaled = new class implements PlanEstimator {
            public function card(SpendSummary $s, array $pending, array $supply): ?array
            {
                return ['price' => 'About 60,300 credits (about $14.47)', 'about' => 'about 60,300 credits (about $14.47)', 'seconds' => 40020.0,
                    'rows' => '5,000 rows asked for', 'finish' => '', 'perRow' => null];
            }
        };
        $self = static fn(): SpendPricing => new SpendPricing(false, null);
        $wb = (new Workbook($svc, $self, null, $scaled))->snapshot($id)['state'];

        $this->assertSame('About 60,300 credits (about $14.47)', PlanCard::build($svc->getDataset($id), $svc->approvedPlan($id), $wb)['cost']['price'], 'the card');
        $this->assertSame('Run 1, estimated: about 60,300 credits (about $14.47)', $wb['spend']['next'], 'the strip\'s run line');
        $html = (static function (array $wb): string { $region = 'ready'; ob_start(); include dirname(__DIR__, 3) . '/app/Views/dataset/_state.tpl.php'; return (string) ob_get_clean(); })($wb);
        $this->assertStringContainsString('Run 1 is expected to take <b class="n">about 60,300 credits (about $14.47)</b>, 667 min.', $html, 'the plan-ready line');

        // The default estimator: the same three say the one spend truth's price (300 credits and $0.21 of AI).
        $wb = (new Workbook($svc, $self))->snapshot($id)['state'];
        $this->assertSame('About 300 credits and $0.21 of AI', $wb['ready']['estimate']['price']);
        $this->assertSame('Run 1, estimated: about 300 credits and $0.21 of AI', $wb['spend']['next']);
        $this->assertSame('about 300 credits and $0.21 of AI', $wb['ready']['about']);
    }
}
