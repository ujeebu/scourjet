<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Domain\{RunStatus, SearchState};
use App\Lib\Harvester\Service\Spend\{PlanEstimate, SpendPricing, SpendSummary};
use PHPUnit\Framework\TestCase;

/**
 * The plan card's estimate is one calculation (checkpoint A, review blocker 1): the price, the rows expected and what a
 * row costs come from the same estimate and agree arithmetically, a row's cost being that estimate over the rows
 * expected, said beside the rows it divides by. Hosted is a Trial account at $0.001 a credit with a 50% AI margin
 * (SpendSeeds), so one AI credit is $0.0005. Every figure is worked out by hand.
 */
final class PlanEstimateTest extends TestCase
{
    use SpendSeeds;

    /** A plan waiting for Proceed: 300 page credits and $0.21 of AI, 300 s, $pending added. */
    private function waiting(SpendPricing $p, array $pending = [], array $runs = []): SpendSummary
    {
        $search = SearchState::fresh([])->with(['status' => 'waiting', 'pending' => $pending + ['review' => true, 'est_credits' => 300.0, 'est_ai_usd' => 0.21, 'est_seconds' => 300.0]])->toArray();
        return SpendSummary::compute($this->ds->with(['search' => $search]), $runs, [], [], null, $p);
    }

    /** @param array{credits: int, low: float, high: float} $per @param array{0: int, 1: int} $rows */
    private function assertAddsUp(array $per, array $rows, int $total, string $words): void
    {
        // The figure as said (two significant digits) times the rows lands within the stated total, give or take its rounding.
        [$low, $high] = array_map('floatval', explode(' to ', (string) preg_replace('/^.*about ([\d.,]+ to [\d.,]+) credits a row.*$/', '$1', str_replace(',', '', $words))));
        $this->assertEqualsWithDelta($total, $low * $rows[1], $total * 0.05, $words . ': the lowest a row times the most rows');
        $this->assertEqualsWithDelta($total, $high * $rows[0], $total * 0.05, $words . ': the highest a row times the fewest rows');
        $this->assertEqualsWithDelta($total / $rows[1], $per['low'], 1e-9);
        $this->assertEqualsWithDelta($total / $rows[0], $per['high'], 1e-9);
        $this->assertSame($total, $per['credits']);
    }

    public function test_hosted_the_price_the_rows_and_a_rows_cost_are_one_estimate(): void
    {
        // 300 + ceil(0.21 / 0.0005) = 300 + 420 = 720 credits, $0.72; 720 / 400 = 1.8, 720 / 120 = 6.
        $c = (new PlanEstimate())->card($this->waiting($this->hosted), ['est_seconds' => 300.0], ['min' => 120, 'max' => 400]);
        $this->assertSame('About 720 credits (about $0.72)', $c['price']);
        $this->assertSame('about 720 credits (about $0.72)', $c['about'], 'the price inside a sentence: the plan-ready line and the strip say it');
        $this->assertSame(300.0, $c['seconds']);
        $this->assertSame('120 to 400 rows expected, about 1.8 to 6 credits a row', $c['rows']);
        $this->assertSame('', $c['finish']);
        $this->assertSame('next', $c['perRow']['over']);
        $this->assertAddsUp($c['perRow'], [120, 400], 720, $c['rows']);
    }

    public function test_self_hosted_a_rows_cost_is_in_credits_as_the_price_is(): void
    {
        // 300 credits and $0.21 of AI: 300 / 400 = 0.75, 300 / 120 = 2.5 credits a row (the AI is the person's own bill).
        $c = (new PlanEstimate())->card($this->waiting($this->self), ['est_seconds' => 300.0], ['min' => 120, 'max' => 400]);
        $this->assertSame('About 300 credits and $0.21 of AI', $c['price']);
        $this->assertSame('120 to 400 rows expected, about 0.75 to 2.5 credits a row', $c['rows']);
        $this->assertAddsUp($c['perRow'], [120, 400], 300, $c['rows']);
    }

    /** A plan that takes more than one run: a row's cost is what finishing takes over the rows, said on that line. */
    public function test_a_plan_of_several_runs_divides_what_finishing_takes(): void
    {
        $to = ['credits' => 1900, 'llm_usd' => 0.9, 'seconds' => 3900, 'passes' => 3, 'within_limits' => true];
        // 1,900 + ceil(0.9 / 0.0005) = 3,700 credits, $3.70; 3,700 / 400 = 9.25, 3,700 / 120 = 30.8.
        $c = (new PlanEstimate())->card($this->waiting($this->hosted, ['to_finish' => $to]), ['est_seconds' => 300.0, 'to_finish' => $to], ['min' => 120, 'max' => 400]);
        $this->assertSame('120 to 400 rows expected', $c['rows'], 'the run alone does not read them all: no row cost beside it');
        $this->assertSame('To finish: about 3,700 credits (about $3.70) more over 3 runs, about 9.3 to 31 credits a row', $c['finish']);
        $this->assertSame('finish', $c['perRow']['over']);
        $this->assertAddsUp($c['perRow'], [120, 400], 3700, $c['finish']);
    }

    public function test_no_row_cost_where_it_cant_be_one_calculation(): void
    {
        $this->assertNull((new PlanEstimate())->card($this->waiting($this->hosted), [], ['min' => 0, 'max' => 400])['perRow'], 'no fewest rows to divide by');
        $this->assertSame('0 to 400 rows expected', (new PlanEstimate())->card($this->waiting($this->hosted), [], ['min' => 0, 'max' => 400])['rows']);
        $this->assertSame('', (new PlanEstimate())->card($this->waiting($this->hosted), [], [])['rows'], 'no rows expected: none said');
        $unpriced = (new PlanEstimate())->card($this->waiting(new SpendPricing(true, null)), [], ['min' => 120, 'max' => 400]);
        $this->assertSame('About 300 credits plus AI, not priced yet', $unpriced['price']);
        $this->assertSame('120 to 400 rows expected', $unpriced['rows'], 'the credits leave the AI out: a row cost of them would be a smaller number as if it were all');
        $this->assertNull($unpriced['perRow']);
        $same = (new PlanEstimate())->card($this->waiting($this->self), [], ['min' => 300, 'max' => 300]);
        $this->assertSame('300 rows expected, about 1 credit a row', $same['rows']);
    }

    public function test_none_without_an_estimate(): void
    {
        $this->assertNull((new PlanEstimate())->card(SpendSummary::compute($this->ds, [$this->r1(RunStatus::Complete)], [], [], null, $this->hosted), [], ['min' => 1, 'max' => 2]));
    }

    /** Setup's own figure (the plan's credits a run) is divided the same way: never the middle of the rows, unnamed. */
    public function test_a_rows_cost_of_any_figure(): void
    {
        $this->assertSame('about 0.5 to 1.2 credits a row', PlanEstimate::perRowWords(1181.0, 952, 2380), '1,181 / 2,380 = 0.496; 1,181 / 952 = 1.24');
        $this->assertNull(PlanEstimate::perRowWords(1181.0, 0, 2380));
        $this->assertNull(PlanEstimate::perRowWords(0.0, 1, 9));
    }
}
