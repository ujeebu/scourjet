<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Dataset, PlanVersion, RunStatus, RunStage};
use App\Lib\Harvester\Repository\CancellationStore;
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter, RunExecutor, RunDispatcher};
use PHPUnit\Framework\TestCase;

final class RunServiceAsyncTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_async_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function makeTemplates(): TemplateStore
    {
        return new class implements TemplateStore {
            public function all(): array {
                return [new \App\Lib\Harvester\Domain\Template(
                    'leads', 'Leads',
                    [['name' => 'name'], ['name' => 'phone']],
                    ['dabadoc.com']
                )];
            }
            public function get(string $k): ?\App\Lib\Harvester\Domain\Template {
                return $k === 'leads' ? $this->all()[0] : null;
            }
        };
    }

    private function makeDrafter(): PlanDrafter
    {
        return new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['dentists casablanca'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
    }

    /** A RunExecutor that emits one event + one row, then returns. */
    private function makeRealExec(): RunExecutor
    {
        return new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', '1 query', 1.0, []);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                return ['credits' => 2.0];
            }
        };
    }

    /** Build a RunService with optional dispatcher and/or cancellation overrides. */
    private function service(
        RunExecutor $exec,
        ?RunDispatcher $dispatcher = null,
        ?CancellationStore $cancellation = null,
    ): RunService {
        return RunServiceFactory::compose(
            templates: $this->makeTemplates(),
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $this->makeDrafter(),
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: null,   feedbackProposer: // costRepo
            null,   feedbackInterpreter: // feedbackProposer
            null,   steering: // feedbackInterpreter
            null,   dispatcher: // steering
            $dispatcher,
            cancellation: $cancellation,
        );
    }

    /** Create a dataset + approve a plan; return the dataset. */
    private function createApproved(RunService $svc): Dataset
    {
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        return $ds;
    }

    // ── tests ─────────────────────────────────────────────────────────────────

    /**
     * No dispatcher → startRun runs inline and returns a Complete run (Plan-A regression).
     */
    public function test_startrun_inline_default_completes(): void
    {
        $svc = $this->service($this->makeRealExec());
        $ds  = $this->createApproved($svc);

        $run = $svc->startRun($ds->id);

        $this->assertSame(RunStatus::Complete, $run->status);
        $this->assertSame(1, $run->summary['newRows']);
    }

    /**
     * Fake dispatcher → startRun returns Queued + delegates to the dispatcher.
     * executeRun is NOT called inline.
     */
    public function test_startrun_with_dispatcher_returns_queued_and_delegates(): void
    {
        $dispatchedId = null;
        $executeCalledInline = false;

        // A RunExecutor that marks if it was called
        $exec = new class($executeCalledInline) implements RunExecutor {
            public function __construct(private bool &$called) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $this->called = true;
                return ['credits' => 0.0];
            }
        };

        $dispatcher = new class($dispatchedId) implements RunDispatcher {
            public function __construct(private ?string &$captured) {}
            public function dispatch(string $runId): void {
                $this->captured = $runId;
            }
        };

        $svc = $this->service($exec, $dispatcher);
        $ds  = $this->createApproved($svc);

        $run = $svc->startRun($ds->id);

        $this->assertSame(RunStatus::Queued, $run->status);
        $this->assertSame($run->id, $dispatchedId, 'Dispatcher should receive the queued run id');
        $this->assertFalse($executeCalledInline, 'executor should NOT be called inline when a dispatcher is present');
    }

    /**
     * executeRun directly runs the work on a Queued run and returns Complete.
     */
    public function test_executeRun_runs_the_work(): void
    {
        $svc = $this->service($this->makeRealExec());
        $ds  = $this->createApproved($svc);

        // Manually create a Queued run (mirrors what startRun does with a dispatcher)
        $dispatcher = new class implements RunDispatcher {
            public function dispatch(string $runId): void { /* no-op */ }
        };
        $svcWithDispatcher = $this->service($this->makeRealExec(), $dispatcher);
        $queuedRun = $svcWithDispatcher->startRun($ds->id);
        $this->assertSame(RunStatus::Queued, $queuedRun->status);

        // Now call executeRun on a service without dispatcher (same storage dir)
        $completedRun = $svcWithDispatcher->executeRun($queuedRun->id);

        $this->assertSame(RunStatus::Complete, $completedRun->status);
        $this->assertSame(1, $completedRun->summary['newRows']);
    }

    /**
     * Pre-seeded CancellationStore → executeRun ends Halted/cancelled.
     */
    public function test_cancel_halts_run(): void
    {
        // Pre-seed a cancellation store that always says cancelled
        $cancellation = new class implements CancellationStore {
            public function isCancelled(string $runId): bool { return true; }
            public function cancel(string $runId): void {}
            public function clear(string $runId): void {}
        };

        // Use a dispatcher so startRun doesn't call executeRun inline
        $dispatcher = new class implements RunDispatcher {
            public function dispatch(string $runId): void { /* no-op */ }
        };

        $svc = $this->service($this->makeRealExec(), $dispatcher, $cancellation);
        $ds  = $this->createApproved($svc);

        $queuedRun = $svc->startRun($ds->id);
        $this->assertSame(RunStatus::Queued, $queuedRun->status);

        $halted = $svc->executeRun($queuedRun->id);

        $this->assertSame(RunStatus::Halted, $halted->status);
        $this->assertSame('cancelled', $halted->haltReason);
    }

    /**
     * While a run is executing it is persisted as Running with the executing process's PID
     * in its summary — so a later cancel can signal the (detached) worker, not just flip the
     * status. We observe it mid-run (the finalize later rebuilds the summary, which is fine:
     * a finished run is never cancelled).
     */
    public function test_running_run_carries_worker_pid(): void
    {
        $captured = ['pid' => 'unset'];
        $dir = $this->dir;
        // An executor that peeks at the persisted run while it is Running.
        $exec = new class($captured, $dir) implements RunExecutor {
            /** @param array{pid:mixed} $cap */
            public function __construct(private array &$cap, private string $dir) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $runs = (new FileRunRepository($this->dir . '/runs'))->forDataset($d->id);
                $this->cap['pid'] = $runs[0]->summary['worker_pid'] ?? null;
                return ['credits' => 0.0];
            }
        };

        $svc = $this->service($exec);   // no dispatcher → inline
        $ds  = $this->createApproved($svc);
        $svc->startRun($ds->id);

        $this->assertSame(getmypid(), $captured['pid']);
    }

    /**
     * cancelRun marks a still-active run Halted/cancelled IMMEDIATELY (not lazily on the
     * next persisted event), and raises the co-operative cancellation flag. A queued run
     * has no worker PID, so no process is signalled — the status transition is what matters.
     */
    public function test_cancelRun_halts_active_run_immediately(): void
    {
        $cancellation = new class implements CancellationStore {
            /** @var array<string,bool> */ public array $flagged = [];
            public function isCancelled(string $runId): bool { return !empty($this->flagged[$runId]); }
            public function cancel(string $runId): void { $this->flagged[$runId] = true; }
            public function clear(string $runId): void { unset($this->flagged[$runId]); }
        };
        $dispatcher = new class implements RunDispatcher {
            public function dispatch(string $runId): void { /* no-op → run stays Queued */ }
        };

        $svc = $this->service($this->makeRealExec(), $dispatcher, $cancellation);
        $ds  = $this->createApproved($svc);
        $queued = $svc->startRun($ds->id);
        $this->assertSame(RunStatus::Queued, $queued->status);

        $svc->cancelRun($queued->id);

        $after = $svc->getRun($queued->id);
        $this->assertSame(RunStatus::Halted, $after->status);
        $this->assertSame('cancelled', $after->haltReason);
        $this->assertTrue($cancellation->isCancelled($queued->id), 'co-operative flag should be raised too');
    }
}
