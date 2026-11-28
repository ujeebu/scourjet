<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, ScheduledRuns};
use PHPUnit\Framework\TestCase;

/** The scheduler's due-run start (bin/scourjet-scheduler.php), network-free. */
final class ScheduledRunsTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private RunDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_sched_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->dispatcher = new class implements RunDispatcher {
            public array $dispatched = [];
            public function dispatch(string $runId): void { $this->dispatched[] = $runId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $this->dispatcher, new FileCancellationStore($this->dir . '/cancel'));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function seed(?SearchState $search): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'OLED TV prices', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['oled tv']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $patch = ['schedule' => ['enabled' => true, 'frequency' => 'weekly', 'time' => '09:00']];
        if ($search !== null) { $patch['search'] = $search->toArray(); }
        $this->svc->updateDataset($ds->id, $patch);
        return $ds->id;
    }

    private function monday(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-09 10:00', new \DateTimeZone('UTC'));
    }

    private function state(string $id): SearchState
    {
        return SearchState::fromArray($this->svc->getDataset($id)->search);
    }

    public function test_a_due_done_search_finds_more_inside_the_search_state_machine(): void
    {
        $done = SearchState::fresh(['max_passes' => 3])->with(['status' => 'done', 'stopReason' => 'max_passes']);
        $id = $this->seed($done);

        $this->assertSame('started', (new ScheduledRuns($this->svc))->startIfDue($id, $this->monday()));

        $state = $this->state($id);
        $this->assertSame('running', $state->status);
        $this->assertNotSame($done->id, $state->id);
        $this->assertSame(3, $state->limits['max_passes']);
        $runs = $this->svc->runs($id);
        $this->assertCount(1, $runs);
        $this->assertSame($state->id, $runs[0]->summary['search_id']);
    }

    public function test_a_due_dataset_without_a_search_begins_one(): void
    {
        $id = $this->seed(null);

        $this->assertSame('started', (new ScheduledRuns($this->svc))->startIfDue($id, $this->monday()));

        $this->assertSame('running', $this->state($id)->status);
        $this->assertSame($this->state($id)->id, $this->svc->runs($id)[0]->summary['search_id']);
    }

    public function test_a_paused_or_waiting_search_is_left_for_the_user(): void
    {
        foreach (['paused', 'waiting'] as $status) {
            $id = $this->seed(SearchState::fresh([])->with(['status' => $status]));
            $this->assertSame('busy', (new ScheduledRuns($this->svc))->startIfDue($id, $this->monday()), $status);
            $this->assertSame([], $this->svc->runs($id));
        }
    }

    public function test_not_due_and_active_runs_are_not_started(): void
    {
        $id = $this->seed(SearchState::fresh([])->with(['status' => 'done']));
        $sched = new ScheduledRuns($this->svc);
        $this->assertSame('started', $sched->startIfDue($id, $this->monday()));
        $this->assertSame('active', $sched->startIfDue($id, $this->monday()), 'a pass is already queued');
        $this->assertCount(1, $this->dispatcher->dispatched);
    }
}
