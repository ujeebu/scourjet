<?php
namespace App\Test\Refresh;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Refresh\{RefreshScheduling, RefreshSessions};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * The PHP side of the Go scheduler (bin/scourjet-refresh.php): the schedules it reads, one refresh per occurrence through the
 * search loop (caps, limits and state as any start), and the cron scheduler leaving the schedules to it while it is alive.
 */
final class RefreshSchedulingTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private RunDispatcher $dispatcher;
    private string|false $parked = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_refresh_sched_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->parked = getenv('SJ_PARKED_ON');
        putenv('SJ_PARKED_ON=' . RefreshSessions::SWITCH);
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
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function seed(array $schedule, ?SearchState $search = null): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'robot vacuum prices', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['robot vacuums']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $patch = ['schedule' => $schedule];
        if ($search !== null) { $patch['search'] = $search->toArray(); }
        $this->svc->updateDataset($ds->id, $patch);
        return $ds->id;
    }

    public function test_the_schedules_go_reads_and_one_refresh_per_occurrence(): void
    {
        $done = SearchState::fresh(['max_passes' => 2])->with(['status' => 'done', 'stopReason' => 'max_passes']);
        $on = $this->seed(['enabled' => true, 'frequency' => 'daily', 'time' => '06:00', 'timezone' => 'Europe/Berlin'], $done);
        $off = $this->seed(['enabled' => false, 'frequency' => 'weekly', 'time' => '09:00']);
        $scheduling = RefreshScheduling::of($this->svc);

        $list = $scheduling->schedules([$on, $off]);
        $this->assertTrue($list['on']);
        $this->assertCount(1, $list['schedules']);
        $s = $list['schedules'][0];
        $this->assertSame([$on, 'daily', '06:00', 'Europe/Berlin', null, false], [$s['dataset'], $s['frequency'], $s['time'], $s['timezone'], $s['last_run_at'], $s['active']]);
        $this->assertSame(['pages' => 0, 'sources' => 0, 'credits' => null, 'ai_usd' => null, 'cap_credits' => 3000, 'last_credits' => null, 'from_runs' => 0], $s['estimate']);

        $first = $scheduling->start($on, $on . ':2026-11-27T05:00:00Z');
        $this->assertSame('started', $first['result']);
        $state = SearchState::fromArray($this->svc->getDataset($on)->search);
        $this->assertSame($first['search'], $state->id);
        $this->assertSame(['by' => 'schedule', 'occurrence' => $on . ':2026-11-27T05:00:00Z'], array_intersect_key((array) $state->refresh, ['by' => 1, 'occurrence' => 1]));
        $this->assertCount(1, $this->dispatcher->dispatched, 'the pass is dispatched as any start dispatches it');

        // The same occurrence again (Go retried after a lost answer): the same answer, nothing started.
        $again = $scheduling->start($on, $on . ':2026-11-27T05:00:00Z');
        $this->assertTrue($again['already']);
        $this->assertSame($first['search'], $again['search']);
        $this->assertCount(1, $this->dispatcher->dispatched);
        // Another occurrence while its pass runs: skipped, as active.
        $this->assertSame('active', $scheduling->start($on, $on . ':2026-11-28T05:00:00Z')['result']);
        $this->assertTrue($scheduling->schedules([$on])['schedules'][0]['active']);
        $this->assertSame('disabled', $scheduling->start($off, $off . ':2026-11-30T09:00:00Z')['result']);
    }

    public function test_a_refresh_is_told_when_it_ends_never_while_it_runs(): void
    {
        $id = $this->seed(['enabled' => false]);
        $running = SearchState::fresh([])->with(['status' => 'running', 'refresh' => RefreshSessions::stateFor('find_more')]);
        $this->svc->updateDataset($id, ['search' => $running->toArray()]);
        $refresh = $this->svc->refresh();
        $refresh->begin($id, $running->id);

        $this->assertNull($refresh->finish($id), 'running: what it has not read yet is not counted');
        $this->assertNull($refresh->latest($id));
        $this->assertNotNull($refresh->finish($id, $running, true), 'replaced by a new session: told as it stands');
        $done = $running->with(['status' => 'done']);
        $this->assertSame($refresh->latest($id)['search'], $refresh->finish($id, $done)['search'], 'told once: the same set again');
    }

    public function test_the_cron_scheduler_leaves_the_schedules_to_go_while_it_asks_for_them(): void
    {
        $refresh = $this->dir . '/refresh';
        $this->assertFalse(RefreshScheduling::goOwnsSchedules($refresh), 'Go never asked');
        RefreshScheduling::of($this->svc)->schedules([]);
        $this->assertTrue(RefreshScheduling::goOwnsSchedules($refresh));
        $this->assertFalse(RefreshScheduling::goOwnsSchedules($refresh, Clock::now() + RefreshScheduling::HEARTBEAT_SECONDS + 1), 'Go stopped asking: cron fires them');
        putenv('SJ_PARKED_ON');
        $this->assertFalse(RefreshScheduling::goOwnsSchedules($refresh), 'the switch off: cron fires them');
    }
}
