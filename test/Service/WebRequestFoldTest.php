<?php

namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, Run, RunStatus};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRunRepository};
use App\Lib\Harvester\Service\{DuplicateCheck, PassEndDispatcher, RunCoordinator, RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Pass\PassEnd;
use App\Test\Support\{SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * A web request never does a pass's end work (prod slow log, 2026-12-10: a Details tab and the stream each folded the same
 * pass, its duplicate check over 2,071 rows 10 s each, while its own worker was still folding it). A page that finds a pass
 * ended without its fold hands it to a process of its own, once, and answers at once; only a worker or a script folds
 * inline. A pass whose own process marked its pass end done and is still folding it is not an orphan: nobody else folds it.
 */
final class WebRequestFoldTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    /** Records what it was handed, runs nothing. */
    private object $passEnds;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_webfold_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        $this->passEnds = new class implements PassEndDispatcher {
            /** @var list<string> */
            public array $filters = [];
            /** @var list<string> */
            public array $folds = [];
            /** The pid each fold's process gets (null: it could not be started); by default a live one (this test's). */
            public ?int $pid = null;
            public function __construct() { $this->pid = (int) getmypid(); }
            public function dispatch(string $runId): void { $this->filters[] = $runId; }
            public function dispatchFold(string $runId): ?int { $this->folds[] = $runId; return $this->pid; }
        };
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $dispatcher, new FileCancellationStore($this->dir . '/cancel'), passEnds: $this->passEnds);
    }

    protected function tearDown(): void
    {
        RunCoordinator::asWebRequest(null);
        \App\Lib\Clock::runFrom(null);
        putenv('SCOURJET_STORAGE');
        TestDir::remove($this->dir, 'sj_webfold_');
    }

    /** A done search whose pass 1 ended (its pass end done by $pid) without its fold: [dataset id, run]. @return array{0: string, 1: Run} */
    private function unfolded(int $pid = 0, int $rows = 40): array
    {
        $id = SearchStates::done($this->svc, $this->dir, $rows, 4);
        $runs = new FileRunRepository($this->dir . '/runs');
        $run = $runs->forDataset($id)[0];
        if ($pid > 0) {
            $run = $run->with(['summary' => PassEnd::done(array_replace($run->summary, [PassEnd::KEY => ['pid' => $pid, 'at' => time() - 20]]))]);
            $runs->save($run);
        }
        return [$id, $run];
    }

    private function folded(string $id, Run $run): bool
    {
        return isset($this->svc->getDataset($id)->search['passLog'][$run->id]);
    }

    public function test_a_web_request_hands_an_unfolded_pass_to_a_process_of_its_own_once_and_answers_at_once(): void
    {
        [$id, $run] = $this->unfolded();
        RunCoordinator::asWebRequest(true);
        $t = hrtime(true);
        $this->svc->reapStaleRuns($id);   // the page
        $this->svc->reapStaleRuns($id);   // the stream, at the same moment
        $ms = (hrtime(true) - $t) / 1e6;
        $this->assertSame([$run->id], $this->passEnds->folds, 'handed off once');
        $this->assertFalse($this->folded($id, $run), 'not folded in the request');
        $this->assertSame([], DuplicateCheck::of($this->svc->getDataset($id)), 'no duplicate check in the request');
        $this->assertLessThan(500, $ms);

        // The process it was handed to folds it (bin/scourjet-pass-end.php <run> <storage> fold), once.
        RunCoordinator::asWebRequest(false);
        $this->svc->foldHandedOff($run->id);
        $this->assertTrue($this->folded($id, $run));
        $this->assertNotSame([], DuplicateCheck::of($this->svc->getDataset($id)), 'its duplicate check ran there');
        $this->assertSame([], array_values(array_filter($this->svc->runEvents($run->id), static fn($e): bool => str_contains($e->message, 'duplicates'))),
            'a look at 40 rows takes no time worth a line');
        $passes = $this->svc->getDataset($id)->search['passes'];
        $this->svc->foldHandedOff($run->id);   // a second one finds it folded: nothing again
        $this->assertSame($passes, $this->svc->getDataset($id)->search['passes']);
    }

    public function test_a_worker_or_a_script_still_folds_it_inline(): void
    {
        [$id, $run] = $this->unfolded();
        RunCoordinator::asWebRequest(false);
        $this->svc->reapStaleRuns($id);
        $this->assertTrue($this->folded($id, $run));
        $this->assertSame([], $this->passEnds->folds);
    }

    public function test_a_pass_whose_own_live_process_is_folding_it_is_no_orphan(): void
    {
        // Its worker marked its pass end done and is in its fold (the duplicate check, the decision): a live process.
        $worker = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
        $pid = (int) proc_get_status($worker)['pid'];
        try {
            [$id, $run] = $this->unfolded($pid);
            RunCoordinator::asWebRequest(true);
            $this->svc->reapStaleRuns($id);
            RunCoordinator::asWebRequest(false);
            $this->svc->reapStaleRuns($id);
            $this->assertSame([], $this->passEnds->folds);
            $this->assertFalse($this->folded($id, $run), 'left to its own process');
        } finally {
            proc_terminate($worker, 9);
            proc_close($worker);
        }
        // Its process gone without the fold: anyone may fold it now.
        $this->svc->reapStaleRuns($id);
        $this->assertTrue($this->folded($id, $run));
    }

    public function test_pass_end_done_keeps_who_folds_and_since_when(): void
    {
        $alive = static fn(int $pid): bool => $pid === 4242;
        $run = static fn(array $mark): Run => new Run('r', 'd', 'p', 1, RunStatus::Halted, gmdate('Y-m-d\TH:i:s\Z', time() - 60), gmdate('Y-m-d\TH:i:s\Z', time() - 30),
            [PassEnd::KEY => $mark], null);
        $done = PassEnd::done([PassEnd::KEY => ['pid' => 4242, 'at' => time() - 30]])[PassEnd::KEY];
        $this->assertTrue($done['done']);
        $this->assertGreaterThanOrEqual(time() - 1, $done['done_at']);
        $this->assertFalse(PassEnd::foldable($run($done), $alive, 600), 'its live process folds it');
        $this->assertTrue(PassEnd::foldable($run(['pid' => 4243] + $done), $alive, 600), 'its process is gone');
        $this->assertTrue(PassEnd::foldable($run(['done_at' => time() - 601] + $done), $alive, 600), 'past the idle limit');
        $this->assertTrue(PassEnd::foldable($run(['pid' => 4242, 'at' => time() - 30, 'done' => true]), $alive, 600), 'a mark from before (no done_at)');
    }

    public function test_a_web_request_that_reaps_a_dead_worker_s_pass_hands_the_rest_of_its_pass_end_on(): void
    {
        $id = SearchStates::running($this->svc, $this->dir);
        \App\Lib\Clock::runFrom(time() + RunCoordinator::STALE_SECONDS + 60);   // run 2's worker said nothing for 11 minutes
        RunCoordinator::asWebRequest(true);
        $this->assertSame(1, $this->svc->reapStaleRuns($id), 'past the idle limit: reaped');
        $this->assertSame(0, $this->svc->reapStaleRuns($id), 'once');
        $run = array_values(array_filter($this->svc->runs($id), static fn(Run $r): bool => $r->cycle === 2))[0];
        $this->assertSame([RunStatus::Halted, 'interrupted'], [$run->status, $run->haltReason], 'it shows as ended at once');
        $this->assertSame([$run->id], $this->passEnds->filters, 'its pass end handed to a process of its own, once');
        $this->assertFalse($this->folded($id, $run));

        RunCoordinator::asWebRequest(false);
        putenv('SJ_PARKED_OFF=kind_net');   // its cuts need no AI here (the process it goes to has one)
        try {
            $this->svc->runPassEndJob($run->id);   // that process
        } finally {
            putenv('SJ_PARKED_OFF');
        }
        $this->assertTrue($this->folded($id, $run));
        $this->assertSame(['stopped', 'worker_died'], [$this->svc->getDataset($id)->search['status'], $this->svc->getDataset($id)->search['error']]);
    }

    /** A fold process that could not be started leaves no claim: the next page hands the fold on again. */
    public function test_a_fold_process_that_could_not_be_started_is_handed_on_again(): void
    {
        [$id, $run] = $this->unfolded();
        RunCoordinator::asWebRequest(true);
        $this->passEnds->pid = null;
        $this->svc->reapStaleRuns($id);
        $this->assertArrayNotHasKey('fold_sent', $this->svc->getRun($run->id)->summary, 'no claim left');
        $this->passEnds->pid = (int) getmypid();
        $this->svc->reapStaleRuns($id);
        $this->assertSame([$run->id, $run->id], $this->passEnds->folds);
    }

    /** A fold process that died without folding (its pid gone) is handed on again; one still alive is waited for. */
    public function test_a_fold_process_that_died_is_handed_on_again_and_a_live_one_is_waited_for(): void
    {
        [$id, $run] = $this->unfolded();
        RunCoordinator::asWebRequest(true);
        $live = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
        try {
            $this->passEnds->pid = (int) proc_get_status($live)['pid'];
            $this->svc->reapStaleRuns($id);
            $this->assertSame($this->passEnds->pid, (int) ($this->svc->getRun($run->id)->summary['fold_sent']['pid'] ?? 0), 'the claim names its process');
            $this->svc->reapStaleRuns($id);
            $this->assertCount(1, $this->passEnds->folds, 'its process is alive: waited for');
        } finally {
            proc_terminate($live, 9);
            proc_close($live);
        }
        $this->svc->reapStaleRuns($id);
        $this->assertCount(2, $this->passEnds->folds, 'its process is gone without the fold: handed on again');
    }

    /** bin/scourjet-pass-end.php <run> <storage> fold folds the pass handed to it, in a process of its own. */
    public function test_the_pass_end_script_folds_a_pass_handed_to_it(): void
    {
        [$id, $run] = $this->unfolded();
        $root = dirname(__DIR__, 2);
        $p = proc_open([PHP_BINARY, $root . '/bin/scourjet-pass-end.php', $run->id, $this->dir, 'fold'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root,
            \App\Lib\Net\NoNetwork::childEnv(['SCOURJET_STORAGE' => $this->dir, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->dir]));
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($p), $out);
        $this->assertTrue($this->folded($id, $run), $out);
    }

    /** A look at a large search's rows says it started, then what it found, on the run's lines. */
    public function test_the_duplicate_check_of_a_large_search_says_it_started_and_what_it_found(): void
    {
        $n = \App\Lib\Harvester\Service\DuplicateCheck::SAID_FROM_ROWS;
        [$id, $run] = $this->unfolded(0, $n);
        RunCoordinator::asWebRequest(false);
        $this->svc->reapStaleRuns($id);
        $lines = array_values(array_filter($this->svc->runEvents($run->id), static fn($e): bool => str_contains($e->message, 'duplicates')));
        $this->assertCount(2, $lines);
        $this->assertSame([\App\Lib\Harvester\Campaign\StepStarted::TYPE, 'Checking for duplicates among ' . number_format($n) . ' rows'], [$lines[0]->type, $lines[0]->message]);
        $this->assertMatchesRegularExpression('/^Checked ' . number_format($n) . ' rows for duplicates: (none found|\d+ pairs? may be duplicates)$/', $lines[1]->message);
    }
}
