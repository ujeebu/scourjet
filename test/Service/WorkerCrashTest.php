<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, SearchCopy, WorkerFailure};
use PHPUnit\Framework\TestCase;

/**
 * A pass always ends with a plain reason: a worker that dies of an exception nothing catches, of
 * a fatal error, or that is killed (reaped) stops its search with plain words and Retry, never a
 * bare "stopped"; and the pass end's steps that enforce the request (the range cuts, the row
 * limit) still run on the rows it stored, so no unfiltered row is left as a result.
 */
final class WorkerCrashTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_crash_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{RunService, string, string} a search of max_rows 2 whose first pass is running, with 4 stored rows (one outside the year asked for) */
    private function searchWithStoredRows(): array
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return []; }
        };
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $dispatcher, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Collect tech conferences in 2027 with their name, start date and city', [
            ['name' => 'conference_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'start_date', 'type' => 'date', 'role' => 'value'],
            ['name' => 'city', 'type' => 'string', 'role' => 'value'],
        ], ['mode' => 'search']);
        $plans = new FilePlanVersionRepository($this->dir . '/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);
        $svc->searchLoop()->begin($ds->id, ['max_rows' => 2]);
        $run = $svc->runs($ds->id)[0];
        $repo = new RowStores($this->dir . '/rows');
        $seen = ['host' => 'events.test', 'url' => 'https://events.test/2027', 'at' => '2026-11-10T09:00:00Z'];
        foreach (['a' => '2027-03-02', 'b' => '2027-05-10', 'c' => '2026-04-01', 'd' => '2027-09-21'] as $id => $date) {
            $fields = ['conference_name' => "Conf $id", 'start_date' => $date, 'city' => $id === 'd' ? '' : 'Lisbon'];
            $repo->saveWithNextRev(new DatasetRow("r$id", $ds->id, 1, $fields, $seen, [], 50, 'pending', null, 'name:' . $id, [], [$seen]));
        }
        return [$svc, $ds->id, $run->id];
    }

    /** @return array<string, string> row id => review state */
    private function states(string $ds): array
    {
        $out = [];
        foreach ((new RowStores($this->dir . '/rows'))->forDataset($ds) as $r) { $out[$r->id] = $r->reviewState; }
        ksort($out);
        return $out;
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

    public function test_a_worker_that_throws_stops_its_search_with_a_plain_reason_and_the_pass_end_cuts_still_run(): void
    {
        [$svc, $id, $runId] = $this->searchWithStoredRows();
        $root = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' -d error_reporting=' . (E_ALL & ~E_DEPRECATED) . ' ' . escapeshellarg(__DIR__ . '/worker/throwing_worker.php')
            . ' ' . escapeshellarg($root . '/vendor/autoload.php') . ' ' . escapeshellarg($runId) . ' ' . escapeshellarg($this->dir)
            . ' ' . escapeshellarg($root . '/bin/scourjet-run.php') . ' ' . escapeshellarg('https://events.example/listing?page=4');
        exec($cmd . ' 2>&1', $out, $code);
        $this->assertNotSame(0, $code, 'the worker died');
        $this->assertStringContainsString('Uncaught LogicException', implode("\n", $out));
        $this->waitForStop($svc, $id, $runId);

        $this->assertSame(WorkerFailure::WORKER_ERROR, $svc->getRun($runId)->haltReason);
        $state = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame('stopped', $state->status);
        $this->assertSame(WorkerFailure::WORKER_ERROR, $state->error);
        $this->assertSame('An internal error stopped the search while it was reading events.example', SearchCopy::errorCause($state->error, $state->errorDetail));
        $this->assertSame('err', SearchCopy::pillClass($state->status, $state->error !== null), 'red');

        // The pass end's cuts ran on the rows the dead pass stored: the 2026 one is cut, and at most max_rows are results.
        $states = $this->states($id);
        $this->assertSame('cut', $states['rc']);
        $this->assertLessThanOrEqual(2, count(array_filter($states, static fn(string $s): bool => $s === 'pending')));
    }

    public function test_a_pass_failed_by_its_worker_runs_the_pass_end_cuts_before_its_search_stops(): void
    {
        [$svc, $id, $runId] = $this->searchWithStoredRows();
        $svc->failRun($runId, WorkerFailure::WORKER_ERROR);
        $this->assertSame(['ra' => 'pending', 'rb' => 'pending', 'rc' => 'cut', 'rd' => 'cut'], $this->states($id));
        $this->assertSame('An internal error stopped the search', SearchCopy::errorCause(SearchState::fromArray($svc->getDataset($id)->search)->error));
    }

    public function test_a_killed_worker_reaped_later_stops_its_search_with_plain_words_and_the_cuts_run(): void
    {
        [$svc, $id] = $this->searchWithStoredRows();
        $this->assertSame(1, $svc->reapStaleRuns($id, -1));
        $state = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame('worker_died', $state->error);
        $cause = SearchCopy::errorCause($state->error, $state->errorDetail);
        $this->assertStringContainsString('stopped before it finished this run', $cause);
        $this->assertSame('cut', $this->states($id)['rc']);
    }

    public function test_every_error_a_search_can_stop_on_has_plain_words(): void
    {
        foreach (['worker_died', WorkerFailure::WORKER_ERROR, WorkerFailure::OUT_OF_MEMORY, 'missing_env', 'start_failed', 'planning_failed', 'out_of_credits'] as $error) {
            $this->assertNotSame('', SearchCopy::errorCause($error), $error);
        }
    }
}
