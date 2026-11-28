<?php
namespace App\Test\Local;

use App\Lib\Harvester\Domain\{RunStatus, SearchState};
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\Local\Cli;
use App\Test\Support\{SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * The start-up reconcile (`scourjet runs:reconcile`, run before anything is served): a run a restart killed is marked
 * interrupted now, not after the stale timeout; a run whose worker is alive is left alone; a planning search whose planner
 * is gone stops as planning failed.
 */
class RunReconcileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_reconcile_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
    }

    protected function tearDown(): void
    {
        RunServiceProvider::reset();
        putenv('SCOURJET_STORAGE');
        TestDir::remove($this->dir, 'sj_reconcile_');
    }

    public function test_a_run_left_running_by_a_restart_is_interrupted_at_once(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $id = SearchStates::running($svc, $this->dir);
        $this->assertSame(0, $svc->reapStaleRuns($id), 'twenty seconds old: the lazy reaper would wait ten minutes');
        $this->assertSame(1, $svc->reapDeadWorkers($id));
        $runs = $svc->runs($id);
        usort($runs, static fn($a, $b) => $a->cycle <=> $b->cycle);
        $this->assertSame(RunStatus::Halted, $runs[1]->status);
        $this->assertSame('interrupted', $runs[1]->haltReason);
        $this->assertNotSame('running', $svc->getDataset($id)->search['status'], 'its search no longer says running');
        $this->assertSame(0, $svc->reapDeadWorkers($id), 'once');
    }

    public function test_a_run_whose_worker_is_alive_is_left_alone(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $id = SearchStates::running($svc, $this->dir);
        $run = array_values(array_filter($svc->runs($id), static fn($r) => $r->status === RunStatus::Running))[0];
        // A process whose command line is this run's worker's (bin/scourjet-run.php <run id>), sleeping.
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/bin/scourjet-run.php', '<?php sleep(30);');
        $p = proc_open([PHP_BINARY, $this->dir . '/bin/scourjet-run.php', $run->id, $this->dir], [], $pipes);
        try {
            for ($i = 0; $i < 50 && !$this->alive($run->id); $i++) { usleep(20000); }
            $this->assertSame(0, $svc->reapDeadWorkers($id));
            $this->assertSame(RunStatus::Running, $svc->getRun($run->id)->status);
        } finally {
            proc_terminate($p, 9);
            proc_close($p);
        }
    }

    public function test_a_planning_search_whose_planner_is_gone_stops_retryable(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $id = SearchStates::planning($svc, $this->dir);
        $this->assertSame(0, $svc->reapDeadWorkers($id));
        $s = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame('stopped', $s->status);
        $this->assertSame('planning_failed', $s->stopReason);
    }

    public function test_the_command_reconciles_every_search(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        SearchStates::running($svc, $this->dir);
        SearchStates::done($svc, $this->dir);
        RunServiceProvider::set($svc);
        $out = fopen('php://memory', 'w+');
        $code = (new Cli(STDIN, $out, fopen('php://memory', 'w+')))->run(['runs:reconcile', '--json']);
        rewind($out);
        $this->assertSame(0, $code);
        $this->assertSame(['v' => 1, 'searches' => 2, 'interrupted' => 1], json_decode((string) stream_get_contents($out), true));
    }

    private function alive(string $runId): bool
    {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cf) {
            $c = @file_get_contents($cf);
            if (is_string($c) && \App\Lib\Harvester\Service\RunCoordinator::workerOf($c, $runId)) { return true; }
        }
        return false;
    }
}
