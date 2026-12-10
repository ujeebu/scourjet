<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{WorkspaceContext, Dataset, PlanVersion, PlanStatus, RunStage, SearchState};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunExecutor, SearchLoop, EngineRunExecutor};
use App\Lib\Harvester\JobConfig;
use PHPUnit\Framework\TestCase;

/**
 * Rows and credits may have no limit; time always has one (Simo, 2026-12-10: "unlimited credits (ofc limited by plan
 * limits), or unlimited rows. The only thing that user would always have to constrain would be time."). A search with no
 * credit limit never asks about credits and reads in passes of the engine's default credits until its time, its balance or
 * its sources end it; one with no row limit goes past the figure it had. At its credit limit the person may give a new one,
 * or none, and it holds for the rest of the search ("so I am not asked every time").
 */
final class NoLimitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_nolimit_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    /** Passes of 3 new rows and 10 credits each, for $productive passes; nothing after (two of those end it: exhausted). */
    private function executor(int $productive): RunExecutor
    {
        return new class($productive) implements RunExecutor {
            public int $calls = 0;
            /** @var list<array<string, mixed>> the budget each pass was given */
            public array $budgets = [];
            public function __construct(private int $productive) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $this->calls++;
                $this->budgets[] = EngineRunExecutor::passBudget($d);
                if ($this->calls <= $this->productive) {
                    $onEvent(RunStage::Search, 'progress', 'searching', 10.0, []);
                    for ($i = 0; $i < 3; $i++) { $onRow(['name' => "R{$this->calls}-{$i}"], ['url' => "https://h{$this->calls}.example/{$i}"]); }
                }
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
    }

    /** @return array{RunService, string} */
    private function ready(RunExecutor $exec): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    private function loop(RunService $svc): SearchLoop
    {
        $loop = $svc->searchLoop();
        $this->assertInstanceOf(SearchLoop::class, $loop);
        return $loop;
    }

    public function test_with_no_credit_limit_it_never_asks_and_reads_in_default_passes_until_its_sources_end(): void
    {
        $exec = $this->executor(4);
        [$svc, $id] = $this->ready($exec);
        $state = $this->loop($svc)->begin($id, ['max_credits' => 20, 'ask_credits' => 20, SearchState::NO_CREDIT_LIMIT => true]);

        $this->assertSame(['done', 'exhausted'], [$state->status, $state->stopReason], 'past its old 20 credits, never asked');
        $this->assertSame(6, $exec->calls, 'four passes with rows, then two with none');
        $this->assertEqualsWithDelta(40.0, $state->credits, 0.001);
        $this->assertSame([JobConfig::DEFAULT_MAX_CREDITS], array_values(array_unique(array_column($exec->budgets, 'max_credits'))));
        $this->assertFalse(SearchLoop::creditCapReached($state));
    }

    public function test_with_no_row_limit_it_goes_past_the_figure_it_had(): void
    {
        $exec = $this->executor(4);
        [$svc, $id] = $this->ready($exec);
        $state = $this->loop($svc)->begin($id, ['max_rows' => 5, SearchState::NO_ROW_LIMIT => true]);

        $this->assertSame(['done', 'exhausted'], [$state->status, $state->stopReason]);
        $this->assertSame(12, $svc->visibleRowCount($id), 'no row held back past the old 5');
        $this->assertSame([], array_values(array_filter(array_column($exec->budgets, 'target_rows'))), 'no pass has a row target');
        $this->assertNull(SearchState::rowLimit($state->limits));
    }

    public function test_a_new_limit_given_at_the_question_holds_for_this_search_and_its_next_runs(): void
    {
        $exec = $this->executor(20);
        [$svc, $id] = $this->ready($exec);
        $loop = $this->loop($svc);
        $state = $loop->begin($id, ['max_credits' => 20, 'ask_credits' => 20]);
        $this->assertSame(['waiting', 'credits'], [$state->status, $state->pending['crosses'] ?? null]);

        $state = $loop->approve($id, true, 60);
        $this->assertSame([60, 60], [(int) $state->limits['ask_credits'], (int) $state->limits['max_credits']]);
        $this->assertSame(['waiting', 'credits'], [$state->status, $state->pending['crosses'] ?? null], 'it asks again only past the new limit');
        $this->assertEqualsWithDelta(60.0, $state->credits, 0.001);
        $budget = $svc->getDataset($id)->budget;
        $this->assertSame([60, 60], [(int) $budget['ask_credits'], (int) $budget['max_credits']], 'saved as Setup saves it');

        $state = $loop->approve($id, true, null);
        $this->assertSame(['done', 'exhausted'], [$state->status, $state->stopReason], 'no limit: never asked again');
        $this->assertTrue($svc->getDataset($id)->budget[SearchState::NO_CREDIT_LIMIT] ?? false);
        $this->assertSame(22, $exec->calls);

        // Find more starts with what was given: no credit limit.
        $this->assertFalse(SearchState::creditsLimited(SearchLoop::limitsOfBudget($svc->getDataset($id)->budget)));
    }

    public function test_a_limit_set_again_replaces_the_lifted_one(): void
    {
        $this->assertSame(['max_rows' => 40, SearchState::NO_ROW_LIMIT => true], array_intersect_key(SearchLoop::budgetFromLimits(['max_rows' => 40, SearchState::NO_ROW_LIMIT => true]), ['max_rows' => 1, SearchState::NO_ROW_LIMIT => 1]));
        $saved = SearchLoop::limitsOfBudget(['max_rows' => 40]);
        $this->assertSame([false, false], [$saved[SearchState::NO_ROW_LIMIT], $saved[SearchState::NO_CREDIT_LIMIT]], 'always said, so it replaces an earlier session\'s');
        $this->assertSame(40, SearchState::rowLimit(array_replace([SearchState::NO_ROW_LIMIT => true, 'max_rows' => 9], $saved)));
        $this->assertNull(SearchState::rowLimitOf([], ['max_rows' => 40, SearchState::NO_ROW_LIMIT => true]));
        $this->assertSame(40, SearchState::rowLimitOf(['limits' => ['max_rows' => 40]], [SearchState::NO_ROW_LIMIT => true]), 'the session\'s own once begun');
    }
}
