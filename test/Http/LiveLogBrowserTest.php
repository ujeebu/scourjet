<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{PlanningLog, RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A run's live Log in the command center (spec 2.4, 6.4, 7.2) in a real headless Chrome against a real server and its
 * live stream, while this test plays the engine on the server's storage: the running run's block shows its newest
 * lines; its Log, opened inline, comes with the newest 400 lines and "Show earlier lines" for the rest; new lines join
 * in order, in the Log and the block, the feed following the newest only while the reader is at the bottom ("Jump to
 * newest" otherwise); a dropped connection loses and doubles nothing; a new run gets its own block; Copy log copies
 * the server's lines; past 1,000 lines the oldest leave the page; a search that plans shows its steps live in the feed;
 * at 1024 and 360 px a new line joins the block too, with no sideways page scroll. SJ_LOG_LIVE_SHOTS=<dir>
 * also saves the screenshots. Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class LiveLogBrowserTest extends TestCase
{
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;
    private FileRunEventRepository $events;
    /** @var array<string, Run> dataset id => its running run */
    private array $runs = [];

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_live_log_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        mkdir($this->tmp . '/steps');
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->storage, null, $exec, $dispatcher);
        $this->events = new FileRunEventRepository($this->storage . '/events');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_live_log_');
    }

    public function test_a_runs_log_follows_it_live_without_losing_or_doubling_a_line(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $desk = $this->running(450);
        $planning = $this->planning();
        $laptop = $this->running(3);
        $phone = $this->running(3);
        (new \App\Lib\Settings\SettingsStore($this->storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '6',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'], dirname(__DIR__) . '/Support/steer-test-router.php');

        $steps = $this->tmp . '/steps';
        $cmd = ['timeout', '300', $node, __DIR__ . '/browser/live-log.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', $steps, $desk, $planning, $laptop, $phone];
        if (($shots = (string) getenv('SJ_LOG_LIVE_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $driver = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $played = [];
        $ids = ['d' => $desk, 'q' => $planning, 'l' => $laptop, 'p' => $phone];
        while (proc_get_status($driver)['running']) {
            $want = @file_get_contents($steps . '/want');
            if ($want === false || $want === '' || in_array($want, $played, true)) { usleep(25000); continue; }
            [$k, $step] = explode(' ', $want, 2);
            $this->play($ids[$k], $step);
            $played[] = $want;
            touch($steps . '/done-' . $want);
        }
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $o = json_encode($out);

        // Run 1's block with its newest lines; its Log, opened inline: the newest 400, then the 50 before them.
        $this->assertSame([['Run 1'], ['seeded line 447', 'seeded line 448', 'seeded line 449'], 0], [$out['block']['blocks'], $out['block']['blockLines'], $out['block']['page']], $o);
        $this->assertTrue($out['preloaded'], $o);
        $this->assertSame([400, 400, true, 0], [$out['start']['lines'], $out['start']['unique'], $out['start']['earlier'], $out['start']['page']], $o);
        $this->assertTrue($out['earlierLoaded'], $o);
        $this->assertSame([450, 450, false], [$out['afterEarlier']['lines'], $out['afterEarlier']['unique'], $out['afterEarlier']['earlier']], $o);
        // Live, in order, in the Log and in the block, the feed following the newest at the bottom.
        $this->assertTrue($out['added'], $o);
        $this->assertSame([452, 452, true, false, '452 lines, newest at the bottom', ['seeded line 449', 'live line one', 'live line two']],
            [$out['afterAdd']['lines'], $out['afterAdd']['unique'], $out['afterAdd']['atBottom'], $out['afterAdd']['jump'], $out['afterAdd']['count'], $out['afterAdd']['blockLines']], $o);
        // Scrolled up: not taken down; Jump to newest takes them.
        $this->assertTrue($out['added2'], $o);
        $this->assertSame([false, true], [$out['scrolledUp']['atBottom'], $out['scrolledUp']['jump']], $o);
        $this->assertSame([true, false], [$out['afterJump']['atBottom'], $out['afterJump']['jump']], $o);
        // A dropped connection: nothing lost, nothing twice.
        $this->assertTrue($out['reconnected'], $o);
        $this->assertSame([454, 454], [$out['afterReconnect']['lines'], $out['afterReconnect']['unique']], $o);
        // One stream at a time: the reconnect closed the dropped one (spec 7.2: one EventSource per tab).
        $this->assertSame(1, $out['streams']['open'], $o);
        $this->assertGreaterThanOrEqual(1, $out['streams']['made'], $o);
        // Run 2: its own block, live; run 1's Log still open as it was, its lines all there once.
        $this->assertTrue($out['run2'], $o);
        $this->assertSame([['Run 1', 'Run 2'], ['run two first line'], 454, 454], [$out['afterRun2']['blocks'], $out['afterRun2']['blockLines'], $out['afterRun2']['lines'], $out['afterRun2']['unique']], $o);
        // Copy log: every line the server has of run 1, under its run's line.
        $this->assertSame(['lines' => 454 + 1, 'first' => 'Run 1', 'hasRun2' => false], $out['copied'], $o);
        // The cap.
        $this->assertSame([1000, true], [$out['capped']['lines'], $out['capped']['earlier']], $o);
        // Planning live, in the feed.
        $this->assertSame('Planning · Reading your request', $out['planningAt'], $o);
        $this->assertTrue($out['planned'], $o);
        // Other widths: the running block.
        foreach (['laptop', 'phone'] as $w) {
            $this->assertTrue($out[$w]['added'], $w . ': ' . $o);
            $this->assertSame([['seeded line 2', 'live line one', 'live line two'], 0], [$out[$w]['blockLines'], $out[$w]['page']], $w . ': ' . $o);
        }
        $this->assertSame([], $out['pageErrors'] ?? [], 'no script error');
    }

    private function play(string $id, string $step): void
    {
        $line = fn(string $msg) => $this->events->append(new RunEvent(bin2hex(random_bytes(8)), $this->runs[$id]->id, $this->events->nextSeq($this->runs[$id]->id),
            gmdate('Y-m-d\TH:i:s\Z'), RunStage::Discover, 'progress', $msg, 0.0, []));
        match ($step) {
            'add' => [$line('live line one'), $line('live line two')],
            'add2' => $line('live line three'),
            'add3' => $line('live line four'),
            'run2' => $this->nextRun($id),
            'plan' => [PlanningLog::note($this->events, $id, 'tok-live', 'reading_request'), PlanningLog::note($this->events, $id, 'tok-live', 'choosing_sources')],
        };
    }

    private function nextRun(string $id): void
    {
        $old = $this->runs[$id];
        (new FileRunRepository($this->storage . '/runs'))->save($old->with(['status' => RunStatus::Complete, 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z')]));
        $run = new Run(bin2hex(random_bytes(8)), $id, $old->planVersionId, 2, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z'), null, $old->summary, null);
        (new FileRunRepository($this->storage . '/runs'))->save($run);
        $this->runs[$id] = $run;
        $this->events->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, 0, gmdate('Y-m-d\TH:i:s\Z'), RunStage::Search, 'progress', 'run two first line', 0.0, []));
    }

    /** A search whose run 1 is running, with $lines lines in its Log. */
    private function running(int $lines): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $s = SearchState::fresh([])->with(['status' => 'running']);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        // A live run started now (a run is reaped only after ten minutes with no line); no worker of its own.
        $run = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now()), null,
            ['search_id' => $s->id], null);
        (new FileRunRepository($this->storage . '/runs'))->save($run);
        for ($i = 0; $i < $lines; $i++) {
            $this->events->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, $i, gmdate('Y-m-d\TH:i:s\Z'), RunStage::Discover, 'progress', 'seeded line ' . $i, 0.0, []));
        }
        $this->runs[$ds->id] = $run;
        return $ds->id;
    }

    /** A search planning (no run yet). */
    private function planning(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Rabat', [['name' => 'name', 'type' => 'string']]);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'planning',
            'planner' => ['token' => 'tok-live', 'pid' => 0, 'at' => \App\Lib\Clock::now(), 'stage' => 'reading_request', 'stage_at' => \App\Lib\Clock::now()]])->toArray()]);
        return $ds->id;
    }

    /** @param list<string> $names */
    private function binary(array $names): string
    {
        if (getenv('SJ_SKIP_BROWSER')) { $this->markTestSkipped('SJ_SKIP_BROWSER is set'); }
        foreach ($names as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) { return $path; }
        }
        $this->markTestSkipped('no ' . $names[0]);
    }
}
