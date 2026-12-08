<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, StrategyProposals, Workbook};
use App\Test\Support\{SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * Changes between runs are proposals (spec item 2, behind change_cards): the workbook state lists the open ones for the
 * card and no longer says the self-check's proposed record as an adjustment with Undo; an applied search is the next
 * run's plan, a new version (PlanWorkflow::reviseForChange, the one path a change is applied by), the plan's seeds and
 * their steps kept. With the switch off the state is as it was. The page itself: BetweenRunProposalsBrowserTest.
 */
final class BetweenRunProposalsTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private const ADD = ['id' => 'a1b2c3d4e5f6', 'kind' => 'add_query', 'query' => 'dentists maarif', 'label' => "Search also: 'dentists maarif'",
        'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
    private const LOWER = ['id' => '0f1e2d3c4b5a', 'kind' => 'lower_host', 'host' => 'example.org', 'label' => 'Read last: example.org',
        'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];

    private string $dir;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = TestDir::make('sj_between_runs_');
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $dispatcher);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TestDir::remove($this->dir, 'sj_between_runs_');
    }

    public function test_with_change_cards_the_state_lists_the_proposals_and_a_proposed_record_is_not_an_adjustment(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $this->assertFalse(StrategyProposals::on(), 'strategy_approval stays off (preflight C15)');
        $id = $this->doneWithProposals(true);
        $st = (new Workbook($this->svc))->snapshot($id)['state'];
        $this->assertSame(['a1b2c3d4e5f6', '0f1e2d3c4b5a'], array_column($st['proposals'], 'id'));
        $this->assertSame(2, $st['nextRun']);
        $this->assertSame(['Suggested for run 2', 'The planner suggests these changes after run 1. Nothing changes until you apply them.'],
            [$st['proposalCard']['title'], $st['proposalCard']['hint']], 'for run 2, after run 1: the self-check\'s run');
        $this->assertNull($st['adjusted'], 'no "Rules adjusted after run 1" with Undo: nothing was adjusted');
        // A record of changes the self-check made (one made with the switch off) is still said.
        $made = $this->doneWithProposals(false);
        $this->assertSame(['1 more web search: dentists maarif'], (new Workbook($this->svc))->snapshot($made)['state']['adjusted']['changes']);
    }

    public function test_with_the_switch_off_the_state_is_as_it_was(): void
    {
        $id = $this->doneWithProposals(false);
        $st = (new Workbook($this->svc))->snapshot($id)['state'];
        $this->assertSame([], $st['proposals']);
        $this->assertSame(['', []], [$st['proposalCard']['title'], $st['proposalCard']['items']], 'no card: it stays hidden');
        $this->assertSame(['after' => 1, 'changes' => ['1 more web search: dentists maarif'], 'undone' => false], $st['adjusted']);
        $this->assertNull($st['runAdjusted'], 'no run uses them yet');
    }

    public function test_an_applied_search_is_the_next_runs_plan_with_the_plans_seeds_and_their_steps(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $id = $this->doneWithProposals(true);
        $seed = ['tool' => 'scrape.css', 'params' => ['url' => 'https://list.example/dentists'], 'purpose' => 'A listing the plan reads'];
        $serp = ['tool' => 'serp.google', 'params' => ['q' => 'dentists casablanca'], 'purpose' => 'The search'];
        $v1 = $this->svc->approvedPlan($id);
        $plans = new FilePlanVersionRepository($this->dir . '/plans');
        $plans->save($v1->with(['body' => array_replace($v1->body, ['seeds' => ['https://list.example/dentists'], 'sources' => [$seed, $serp]])]));

        $this->assertSame(['accepted' => ['a1b2c3d4e5f6'], 'skipped' => []], $this->svc->answerProposals($id, ['a1b2c3d4e5f6']));

        $v2 = $this->svc->approvedPlan($id);
        $this->assertSame([$v1->version + 1, PlanStatus::Approved, 'proposal'], [$v2->version, $v2->status, $v2->provenance['source'] ?? null]);
        $this->assertSame(['dentists casablanca', 'dentists maarif'], $v2->body['queries']);
        $this->assertSame([['https://list.example/dentists'], [$seed, $serp], 'place'], [$v2->body['seeds'], $v2->body['sources'], $v2->body['entity_type']]);
        $old = $plans->find($v1->id);
        $this->assertSame([PlanStatus::Superseded, ['dentists casablanca']], [$old->status, $old->body['queries']], 'run 1 keeps the plan it ran');
        $this->assertSame(['0f1e2d3c4b5a'], array_column($this->svc->openProposals($id), 'id'));
    }

    public function test_apply_all_makes_one_version_and_keeps_what_changed_for_the_next_run(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $id = $this->doneWithProposals(true);
        $drop = ['id' => 'd4d4d4d4d4d4', 'kind' => 'drop_query', 'query' => 'dentists casablanca', 'label' => "Stop searching: 'dentists casablanca'",
            'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
        $add2 = ['id' => 'e5e5e5e5e5e5', 'kind' => 'add_query', 'query' => 'dental clinic anfa', 'label' => "Search also: 'dental clinic anfa'",
            'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [...$d->stats['proposals'], $drop, $add2]])]);
        $v1 = $this->svc->approvedPlan($id);

        $this->svc->answerProposals($id, ['all']);

        $plans = (new FilePlanVersionRepository($this->dir . '/plans'))->forDataset($id);
        $this->assertCount(2, $plans, 'two searches added and one dropped: one new version, not one a search');
        $v2 = $this->svc->approvedPlan($id);
        $this->assertSame([$v1->version + 1, ['dentists maarif', 'dental clinic anfa']], [$v2->version, $v2->body['queries']]);
        $kept = $this->svc->getDataset($id)->stats['plan_change_applied'];
        $this->assertSame([$v1->id, $v2->id, 2], [$kept['from_plan'], $kept['to_plan'], $kept['run']], 'for run 2, the next');
        $this->assertSame([['Searches', '1 search replaced by 2'], ['Read last', 'example.org']], array_map(static fn(array $c): array => [$c['what'], $c['to']], $kept['changes']));
    }

    public function test_a_proposal_that_makes_no_version_is_kept_as_changed_too_and_a_waiting_plan_is_priced_again(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $id = $this->doneWithProposals(true);
        // Run 1 measured its pages, so Find more's card can be priced afresh (with none measured, the card keeps the figure it
        // was priced with: Estimates::nextRun, SearchLoop::repriceReview).
        $run = $this->svc->runs($id)[0];
        (new FileRunRepository($this->dir . '/runs'))->save($run->with(['summary' => $run->summary + ['pages' => 30]]));
        $this->svc->searchLoop()->findMore($id, true, true);   // run 2 waits on its plan-ready card
        $plan = $this->svc->approvedPlan($id);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['search' => array_replace($d->search, ['pending' => array_replace($d->search['pending'], ['est_credits' => 1.0])])]);

        $this->svc->answerProposals($id, [self::LOWER['id']]);

        $kept = $this->svc->getDataset($id)->stats['plan_change_applied'];
        $this->assertSame([$plan->id, $plan->id, 2, [['key' => 'read_last', 'what' => 'Read last', 'from' => '', 'to' => 'example.org', 'detail' => []]]],
            [$kept['from_plan'], $kept['to_plan'], $kept['run'], $kept['changes']], 'no new version: the same plan on both sides');
        $this->assertSame($plan->id, $this->svc->approvedPlan($id)->id);
        $pending = $this->svc->getDataset($id)->search['pending'];
        $this->assertTrue(!empty($pending['review']));
        $this->assertNotSame(1.0, (float) ($pending['est_credits'] ?? 0.0), 'priced again (SearchLoop::repriceReview)');

        // A search applied next, on the same plan for the same run: one record, its lines in the order applied.
        $this->svc->answerProposals($id, [self::ADD['id']]);
        $kept = $this->svc->getDataset($id)->stats['plan_change_applied'];
        $this->assertSame([$plan->id, $this->svc->approvedPlan($id)->id, ['Read last', 'Searches']], [$kept['from_plan'], $kept['to_plan'], array_column($kept['changes'], 'what')]);
    }

    /** SearchStates::done (run 1 done) with the two proposals open and the self-check's record: proposed, or (false) applied. */
    private function doneWithProposals(bool $proposed): string
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $search = (string) $this->svc->getDataset($id)->search['id'];
        $record = ['search_id' => $search, 'pass' => 1, 'at' => '2026-11-21T09:00:00Z', 'used_llm' => true, 'findings' => [], 'undone' => false] + ($proposed
            ? ['adjustments' => [], 'proposed' => [self::ADD['id'], self::LOWER['id']], 'note' => 'Proposed after pass 1: 2 changes for you to accept or skip.']
            : ['adjustments' => [['kind' => 'add_queries', 'queries' => ['dentists maarif'], 'why' => '']], 'note' => 'Adjusted after pass 1: added 1 search (dentists maarif).']);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [self::ADD, self::LOWER], 'self_check' => $record])]);
        return $id;
    }
}
