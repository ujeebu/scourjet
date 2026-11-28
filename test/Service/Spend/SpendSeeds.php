<?php
namespace App\Test\Service\Spend;

use App\Lib\Account\Balance;
use App\Lib\Harvester\Domain\{CostEntry, Dataset, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\Spend\{SpendPricing, SpendSummary};
use App\Test\Support\TestDir;

/**
 * The searches the spend tests read: a dataset in temp storage, runs and cost lines made by hand, and the two
 * pricings. Hosted is a Trial account at $0.001 a credit with a 50% AI margin, so one AI credit is $0.0005.
 */
trait SpendSeeds
{
    private string $dir;
    private Dataset $ds;
    private SpendPricing $hosted;
    private SpendPricing $self;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_spend_');
        $svc = RunServiceFactory::fileBacked($this->dir);
        $this->ds = $svc->createCustomDataset(WorkspaceContext::default(), 'A test search', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $this->hosted = new SpendPricing(true, new Balance(100000, 'Trial', pricePerCreditUsd: 0.001, aiMargin: 0.5));
        $this->self = new SpendPricing(false, null);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_spend_');
    }

    private function aRun(string $id, int $cycle, RunStatus $status, array $summary): Run
    {
        $live = in_array($status, [RunStatus::Running, RunStatus::Queued], true);
        return new Run($id, $this->ds->id, 'plan', $cycle, $status, '2026-11-21T10:00:00Z', $live ? null : '2026-11-21T10:05:00Z', $summary, null);
    }

    private function line(string $run, string $provider, string $op, float $credits, ?string $id = null): CostEntry
    {
        return new CostEntry($id ?? bin2hex(random_bytes(8)), $this->ds->id, $run, $provider, $op, $credits, '2026-11-21T10:01:00Z');
    }

    /** @return array<string,mixed> RunEvent::toArray() */
    private function event(string $run, int $seq, float $credits, array $metrics): array
    {
        return (new RunEvent(bin2hex(random_bytes(8)), $run, $seq, '2026-11-21T10:01:00Z', RunStage::Discover, 'progress', 'page ' . $seq, $credits, $metrics))->toArray();
    }

    private function r1(RunStatus $status = RunStatus::Complete): Run
    {
        return $this->aRun('r1', 1, $status, ['credits' => 300.0, 'llmUsd' => 0.30]);
    }

    /**
     * Run 1's page credits (200 + 100), its AI ($0.30) and the planning charged with it ($0.05); outside any run a
     * steering note ($0.002), an absorbed one ($0.01) and a review held until Ujeebu confirms it ($0.005, ai_h1).
     * @return list<CostEntry>
     */
    private function paidLines(): array
    {
        return [$this->line('r1', 'ujeebu', 'discover:page', 200), $this->line('r1', 'engine', 'discover:final', 100),
            $this->line('r1', 'LLM', 'llm:tokens', 300), $this->line('r1', 'LLM', 'llm:planning', 50),
            $this->line('', 'LLM', 'llm:assist:steer', 2, 'ai_a1'), $this->line('', 'LLM', 'llm:absorbed:steer', 10, 'ai_a2'),
            $this->line('', 'LLM', 'llm:assist:review', 5, 'ai_h1')];
    }

    private function paid(SpendPricing $p, RunStatus $status = RunStatus::Complete, ?string $liveRunId = null): SpendSummary
    {
        return SpendSummary::compute($this->ds, [$this->r1($status)], $this->paidLines(), [], $liveRunId, $p, ['ai_h1']);
    }

    /** Run 2 going on: one page line of 5 written, its events at 5 then 12 credits and $0.01 then $0.03 of AI. */
    private function live(SpendPricing $p): SpendSummary
    {
        $events = [$this->event('r2', 1, 5, ['credits_total' => 5.0, 'llm_usd' => 0.01]), $this->event('r2', 2, 7, ['credits_total' => 12.0, 'llm_usd' => 0.03])];
        return SpendSummary::compute($this->ds, [$this->aRun('r2', 1, RunStatus::Running, [])], [$this->line('r2', 'ujeebu', 'discover:page', 5)], $events, 'r2', $p);
    }

    /**
     * Before run 1: the planning's $0.05 of AI ($planningUsd), charged when it was done (PlanningCharge: a Planning line of no
     * run, its own debit), and the plan card waiting with its estimate (410 credits and $0.40 of AI), $pending added to it.
     */
    private function pending(SpendPricing $p, array $runs = [], array $pending = [], float $planningUsd = 0.05): SpendSummary
    {
        $search = SearchState::fresh([])->with(['status' => 'waiting', 'pending' => $pending + ['review' => true, 'est_credits' => 410.0, 'est_ai_usd' => 0.40]])->toArray();
        $stats = $planningUsd > 0.0 ? ['planning_ai' => ['usd' => $planningUsd, 'steps' => ['s1' => ['usd' => $planningUsd]]]] : [];
        $ds = $this->ds->with(['stats' => array_replace($this->ds->stats, $stats), 'search' => $search]);
        $lines = $planningUsd > 0.0 ? [$this->line('', 'LLM', 'llm:planning', $planningUsd * 1000.0, 'ai_planning_s1')] : [];
        return SpendSummary::compute($ds, $runs, $lines, [], null, $p);
    }

    /**
     * pending() for an old record: a search planned before planning was charged step by step, its planning's $0.05 of AI
     * not charged yet (stats.planning with no pass), charged with its next pass as it was promised.
     */
    private function oldPending(SpendPricing $p, array $runs = [], array $pending = []): SpendSummary
    {
        $search = SearchState::fresh([])->with(['status' => 'waiting', 'pending' => $pending + ['review' => true, 'est_credits' => 410.0, 'est_ai_usd' => 0.40]])->toArray();
        $ds = $this->ds->with(['stats' => array_replace($this->ds->stats, ['planning' => ['usd' => 0.05, 'search' => 's1']]), 'search' => $search]);
        return SpendSummary::compute($ds, $runs, [], [], null, $p);
    }

    /** The plan card waiting with an estimate of 410 credits and no AI figure at all (neither est_ai_usd nor llm_usd). */
    private function pendingNoAi(SpendPricing $p): SpendSummary
    {
        $search = SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['review' => true, 'est_credits' => 410.0]])->toArray();
        return SpendSummary::compute($this->ds->with(['search' => $search]), [], [], [], null, $p);
    }

    /** Planning (again), an earlier planning step's $usd of AI charged (none: nothing charged yet, its first step goes on). */
    private function pendingPlanning(SpendPricing $p, float $usd): SpendSummary
    {
        $search = SearchState::fresh([])->with(['status' => 'planning'])->toArray();
        $stats = $usd > 0.0 ? array_replace($this->ds->stats, ['planning_ai' => ['usd' => $usd, 'steps' => ['s1' => ['usd' => $usd]]]]) : $this->ds->stats;
        $lines = $usd > 0.0 ? [$this->line('', 'LLM', 'llm:planning', $usd * 1000.0, 'ai_planning_s1')] : [];
        return SpendSummary::compute($this->ds->with(['stats' => $stats, 'search' => $search]), [], $lines, [], null, $p);
    }
}
