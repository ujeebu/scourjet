<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, Run, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, FirstLook, RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Understanding\Assignment;
use App\Test\Support\{CommittedSwitches, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * A first look (spec 2026-11-29-plan-clarity-design.md, part 2; Service\FirstLook), taken only when the person asks (the
 * operator, 2026-11-29): the plan card of a new search's first run offers "Look first" and never takes one by itself; the look is
 * a small pass (10 rows, 100 page credits, 90 seconds) numbered 0, before the run, that approves nothing; its rows are the
 * search's, marked as the look's; Proceed approves the plan and goes on from where the look stopped, keeping its rows and reading
 * nothing twice; Skip the look lets the run go on without waiting; a cut look row steers the next pass as any cut does; Cancel
 * during or after a look leaves nothing going. Off by default. Fakes only: no engine, no AI, no network.
 */
final class FirstLookTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_firstlook_');
        $this->clearSwitches();
        // The row-kind net asks the AI at each pass end: these fakes have none, and the look is no kind check.
        putenv(Parked::OFF_ENV . '=kind_net');
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TestDir::remove($this->dir, 'sj_firstlook_');
    }

    // ── The rule ────────────────────────────────────────────────────────────

    public function test_the_rule_offers_a_look_on_a_new_searchs_first_run_only(): void
    {
        $this->assertTrue(FirstLook::offers(true, true, false), 'the switch on, nothing run, no look taken');
        $this->assertFalse(FirstLook::offers(false, true, false), 'the switch off');
        $this->assertFalse(FirstLook::offers(true, false, false), 'a search that ran before');
        $this->assertFalse(FirstLook::offers(true, true, true), 'one look a session');
        $this->assertFalse(FirstLook::offers(true, true, false, true), 'a search made over the API holds on its own decision');
        $this->assertSame(['First look', 'Run 1', 'Run 2'], [FirstLook::runName(0), FirstLook::runName(1), FirstLook::runName(2)]);
    }

    public function test_the_look_is_at_most_ten_rows_a_hundred_credits_five_cents_of_ai_and_ninety_seconds(): void
    {
        $this->assertSame(['target_rows' => 10, 'max_credits' => 100, 'max_llm_usd' => 0.05, 'max_seconds' => 90], FirstLook::passBudget([]));
        $this->assertSame(['target_rows' => 10, 'max_credits' => 100, 'max_llm_usd' => 0.05, 'max_seconds' => 90, 'max_iterations' => 6],
            FirstLook::passBudget(['target_rows' => 200, 'max_credits' => 3000, 'max_llm_usd' => 2.0, 'max_seconds' => 1200, 'max_iterations' => 6]), 'capped; the rest as it was');
        $this->assertSame(['target_rows' => 4, 'max_credits' => 60, 'max_llm_usd' => 0.02, 'max_seconds' => 30],
            FirstLook::passBudget(['target_rows' => 4, 'max_credits' => 60, 'max_llm_usd' => 0.02, 'max_seconds' => 30]), 'a budget already tighter keeps its own');

        [$svc, $id] = $this->search();
        $looking = SearchState::fresh(['max_rows' => 200])->with(['status' => 'running', 'sample' => ['state' => FirstLook::RUNNING]]);
        $budget = static fn(SearchState $s, bool $fill = false): array => array_intersect_key(EngineRunExecutor::passBudget(
            $svc->getDataset($id)->with(['search' => $s->toArray()]), $fill), ['target_rows' => 0, 'max_credits' => 0, 'max_seconds' => 0]);
        $this->assertEquals(['max_credits' => 100, 'max_seconds' => 90, 'target_rows' => 10], $budget($looking), 'the look\'s pass');
        $this->assertSame(FirstLook::aiCapUsd(), EngineRunExecutor::passBudget($svc->getDataset($id)->with(['search' => $looking->toArray()]))['max_llm_usd'], 'its AI cap');
        $skipped = $budget($looking->with(['sample' => ['state' => FirstLook::SKIPPED]]));
        $this->assertSame([1200, 200], [$skipped['max_seconds'], $skipped['target_rows']], 'skipped before it started: a pass of the run');
        $this->assertNotSame(100, $skipped['max_credits'] ?? null);
        $this->assertSame(1200, $budget($looking, true)['max_seconds'], 'a fill-only pass is never the look');
        $this->assertSame(200, $budget($looking->with(['passes' => 1]))['target_rows'], 'only the search\'s first pass');
        $this->assertSame(200, $budget($looking->with(['status' => 'waiting', 'sample' => ['state' => FirstLook::OFFERED]]))['target_rows'], 'an offer is no look');
    }

    public function test_the_looks_hundred_credits_are_page_credits_its_ai_never_held_against_them(): void
    {
        // A production search of 2026-11-29 (hosted): its look stopped on its cap after 10 credits of pages. The pass's
        // credit cap held its AI too, at the account's rate: one page reading call, held at its worst, is worth more credits than
        // the whole look, so it never fitted what the 100 credits left, was not made, and the pass ended on its cap.
        $rate = new \App\Lib\Harvester\Money\CreditRate(0.0001, 0.5);   // a plan's rate: $0.0001 a credit, an AI margin of half
        $reading = \App\Lib\Harvester\Money\WorstCost::installed()->readingCall();
        $this->assertGreaterThan(FirstLook::CREDITS, $rate->credits($reading), 'one reading call at its worst: more than the look');
        $meter = new \App\Lib\Harvester\CostMeter();
        $llm = new \App\Lib\Harvester\LlmMeter();
        $meter->capAt(FirstLook::CREDITS);
        EngineRunExecutor::shareCreditCap($meter, $llm, $rate, FirstLook::CREDITS, $reading);
        $meter->record('ujeebu-prod', 'serp', 5, 0.0);
        $meter->record('ujeebu-prod', 'markdown', 5, 0.0);
        $this->assertNull($llm->hold($reading), 'shared: the page\'s reading call is not made');
        $this->assertTrue($meter->capRefused(), 'and the pass ends on its cap at 10 credits');
        // The look's credit cap holds its pages alone; its AI has its own cap (FirstLook::aiCapUsd).
        $this->assertFalse(EngineRunExecutor::sharesCreditCap($rate, true), 'a look: never shared');
        $this->assertTrue(EngineRunExecutor::sharesCreditCap($rate, false), 'a pass of the run, hosted: shared as before');
        $this->assertFalse(EngineRunExecutor::sharesCreditCap(null, false), 'self-hosted: pages alone, as before');
        $pages = new \App\Lib\Harvester\CostMeter();
        $pages->capAt(FirstLook::CREDITS);
        $pages->record('ujeebu-prod', 'serp', 5, 0.0);
        $pages->record('ujeebu-prod', 'markdown', 5, 0.0);
        $this->assertNotNull((new \App\Lib\Harvester\LlmMeter())->hold($reading), 'the look reads its page');
        $this->assertNotNull($pages->hold(25), 'and its pages go on to its 100 credits');
        $this->assertFalse($pages->capRefused());
    }

    public function test_the_looks_ai_cap_lets_its_first_calls_through_and_stops_the_look_once_reached(): void
    {
        // The cap, less the room a pass keeps for its end, holds two page reading calls at their worst: the first is never refused.
        $reading = \App\Lib\Harvester\Money\WorstCost::installed()->readingCall();
        $this->assertGreaterThanOrEqual(2 * $reading, FirstLook::aiCapUsd() - EngineRunExecutor::passEndRoom(FirstLook::aiCapUsd()), 'two reading calls at their worst fit');
        $llm = new \App\Lib\Harvester\LlmMeter();
        $llm->setCapUsd(FirstLook::aiCapUsd());
        $llm->reserveUsd(EngineRunExecutor::passEndRoom(FirstLook::aiCapUsd()));
        $llm->endsBelow($reading);
        $first = $llm->hold($reading);
        $this->assertNotNull($first, 'the look\'s first call is made');
        // Each call answered at a realistic cost (about $0.006: 4,000 tokens in, 400 out on the reading model) until one no longer fits.
        $calls = 0;
        $llm->release($first);
        for ($i = 0; $i < 50 && !$llm->overBudget(); $i++) {
            $h = $llm->hold($reading);
            if ($h === null) { break; }
            $llm->record('reader', 'claude-haiku-5-5', 4000, 400, false);
            $llm->release($h);
            $calls++;
        }
        $this->assertGreaterThanOrEqual(3, $calls, 'a few pages read');
        $this->assertTrue($llm->overBudget(), 'then its AI is at its cap');
        $this->assertLessThanOrEqual(FirstLook::aiCapUsd(), $llm->usdSpent(), 'and never past it');
        // A reading model too dear for AI_USD (a self-hosted one): the cap is raised to the cent so two of its calls fit, never refused.
        $this->assertSame(FirstLook::AI_USD, FirstLook::aiCapUsd($reading), 'the committed reading model: AI_USD');
        foreach ([0.0189, 0.025, 0.165, 0.5] as $worst) {
            $cap = FirstLook::aiCapUsd($worst);
            $this->assertGreaterThanOrEqual(2 * $worst, $cap - EngineRunExecutor::passEndRoom($cap) + 1e-12, "a reading call of \$$worst at its worst");
            $less = $cap - 0.01;
            if ($cap > FirstLook::AI_USD) { $this->assertLessThan(2 * $worst, $less - EngineRunExecutor::passEndRoom($less), 'raised no more than it needs'); }
            $m = new \App\Lib\Harvester\LlmMeter();
            $m->setCapUsd($cap);
            $m->reserveUsd(EngineRunExecutor::passEndRoom($cap));
            $m->endsBelow($worst);
            $this->assertNotNull($m->hold($worst), "its first call at \$$cap");
        }
        $this->assertSame(0.41, FirstLook::aiCapUsd(0.165), "two calls of \$0.165 and the end's \$0.08");
        // At its cap the look stops, in both editions; a self-hosted pass of the run goes on without AI as before.
        $this->assertTrue(EngineRunExecutor::haltsOnAiCap(false, true));
        $this->assertTrue(EngineRunExecutor::haltsOnAiCap(true, true));
        $this->assertTrue(EngineRunExecutor::haltsOnAiCap(true, false));
        $this->assertFalse(EngineRunExecutor::haltsOnAiCap(false, false));
    }

    public function test_the_card_states_one_bound_the_look_never_spends_past(): void
    {
        // Hosted: one figure, its page credits and its AI cap at the account's rate (Ujeebu's rule, AiCredits).
        $balance = new \App\Lib\Account\Balance(30000, 'Plan', pricePerCreditUsd: 0.0002, aiMargin: 0.5);
        $hosted = new \App\Lib\Harvester\Service\Spend\SpendPricing(true, $balance);
        $ai = \App\Lib\Account\AiCredits::credits(FirstLook::aiCapUsd(), 0.0002, 0.5);
        $this->assertSame(500, $ai);
        $this->assertSame(FirstLook::CREDITS + $ai, FirstLook::creditsBound($hosted));
        $this->assertSame('Up to 10 rows and 600 credits.', FirstLook::limitsSaid($hosted));
        $this->assertSame('Look first: up to 10 rows and 600 credits.', FirstLook::offerSaid($hosted));
        // What the caps allow is what it says: its pages to their cap, its AI to its cap, as the account would be debited for them.
        $this->assertSame(FirstLook::creditsBound($hosted), FirstLook::CREDITS + \App\Lib\Account\AiCredits::fromBalance($balance, FirstLook::aiCapUsd()));
        $this->assertLessThanOrEqual(FirstLook::creditsBound($hosted), FirstLook::CREDITS + \App\Lib\Account\AiCredits::fromBalance($balance, FirstLook::aiCapUsd() - 0.0001), 'less AI, never more');
        // Hosted with no price yet: never a smaller figure as if it were the whole.
        $this->assertSame('Up to 10 rows and 100 credits plus AI, not priced yet.', FirstLook::limitsSaid(new \App\Lib\Harvester\Service\Spend\SpendPricing(true, null)));
        // Self-hosted: its credits and its AI in dollars (the person's own AI bill).
        $self = new \App\Lib\Harvester\Service\Spend\SpendPricing(false, null);
        $this->assertNull(FirstLook::creditsBound($self));
        $this->assertSame('Up to 10 rows, 100 credits and $0.05 of AI.', FirstLook::limitsSaid($self));
        $this->assertSame('Look first: up to 10 rows, 100 credits and $0.05 of AI.', FirstLook::offerSaid($self));
    }

    // ── Offered, taken, Proceed ─────────────────────────────────────────────

    public function test_the_card_offers_look_first_and_never_takes_one_by_itself(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        foreach (['high', 'medium', 'low'] as $confidence) {
            [$svc, $id] = $this->search($confidence, $this->executor(12, $passes), null, $this->queue($dispatched));
            $s = $svc->searchLoop()->begin($id, [], false, true);
            $this->assertSame('waiting', $s->status, $confidence);
            $this->assertTrue((bool) ($s->pending['review'] ?? false));
            $this->assertSame(['state' => FirstLook::OFFERED], $s->sample, 'offered, whatever the reading');
            $this->assertTrue(FirstLook::offered($s));
            $this->assertNull($svc->approvedPlan($id)->approvedAt, 'the plan waits for the person');
        }
        $this->assertCount(0, $dispatched, 'no pass started');
        $this->assertSame([], $passes);
    }

    public function test_look_first_takes_a_small_pass_before_the_run_that_approves_nothing_and_proceed_goes_on_from_there(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(12, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $s = $svc->searchLoop()->lookFirst($id);
        $this->assertTrue(FirstLook::running($s), 'the look waits for its worker');
        $this->assertCount(1, $dispatched);
        $this->assertSame(FirstLook::CYCLE, $svc->runs($id)[0]->cycle, 'numbered 0: before the run');
        $this->assertNull($svc->approvedPlan($id)->approvedAt, 'taking the look approves nothing');
        $svc->executeRun($dispatched[0]);

        $this->assertCount(1, $passes, 'the look ran');
        $this->assertEquals(['target_rows' => 10, 'max_credits' => 100, 'max_seconds' => 90], $passes[0]['budget'], 'with the look\'s limits');
        $s = $this->state($svc, $id);
        $this->assertSame('waiting', $s->status, 'the plan card waits for Proceed again');
        $this->assertTrue((bool) ($s->pending['review'] ?? false));
        $this->assertSame('Pass 2', $s->pending['step'], 'its estimate is the run\'s from here');
        $run = $svc->runs($id)[0];
        $this->assertSame(['state' => FirstLook::SHOWN, 'run' => $run->id, 'looks' => [$run->id]], $s->sample);
        $this->assertTrue(FirstLook::isPass($run), 'its pass says it is the look');
        $this->assertSame([FirstLook::CYCLE, true], [$run->cycle, (bool) ($run->summary[FirstLook::RUN_KEY] ?? false)]);
        $rows = $svc->rows($id, ['includeCut' => true]);
        $this->assertCount(12, $rows, 'its rows are the search\'s rows');
        $this->assertSame([$run->id], array_values(array_unique(array_map([FirstLook::class, 'runOf'], $rows))), 'each marked as the look\'s in its notes');
        $this->assertSame($run->id, FirstLook::shownRun($s));
        $this->assertNull($svc->approvedPlan($id)->approvedAt, 'its card waits: still nothing approved');
        $this->assertArrayNotHasKey('self_check', $svc->getDataset($id)->stats, 'no change for "the next run" after a look');
        $this->assertFalse(FirstLook::offered($s), 'one look a session');

        $svc->searchLoop()->approve($id);
        $this->assertNotNull($svc->approvedPlan($id)->approvedAt, 'Proceed approves the plan');
        $this->assertCount(2, $dispatched, 'Proceed starts the run\'s first pass');
        $svc->executeRun($dispatched[1]);
        $this->assertCount(2, $passes);
        $this->assertSame(1, $svc->getRun($dispatched[1])->cycle, 'run 1, the look aside');
        $this->assertSame($passes[0]['search'], $passes[1]['search'], 'in the same search session');
        $this->assertSame($passes[0]['epoch'], $passes[1]['epoch'], 'its frontier carried over, not started again: nothing is read twice');
        $this->assertSame(200 - 12, $passes[1]['budget']['target_rows'], 'the look\'s rows are the run\'s first: the row target counts them');
        // With the run's own limits: its time what the run has left (the look's seconds counted: TimeLimit::passSeconds).
        $this->assertGreaterThan(FirstLook::SECONDS, $passes[1]['budget']['max_seconds'], 'with the run\'s own limits');
        $this->assertLessThanOrEqual(1200, $passes[1]['budget']['max_seconds']);
        $this->assertNotSame(100, $passes[1]['budget']['max_credits'] ?? null);
        $after = $svc->rows($id, ['includeCut' => true]);
        $this->assertCount(24, $after, 'the look\'s rows stay');
        $this->assertCount(12, array_filter($after, static fn(DatasetRow $r): bool => FirstLook::runOf($r) === $run->id), 'and only they are the look\'s');
        $this->assertFalse(FirstLook::isPass($svc->getRun($dispatched[1])), 'the next pass is no look');
        $this->assertSame($svc->getDataset($id)->search['id'], $svc->getDataset($id)->stats['self_check']['search_id'] ?? null, 'the run\'s first pass is checked as a first pass');
    }

    public function test_proceed_without_a_look_approves_the_plan_and_drops_the_offer(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        [$svc, $id] = $this->search('medium', $this->executor(3, $passes));
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->approve($id);
        $this->assertNotNull($svc->approvedPlan($id)->approvedAt);
        $this->assertSame(1, end($passes) !== false ? $svc->runs($id)[count($svc->runs($id)) - 1]->cycle : null, 'its first pass is run 1');
        $this->assertNull($this->state($svc, $id)->sample, 'the offer went with its card');
        $this->assertFalse(FirstLook::offered($this->state($svc, $id)));
    }

    public function test_a_cut_look_row_steers_the_next_pass_as_a_cut_does(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $llm = (new FakeLlm())->pushExtract(['guidance' => 'no scraping libraries', 'exclude_rules' => [['field' => 'name', 'contains' => 'Scrapy']],
            'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        [$svc, $id] = $this->search('low', $this->executor(3, $passes), $llm);
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->lookFirst($id);
        $row = $svc->rows($id)[0];
        $svc->markRowsWithBefore($id, [$row->id], 'cut', [$row->id => 'A scraping library, not a table builder'], [$row->id => 'wrong_entity'], 'local');
        $calls = count($llm->calls);

        $svc->searchLoop()->approve($id);
        $this->assertCount($calls + 1, $llm->calls, 'Proceed\'s pass read the marks');
        $this->assertStringContainsString('A scraping library, not a table builder', json_encode($llm->calls[$calls]), 'with the reason given');
        $this->assertSame('no scraping libraries', $svc->steeringProfile($id)?->guidance, 'and the search is steered by it');
    }

    public function test_skip_the_look_lets_the_run_go_on_without_waiting_and_approves_the_plan(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $s = $svc->searchLoop()->lookFirst($id);
        $this->assertTrue(FirstLook::running($s), 'the look waits for its worker');
        $this->assertCount(1, $dispatched);

        $s = $svc->searchLoop()->skipLook($id);
        $this->assertSame('running', $s->status);
        $this->assertSame(['state' => FirstLook::SKIPPED], $s->sample);
        $this->assertNotNull($svc->approvedPlan($id)->approvedAt, 'the run goes on: approved by the person');

        $svc->executeRun($dispatched[0]);
        $this->assertSame(200, $passes[0]['budget']['target_rows'], 'skipped before it started: the run\'s own pass');
        $this->assertSame(1, $svc->runs($id)[count($svc->runs($id)) - 1]->cycle, 'numbered as the run\'s first');
        $this->assertSame([null], array_values(array_unique(array_map([FirstLook::class, 'runOf'], $svc->rows($id)))), 'its rows are no look\'s');
        $this->assertSame('running', $this->state($svc, $id)->status, 'it went on: no card waits');
        $this->assertCount(2, $dispatched, 'the next pass was started');
    }

    public function test_skip_while_the_look_runs_goes_on_after_it_and_once_its_card_waits_skip_is_proceed(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        $svcRef = null;
        $skip = static function () use (&$svcRef, &$id): void { $svcRef->searchLoop()->skipLook($id); };
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes, $skip), null, $this->queue($dispatched));
        $svcRef = $svc;
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->lookFirst($id);
        $svc->executeRun($dispatched[0]);   // the person skips while it runs
        $this->assertEquals(['target_rows' => 10, 'max_credits' => 100, 'max_seconds' => 90], $passes[0]['budget'], 'the pass had started as the look');
        $this->assertSame('running', $this->state($svc, $id)->status, 'it ends and the run goes on, no card waits');
        $this->assertCount(2, $dispatched);

        // Another search whose look ended: its card waits, and Skip is Proceed.
        $passes2 = [];
        [$svc2, $id2] = $this->search('medium', $this->executor(4, $passes2));
        $svc2->searchLoop()->begin($id2, [], false, true);
        $svc2->searchLoop()->lookFirst($id2);
        $this->assertSame('waiting', $this->state($svc2, $id2)->status);
        $svc2->searchLoop()->skipLook($id2);
        $this->assertGreaterThan(1, count($passes2), 'the run went on (inline here: pass after pass)');
        $this->assertSame(200 - 4, $passes2[1]['budget']['target_rows'], 'as Proceed: the run\'s own pass, the look\'s rows its first');
    }

    public function test_pausing_during_the_look_ends_it_and_resume_goes_on_as_the_run(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->lookFirst($id);
        $s = $svc->searchLoop()->pause($id);
        $this->assertSame('paused', $s->status);
        $this->assertSame(FirstLook::SKIPPED, $s->sample['state']);
        $svc->searchLoop()->resume($id);
        $this->assertFalse(FirstLook::running($this->state($svc, $id)), 'no look any more');
        $svc->executeRun($dispatched[count($dispatched) - 1]);
        $this->assertSame(200, end($passes)['budget']['target_rows'], 'the pass Resume started is one of the run, never a look');
    }

    // ── Cancel ──────────────────────────────────────────────────────────────

    public function test_cancel_while_the_look_runs_stops_it_and_leaves_nothing_going(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->lookFirst($id);
        $svc->searchLoop()->stop($id);   // the card's Cancel
        $s = $this->state($svc, $id);
        $this->assertSame(['done', 'stopped_by_user', null], [$s->status, $s->stopReason, $s->pending]);
        $this->assertSame(['state' => FirstLook::SKIPPED], $s->sample, 'the look is over');
        $this->assertFalse(FirstLook::running($s) || FirstLook::offered($s) || FirstLook::shownRun($s) !== null, 'no look says it goes on');
        $this->assertNotSame(\App\Lib\Harvester\Domain\RunStatus::Running, $svc->runs($id)[0]->status, 'its pass is not running');
        $this->assertSame(0, (new \App\Lib\Harvester\Service\SearchListing($svc))->runningCount(WorkspaceContext::default()), 'nothing counts as running');
        $this->assertNull($svc->approvedPlan($id)->approvedAt, 'nothing approved');
        $s = $svc->searchLoop()->findMore($id);
        $this->assertNotSame(FirstLook::RUNNING, $s->sample['state'] ?? null, 'Find more takes no look by itself');
    }

    public function test_cancel_after_the_look_leaves_nothing_going_and_no_change_for_a_next_run(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes));
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->lookFirst($id);
        $this->assertNotNull(FirstLook::shownRun($this->state($svc, $id)), 'its rows wait on the card');
        $svc->searchLoop()->stop($id);
        $s = $this->state($svc, $id);
        $this->assertSame(['done', 'stopped_by_user', null], [$s->status, $s->stopReason, $s->pending]);
        $this->assertNull(FirstLook::shownRun($s), 'no card waits with its rows');
        $this->assertFalse(FirstLook::running($s) || FirstLook::offered($s));
        $this->assertSame(0, (new \App\Lib\Harvester\Service\SearchListing($svc))->runningCount(WorkspaceContext::default()));
        $this->assertArrayNotHasKey('self_check', $svc->getDataset($id)->stats, 'no "Kept for run 2" change to undo');
        $this->assertNull($svc->approvedPlan($id)->approvedAt);
    }

    // ── No look ─────────────────────────────────────────────────────────────

    public function test_an_account_that_cannot_cover_the_look_takes_none_and_the_card_waits_as_it_was(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        [$svc, $id] = $this->search('low', $this->executor(5, $passes), null, null, static function (string $dir): void {
            // The provider's balance as the Credits page last read it: 40 credits left.
            (new \App\Lib\Settings\SettingsStore($dir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
            mkdir($dir . '/cache');
            file_put_contents($dir . '/cache/credits-default.json', json_encode(['plan' => 'x', 'used' => 960, 'quota' => 1000, 'remaining' => 40]));
        });
        $svc->searchLoop()->begin($id, [], false, true);
        $this->assertNull($svc->searchLoop()->lookFirst($id), 'refused: 40 credits left, it takes up to 100');
        $this->assertSame([], $passes, 'nothing ran');
        $s = $this->state($svc, $id);
        $this->assertSame('waiting', $s->status);
        $this->assertTrue(FirstLook::offered($s), 'the card as it was: Proceed works');
    }

    public function test_off_by_default_nothing_is_offered_and_the_search_plans_and_waits_as_before(): void
    {
        $this->assertFalse(Parked::switches()[FirstLook::SWITCH]['on'], 'parked: off as committed');
        $this->assertFalse(FirstLook::on());
        $passes = [];
        [$svc, $id] = $this->search('low', $this->executor(5, $passes));
        $s = $svc->searchLoop()->begin($id, [], false, true);
        $this->assertSame([], $passes, 'no look');
        $this->assertSame('waiting', $s->status);
        $this->assertSame(['step', 'review', 'crosses'], array_slice(array_keys($s->pending), 0, 3));
        $this->assertNull($s->sample);
        $this->assertArrayNotHasKey('sample', $s->toArray(), 'nothing of it is kept');
        $this->assertEquals($s->toArray(), $svc->searchLoop()->lookFirst($id)?->toArray(), 'nothing offered: Look first changes nothing');
        $this->assertSame([], $passes);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A search planned, its plan the search's but not yet approved by the person (as planning leaves it), its reading of
     * $confidence ("tools similar to ScourJet and Exa"), up to 200 rows, in a storage of its own ($storage prepares it).
     * @return array{RunService, string}
     */
    private function search(string $confidence = 'medium', ?RunExecutor $exec = null, ?FakeLlm $llm = null, ?RunDispatcher $dispatcher = null, ?\Closure $storage = null): array
    {
        $dir = $this->dir . '/' . bin2hex(random_bytes(4));
        mkdir($dir);
        if ($storage !== null) { $storage($dir); }
        $svc = RunServiceFactory::fileBacked($dir, $llm, $exec, $dispatcher ?? false, new FileCancellationStore($dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Tools similar to ScourJet and Exa', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']]);
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, ['max_rows' => 200]),
            'sources' => $d->sources + ['understanding' => ['kind' => 'web data collection tool', 'criteria' => 'collects web data and returns structured rows',
                'relation' => 'similar to', 'subject' => 'ScourJet and Exa', 'confidence' => $confidence]]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['tools like Exa websets', 'web data to table tools']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id, false);
        return [$svc, $ds->id];
    }

    /**
     * Each pass writes $rows new rows and records its engine budget (EngineRunExecutor::passBudget), its search session and its
     * frontier's epoch in $passes; $during runs inside the pass (the person acting while it runs).
     */
    private function executor(int $rows, array &$passes, ?\Closure $during = null): RunExecutor
    {
        return new class($rows, $passes, $during, $this) implements RunExecutor {
            private array $passes;
            public function __construct(private int $rows, array &$passes, private ?\Closure $during, private FirstLookTest $t) { $this->passes = &$passes; }
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $n = count($this->passes) + 1;
                $this->passes[] = ['budget' => array_intersect_key(EngineRunExecutor::passBudget($d), ['target_rows' => 0, 'max_credits' => 0, 'max_seconds' => 0]),
                    'search' => (string) ($d->search['id'] ?? ''), 'epoch' => $this->t->epochOf($d)];
                if ($this->during !== null) { ($this->during)(); }
                $tools = ['Apify', 'Zyte', 'Firecrawl', 'Scrapy', 'Bright Data', 'Diffbot', 'Octoparse', 'ParseHub', 'Import.io', 'Browse AI', 'Exa', 'Kadoa'];
                for ($i = 0; $i < $this->rows; $i++) {
                    $name = ($tools[$i] ?? 'Tool ' . $i) . ' ' . $n;
                    $onRow(['name' => $name, 'website' => strtolower(str_replace([' ', '.'], '', $name)) . '.example'], ['url' => 'https://list' . $n . '.example/' . $i]);
                }
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
    }

    /** The frontier's epoch the pass reads (FrontierService: a new search starts it again, with a new epoch). */
    public function epochOf(Dataset $d): string
    {
        $files = glob($this->dir . '/*/frontier/' . $d->id . '.json') ?: [];
        return $files === [] ? '' : (string) (json_decode((string) file_get_contents($files[0]), true)['epoch'] ?? '');
    }

    /** A dispatcher that leaves each pass queued, its run id kept in $runs. */
    private function queue(\ArrayObject $runs): RunDispatcher
    {
        return new class($runs) implements RunDispatcher {
            public function __construct(private \ArrayObject $runs) {}
            public function dispatch(string $runId): void { $this->runs->append($runId); }
        };
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }
}
