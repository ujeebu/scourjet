<?php
namespace Test\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, SearchState, TimeLimit, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunExecutor, RunService, RunServiceFactory, SearchLoop};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * One time limit a run (operator 2026-11-24): a run, what Proceed or Find more starts, is one search session of one or more
 * passes; it ends with max_time once its passes have run its limit (20 minutes unless the search sets another, at most 24
 * hours), and Find more starts the next one. Each pass's deadline is the time its run has left, so no pass outlives it.
 */
final class SearchTimeLimitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_timelimit_');
    }

    protected function tearDown(): void
    {
        Clock::runFrom(null);
        TestDir::remove($this->dir, 'sj_timelimit_');
    }

    /**
     * Each pass takes $seconds (the clock moves on while it runs) and adds 3 new rows; the deadline each pass was given (its
     * engine budget's max_seconds, as EngineRunExecutor makes it) is kept in $deadlines.
     */
    private function executor(int $seconds, array &$deadlines): RunExecutor
    {
        return new class($seconds, $deadlines) implements RunExecutor {
            public int $calls = 0;
            /** @var list<int> */
            private array $deadlines;
            public function __construct(private int $seconds, array &$deadlines) { $this->deadlines = &$deadlines; }
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $this->calls++;
                $this->deadlines[] = (int) EngineRunExecutor::passBudget($d)['max_seconds'];
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                for ($i = 0; $i < 3; $i++) { $onRow(['name' => "R{$this->calls}-{$i}-" . bin2hex(random_bytes(3))], ['url' => "https://h{$this->calls}.example/{$i}"]); }
                Clock::runFrom(Clock::now() + $this->seconds);   // the pass ran this long
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
    }

    /** @return array{RunService, string} */
    private function ready(RunExecutor $exec, array $budget = []): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        if ($budget !== []) { $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, $budget)]); }
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    public function test_a_run_ends_at_its_time_limit_with_max_time_and_find_more_starts_the_next(): void
    {
        $deadlines = [];
        [$svc, $id] = $this->ready($exec = $this->executor(500, $deadlines), TimeLimit::onBudget([], 1200));
        $state = $svc->searchLoop()->begin($id, ['max_passes' => 10, 'max_rows' => 1000]);

        // 500 s a pass: after the third the run has used 1,500 s of its 1,200.
        $this->assertSame(3, $exec->calls);
        $this->assertSame('done', $state->status);
        $this->assertSame('max_time', $state->stopReason);
        // The passes' 1,500 s, plus the test's own wall-clock second when it crosses one.
        $this->assertEqualsWithDelta(1500, $state->activeSeconds, 2);
        $this->assertSame('Reached the time limit', \App\Lib\Harvester\Service\SearchCopy::stopReason('max_time'));
        // Each pass was given the time its run had left, never more than the limit: no pass outlives the run.
        $this->assertEqualsWithDelta([1200, 700, 200], $deadlines, 2, 'each pass gets what its run has left; a wall-clock second may tick between the start of the run and the budget of a pass');

        // Find more: a new run, with the whole limit again.
        $more = $svc->searchLoop()->findMore($id);
        $this->assertNotSame($state->id, $more->id);
        $this->assertSame(6, $exec->calls, 'three more passes');
        $this->assertSame('max_time', $more->stopReason);
        $this->assertEqualsWithDelta([1200, 700, 200, 1200, 700, 200], $deadlines, 2);
    }

    public function test_a_search_that_sets_nothing_runs_twenty_minutes_and_one_set_keeps_its_value_within_72_hours(): void
    {
        // A new search sets nothing: its budget has no time limit, its run the default.
        $deadlines = [];
        [$svc, $id] = $this->ready($this->executor(1300, $deadlines));
        $this->assertFalse(TimeLimit::isSet($svc->getDataset($id)->budget));
        $s = $svc->searchLoop()->begin($id, ['max_passes' => 5]);
        $this->assertSame(1200, $s->limits['max_seconds']);
        $this->assertEqualsWithDelta([1200], $deadlines, 2);
        $this->assertSame('max_time', $s->stopReason);

        // An old record: saved with the old default (30 minutes) as every search was. It set nothing: 20 minutes.
        $deadlines = [];
        [$svc, $id] = $this->ready($this->executor(1300, $deadlines), ['max_seconds' => 1800]);
        $this->assertSame(1200, $svc->searchLoop()->begin($id, ['max_passes' => 5])->limits['max_seconds']);
        $this->assertEqualsWithDelta([1200], $deadlines, 2);

        // One an admin or person set: kept (45 minutes), and 72 hours at most (96 hours is 72).
        $deadlines = [];
        [$svc, $id] = $this->ready($this->executor(1300, $deadlines), ['max_seconds' => 2700]);
        $s = $svc->searchLoop()->begin($id, ['max_passes' => 5]);
        $this->assertSame(2700, $s->limits['max_seconds']);
        // Its third pass runs on the 100 s its time limit leaves: only that limit ends it (no time checkpoint of its own).
        $this->assertSame([2700, 1400, 100], $deadlines);
        $deadlines = [];
        [$svc, $id] = $this->ready($this->executor(300000, $deadlines), ['max_seconds' => 345600]);
        $this->assertSame(259200, $svc->searchLoop()->begin($id, ['max_passes' => 5])->limits['max_seconds']);
        $this->assertSame([259200], $deadlines);
        // Set from now on, 30 minutes is 30 minutes.
        $deadlines = [];
        [$svc, $id] = $this->ready($this->executor(1300, $deadlines), TimeLimit::onBudget([], 1800));
        $this->assertSame(1800, $svc->searchLoop()->begin($id, ['max_passes' => 5])->limits['max_seconds']);
        $this->assertSame([1800, 500], $deadlines);
    }

    public function test_a_new_search_saves_no_time_limit_and_one_given_is_saved_marked(): void
    {
        $this->assertArrayNotHasKey('max_seconds', SearchLoop::defaultBudget(), 'a new search sets nothing: it gets the default');
        $this->assertSame(500, SearchLoop::defaultBudget()['max_rows']);
        $b = SearchLoop::defaultBudget(['max_seconds' => 3600]);
        $this->assertSame([3600, true], [$b['max_seconds'], $b[TimeLimit::SET_KEY]]);
        $this->assertSame(100000, SearchLoop::budgetFromLimits(['max_seconds' => 100000])['max_seconds'], 'within 72 hours');
        $this->assertSame(259200, SearchLoop::budgetFromLimits(['max_seconds' => 300000])['max_seconds'], 'clamped');
    }

    public function test_find_more_takes_the_setting_not_the_last_runs_limit(): void
    {
        $deadlines = [];
        [$svc, $id] = $this->ready($this->executor(100, $deadlines));
        // A run of an old record: its session kept the old default, 30 minutes.
        $state = SearchState::fresh(['max_seconds' => 1800])->with(['status' => 'done', 'stopReason' => 'exhausted']);
        $svc->updateDataset($id, ['search' => $state->toArray()]);
        $this->assertSame(1200, $svc->searchLoop()->findMore($id)->limits['max_seconds'], 'the setting (none: the default), not the old run\'s');
    }

    public function test_a_run_whose_time_ran_out_meanwhile_ends_instead_of_starting_a_pass(): void
    {
        $deadlines = [];
        [$svc, $id] = $this->ready($exec = $this->executor(100, $deadlines));
        // Waiting on a decision after 900 s, its limit lowered to 10 minutes meanwhile (the plan card, Setup): Go ahead ends it.
        $waiting = SearchState::fresh(['max_seconds' => 600])->with(['status' => 'waiting', 'activeSeconds' => 900, 'passes' => 3,
            'pending' => ['step' => 'Pass 4', 'est_credits' => 10.0, 'est_seconds' => 60.0, 'crosses' => 'credits']]);
        $svc->updateDataset($id, ['search' => $waiting->toArray()]);
        $s = $svc->searchLoop()->approve($id);
        $this->assertSame(['done', 'max_time'], [$s->status, $s->stopReason]);
        $this->assertSame(0, $exec->calls, 'no pass started');

        // Paused, then Resume with no time left: the same.
        $svc->updateDataset($id, ['search' => $waiting->with(['status' => 'paused', 'pending' => null])->toArray()]);
        $s = $svc->searchLoop()->resume($id);
        $this->assertSame(['done', 'max_time'], [$s->status, $s->stopReason]);
        $this->assertSame(0, $exec->calls);

        // With time left, Resume runs a pass given what is left.
        $svc->updateDataset($id, ['search' => $waiting->with(['status' => 'paused', 'pending' => null, 'activeSeconds' => 400])->toArray()]);
        $svc->searchLoop()->resume($id);
        // What is left (200 s), less the test's own wall-clock second when it crosses one.
        $this->assertEqualsWithDelta(200, $deadlines[0], 2);
    }
}
