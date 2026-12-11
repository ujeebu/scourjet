<?php

namespace App\Test\Http;

use App\Lib\Harvester\Campaign\StepStarted;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunEvent, RunStage, RunStatus};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRunEventRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Test\Support\SearchStates;

/**
 * Activity always says what the pass is doing now (2026-12-10): a step the pass said it started is shown as one live line,
 * its time going, in the status line, the run's block in the command center and the Log; once its result line comes it is
 * no line of its own (no rows piling up).
 */
class StepStartedLinesTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function line(string $runId, string $type, string $message, string $ts): void
    {
        $repo = new FileRunEventRepository($this->tmpDir . '/events');
        $repo->append(new RunEvent(bin2hex(random_bytes(8)), $runId, $repo->nextSeq($runId), $ts, RunStage::Discover, $type, $message, 0.0, []));
    }

    public function test_history_keeps_only_the_step_still_going(): void
    {
        $e = static fn(string $run, string $type, string $msg): array => ['runId' => $run, 'type' => $type, 'message' => $msg];
        $kept = StepStarted::history([$e('a', 'progress', 'one'), $e('a', 'started', 'Reading page 2 of x'), $e('b', 'progress', 'you said'),
            $e('a', 'progress', 'Page 2 of x: 3 new'), $e('a', 'started', 'Reading page 3 of x')]);
        $this->assertSame(['one', 'you said', 'Page 2 of x: 3 new', 'Reading page 3 of x'], array_column($kept, 'message'));
        $this->assertSame(['one', 'you said', 'Page 2 of x: 3 new'], array_column(StepStarted::history([$e('a', 'progress', 'one'), $e('a', 'started', 'Reading page 2 of x'),
            $e('b', 'progress', 'you said'), $e('a', 'progress', 'Page 2 of x: 3 new'), $e('a', 'started', 'Checking for duplicates among 9 rows')], ['b']), 'message'),
            'a step a run that is over said last is over too');
    }

    public function test_the_step_going_is_one_live_line_in_the_status_line_the_run_block_and_the_log(): void
    {
        $id = SearchStates::running($this->svc, $this->tmpDir);
        $run = array_values(array_filter($this->svc->runs($id), static fn($r): bool => $r->status === RunStatus::Running))[0];
        $this->line($run->id, StepStarted::TYPE, 'Reading page 4 of clinics.example', gmdate('Y-m-d\TH:i:s\Z', time() - 50));
        $this->line($run->id, 'progress', 'Page 4 of clinics.example: 2 new', gmdate('Y-m-d\TH:i:s\Z', time() - 30));
        $at = gmdate('Y-m-d\TH:i:s\Z', time() - 24);
        $this->line($run->id, StepStarted::TYPE, 'Reading page 5 of clinics.example', $at);

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<span class="what" id="wb-activity">· Reading page 5 of clinics\.example</span>#', $page, 'the status line says it (hidden on this page: the feed shows it)');
        $this->assertMatchesRegularExpression('#<body data-now="\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ">#', $page, 'the server\'s clock, for the time going');
        preg_match('#id="cc-run-' . $run->id . '".*?<ul class="cc-lines" data-cc-lines>(.*?)</ul>#s', $page, $m);
        $this->assertNotEmpty($m, 'the run\'s block');
        $this->assertStringNotContainsString('Reading page 4', $m[1], 'a started step that has its result: no line of its own');
        $this->assertStringContainsString('Page 4 of clinics.example: 2 new', $m[1]);
        $this->assertStringContainsString('<li dir="auto" class="step-now" data-since="' . $at . '"', $m[1]);
        $this->assertStringContainsString('<span class="spin" aria-hidden="true"></span>Reading page 5 of clinics.example</li>', $m[1]);

        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $log = $this->get('/datasets/' . $id . '/details/log')->assertOk()->getBody();
        $this->assertStringNotContainsString('Reading page 4 of clinics.example', $log);
        $this->assertSame(1, substr_count($log, 'class="step-now"'));
        $this->assertStringContainsString('data-since="' . $at . '"', $log);
        $this->assertStringContainsString('Reading page 5 of clinics.example', $log);
    }

    /** A run in its pass end (ended, its search running, not folded yet) still shows its lines, the step going live. */
    public function test_a_run_in_its_pass_end_shows_its_step_going(): void
    {
        $id = SearchStates::running($this->svc, $this->tmpDir);
        $run = array_values(array_filter($this->svc->runs($id), static fn($r): bool => $r->status === RunStatus::Running))[0];
        // Its worker (this process, alive) is in its pass end: no other page folds it meanwhile (PassEnd).
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs'))->save($run->with(['status' => RunStatus::Complete,
            'finishedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'summary' => \App\Lib\Harvester\Service\Pass\PassEnd::begin($run->summary)]));
        $at = gmdate('Y-m-d\TH:i:s\Z', time() - 4);
        $this->line($run->id, StepStarted::TYPE, 'Checking for duplicates among 40 rows', $at);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        preg_match('#id="cc-run-' . $run->id . '".*?</section>#s', $page, $m);
        $this->assertStringContainsString('class="step-now" data-since="' . $at . '"', $m[0] ?? '', 'the run\'s block, through its pass end');
        $this->assertStringContainsString('Checking for duplicates among 40 rows', $m[0] ?? '');
    }
}
