<?php
namespace App\Test\Local;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory, SearchCopy};
use App\Lib\Local\Maintenance;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Maintenance reaches the search loop too: while it is on, no pass starts, not a new search's first and not a running
 * search's next; the search stops with that said (retryable), and no worker or run is made.
 */
class MaintenanceLoopTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_maint_loop_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        putenv('SCOURJET_EDITION');
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        TestDir::remove($this->dir, 'sj_maint_loop_');
    }

    /** @return array{0: \App\Lib\Harvester\Service\RunService, 1: object, 2: string} */
    private function search(): array
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                $onRow(['name' => 'R-' . bin2hex(random_bytes(3))], ['url' => 'https://h.example/' . bin2hex(random_bytes(3))]);
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
        $d = new class implements RunDispatcher { public array $ids = []; public function dispatch(string $runId): void { $this->ids[] = $runId; } };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $d, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $d, $ds->id];
    }

    public function test_no_pass_starts_while_maintenance_is_on(): void
    {
        $m = Maintenance::app();
        $m->set(true, \App\Lib\Clock::now());
        [$svc, $d, $id] = $this->search();
        $state = $svc->searchLoop()->begin($id);
        $this->assertSame(['stopped', 'maintenance'], [$state->status, $state->error]);
        $this->assertSame([], $d->ids, 'no worker');
        $this->assertSame([], $svc->runs($id), 'no run');
        $this->assertSame('Stopped for an update. Resume it once the update is done', SearchCopy::errorCause($state->error));
    }

    public function test_a_running_search_does_not_start_its_next_pass_during_maintenance(): void
    {
        [$svc, $d, $id] = $this->search();
        $svc->searchLoop()->begin($id, ['max_passes' => 3]);
        $this->assertCount(1, $d->ids, 'off: the first pass starts');
        Maintenance::app()->set(true, \App\Lib\Clock::now());
        $svc->executeRun($svc->runs($id)[0]->id);
        $after = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame(['stopped', 'maintenance'], [$after->status, $after->error]);
        $this->assertCount(1, $d->ids, 'the next pass started no worker');
        $this->assertCount(1, $svc->runs($id));
    }
}
