<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, SearchCopy, WorkerFailure};
use PHPUnit\Framework\TestCase;

/**
 * A run worker that runs out of memory on a page fails its run with a plain reason (the search
 * stops with "Ran out of memory reading <host>" and Retry), and the page is noted in the
 * search's frontier so the next pass reads it light, then skips it.
 */
final class WorkerOutOfMemoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_oom_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{RunService, string} a search whose first pass is queued for a worker */
    private function searchWithQueuedPass(): array
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return []; }
        };
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $dispatcher, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $plans = new FilePlanVersionRepository($this->dir . '/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);
        $svc->searchLoop()->begin($ds->id);
        return [$svc, $ds->id];
    }

    private function dieOfMemory(string $runId, string $url): string
    {
        $root = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' -d memory_limit=64M -d error_reporting=' . (E_ALL & ~E_DEPRECATED)
            . ' ' . escapeshellarg(__DIR__ . '/worker/oom_worker.php') . ' ' . escapeshellarg($root . '/vendor/autoload.php')
            . ' ' . escapeshellarg($runId) . ' ' . escapeshellarg($this->dir) . ' ' . escapeshellarg($root . '/bin/scourjet-run.php') . ' ' . escapeshellarg($url);
        exec($cmd . ' 2>&1', $out, $code);
        $this->assertNotSame(0, $code, 'the worker died');
        $this->assertStringContainsString('Allowed memory size', implode("\n", $out));
        return implode("\n", $out);
    }

    /**
     * The recorder runs as its own process once the worker is gone. It fails the run first and
     * stops the search last (RunCoordinator::failRun: the run, the pass end's cuts, then
     * SearchLoop::afterPass): wait for the stop, polled until a deadline a loaded machine meets.
     */
    private function waitForStop(RunService $svc, string $datasetId, string $runId): void
    {
        $deadline = microtime(true) + 60;
        do {
            if ($svc->getRun($runId)->status === RunStatus::Failed && SearchState::fromArray($svc->getDataset($datasetId)->search)->status !== 'running') { return; }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $this->fail('the search was not stopped within 60 s; recorder log: ' . @file_get_contents($this->dir . '/' . $runId . '.run.log'));
    }

    public function test_a_worker_out_of_memory_fails_its_run_and_stops_the_search_with_a_plain_reason(): void
    {
        [$svc, $id] = $this->searchWithQueuedPass();
        $run = $svc->runs($id)[0];
        $url = 'https://www.video.example/watch?v=heavy';

        $this->dieOfMemory($run->id, $url);
        $this->waitForStop($svc, $id, $run->id);

        $failed = $svc->getRun($run->id);
        $this->assertSame(WorkerFailure::OUT_OF_MEMORY, $failed->haltReason);
        $this->assertSame($url, $failed->summary['failed_url']);
        $this->assertSame('video.example', $failed->summary['failed_host']);

        $state = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame('stopped', $state->status);
        $this->assertSame(WorkerFailure::OUT_OF_MEMORY, $state->error);
        $this->assertSame('Ran out of memory reading video.example', SearchCopy::errorCause($state->error, $state->errorDetail));
        $this->assertSame(1, $state->passes, 'the pass is folded');
        $this->assertCount(1, $svc->runs($id), 'not retried blindly');

        $this->assertSame([$url => 1], Frontier::crashedPages($svc->frontier($id)), 'the page is noted for the next pass');

        // Retry clears the error and its detail.
        $retried = $state->with(['status' => 'running', 'error' => null]);
        $this->assertNull($retried->errorDetail);
    }

    public function test_a_fatal_error_that_is_not_memory_fails_the_run_as_a_worker_error(): void
    {
        $this->assertSame(WorkerFailure::OUT_OF_MEMORY, WorkerFailure::reasonFor(['type' => E_ERROR, 'message' => 'Allowed memory size of 134217728 bytes exhausted']));
        $this->assertSame(WorkerFailure::WORKER_ERROR, WorkerFailure::reasonFor(['type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded']));
        $this->assertNull(WorkerFailure::reasonFor(['type' => E_WARNING, 'message' => 'Undefined index']));
    }

    public function test_a_noted_page_survives_the_next_pass_writing_its_frontier_back_and_expires(): void
    {
        [$svc, $id] = $this->searchWithQueuedPass();
        $searchId = (string) $svc->getDataset($id)->search['id'];
        $store = $svc->frontierStore($id, $searchId);
        $loaded = $store->load();   // a pass loaded the frontier before the page was noted
        $svc->failRun($svc->runs($id)[0]->id, WorkerFailure::OUT_OF_MEMORY, ['failed_url' => 'https://video.example/a', 'failed_host' => 'video.example']);
        $store->save($loaded);
        $this->assertSame(['https://video.example/a' => 1], Frontier::crashedPages($svc->frontier($id)));
        $this->assertSame([], Frontier::crashedPages($svc->frontier($id), time() + Frontier::DROP_TTL + 1), 'noted for DROP_TTL');
    }
}
