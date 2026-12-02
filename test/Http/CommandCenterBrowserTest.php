<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{AssistLimits, RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The command center (spec 6.4, the operator's option A of 2026-11-19) in a real headless Chrome against a real server
 * and its stream, at 1440, 1280, 1024, 390 and 360 px: the fixed frame on the left (on a phone the main screen, with
 * "Table · N"); before the first run the request, the question and the plan card in its feed, Advanced setup and Cancel;
 * while it runs a block per run (the running one's newest lines live, "Show the log" opening Activity's Full log on it), Pause,
 * Stop and the views, which open over the table, never in the frame; folded, a rail, remembered; when done Find more,
 * Export and the views; a change in words saved as a note with its chip, "/pause" saying why not, the limit's line with
 * the words kept; axe and no sideways scroll. SJ_CC_SHOTS=<dir> also saves the screenshots. Skipped when no
 * Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class CommandCenterBrowserTest extends TestCase
{
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;
    /** @var array<int, array{running: Run, done: string}> */
    private array $sets = [];

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_cc_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        mkdir($this->tmp . '/steps');
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->storage, null, $exec, $dispatcher);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_cc_');
    }

    public function test_the_command_center_at_every_width(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $args = [];
        for ($i = 0; $i < 5; $i++) {
            [$running, $run2] = $this->running();
            $done = $this->done();
            $this->sets[$i] = ['running' => $run2, 'done' => $done];
            $args[] = $this->question() . ':' . $running . ':' . $done;
        }
        (new \App\Lib\Settings\SettingsStore($this->storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        // Each page holds a worker with its stream until the server sees it gone; this test opens some twenty pages.
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '16',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'], dirname(__DIR__) . '/Support/steer-test-router.php');
        $steps = $this->tmp . '/steps';
        $cmd = array_merge(['timeout', '540', $node, __DIR__ . '/browser/cc.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', $steps,
            __DIR__ . '/browser/third-party/axe-core/axe.min.js'], $args);
        if (($shots = (string) getenv('SJ_CC_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $driver = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $played = [];
        $events = new FileRunEventRepository($this->storage . '/events');
        while (proc_get_status($driver)['running']) {
            $want = @file_get_contents($steps . '/want');
            if ($want === false || $want === '' || in_array($want, $played, true)) { usleep(25000); continue; }
            [$i, $step] = explode(' ', $want, 2);
            $set = $this->sets[(int) $i];
            if ($step === 'line') {
                $events->append(new RunEvent(bin2hex(random_bytes(8)), $set['running']->id, $events->nextSeq($set['running']->id), gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now()),
                    RunStage::Discover, 'progress', 'Reading clinics.example: 6 new', 25.0, ['credits_total' => 25.0]));
                // And a row of the run going on: its block's new rows follow the table (the stream's run_rows frames).
                $rid = RunService::newRowId();
                (new FileRowRepository($this->storage . '/rows'))->saveWithNextRev(new DatasetRow($rid, $set['running']->datasetId, 2, ['name' => 'Clinic C', 'phone' => '+212 522 00 00 03'],
                    ['host' => 'clinics.example', 'url' => 'https://clinics.example/c'], [], 80, 'pending', null, $rid));
            } elseif ($step === 'limit') {
                $limits = AssistLimits::under($this->storage);
                for ($k = 0; $k < 40 && $limits->take($set['done'], 'someone-' . $k) === null; $k++) {}
            }
            $played[] = $want;
            touch($steps . '/done-' . $want);
        }
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? '') . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $o = json_encode($out);

        foreach (['1440', '1280', '1024', '390', '360'] as $w) {
            $at = $out['widths'][$w] ?? [];
            $say = $w . ': ' . $o;
            $phone = (int) $w <= 880;
            // 1. The frame.
            $q = $at['question'];
            if ($phone) {
                $this->assertSame([0, (int) $w, 'fixed', false, true], [$q['left'], $q['width'], $q['position'], $q['table'], $q['tableBtn']], $say);
            } else {
                $this->assertSame([0, 400, 0, 'fixed', true, false], [$q['left'], $q['width'], $q['bottom'], $q['position'], $q['table'], $q['tableBtn']], $say);
            }
            $this->assertSame([true, true, 0], [$q['prompt'], $q['promptInView'], $q['page']], $say);
            // 2. Before the first run: the request, the question and the plan in the feed; Advanced setup and Cancel.
            $this->assertSame(['Companies that use scraping APIs', ['Advanced setup', 'Cancel'], true, true], [$q['you'][0] ?? null, $q['cmds'], $q['question'], $q['planCard']], $say);
            if (!$phone) { $this->assertSame('Needs you', $q['pill'], $say); }
            // 3. Running: the run blocks, the live lines, a run's Log inline, the buttons, the views over the table.
            $r = $at['running'];
            $this->assertSame(['Pause', 'Stop', 'Plan', 'Columns', 'Sources'], $r['cmds'], $say);
            // Every run block says what it spent, the running one too, so far (spec item 1).
            $this->assertSame(['Run 1 done · 2 rows, 1 complete · 120 credits', 'Run 2 running · 0 new rows so far · 0 credits so far'], $r['runs'], $say);
            $this->assertSame(['run two line 1', 'run two line 2', 'run two line 3'], $r['lines'], $say);
            $this->assertTrue($at['live'], $say);
            $this->assertSame(['run two line 2', 'run two line 3', 'Reading clinics.example: 6 new'], $at['liveLines'], $say);
            // Its new rows follow the table as the stream finds them, never "0 new rows so far" beside rows (QA A-8).
            $this->assertSame('1 new row', $at['liveRows'], $say);
            // The running block's spend changes while it runs, from the stream (spec item 1): run 1's 120 and the live 25.
            $this->assertTrue($at['liveSpend'], $say);
            $this->assertSame(['block' => '25 credits so far', 'header' => 'Spent 145 credits so far'], $at['liveSpendText'], $say);
            // The estimate is a line of its own under the figure, whole, never collapsed beside a figure that wraps (Task 5c).
            foreach (['long', 'short'] as $case) {
                $sw = $at['spendWrap'][$case];
                $this->assertGreaterThan(60, $sw['nextWidth'], $w . ' ' . $case . ': ' . $o);
                $this->assertTrue($sw['below'] && $sw['inside'] && $sw['whole'], $w . ' ' . $case . ': ' . $o);
            }
            $this->assertTrue($at['logOpen'], $say);
            $this->assertSame(['lines' => 3, 'inFeed' => false, 'tab' => 'Activity', 'part' => 'Full log', 'text' => 'Show the log'], $at['log'], $say);
            $this->assertIsArray($at['plan'], $say);
            $this->assertSame([true, false, 'Plan', $phone ? 0 : 400], [$at['plan']['sheetOpen'], $at['plan']['sheetInFrame'], $at['plan']['sheetTab'], $at['plan']['sheetLeft']], $say);
            $this->assertTrue($at['planClosed'] && $at['columns'], $say);
            if (!$phone) {
                $this->assertSame([0, 0], [$at['scrolled']['left'], $at['scrolled']['bottom']], $w . ': the frame stays put: ' . $o);
                $this->assertSame([true, 44], [$at['folded']['folded'], $at['folded']['width']], $say);
                $this->assertSame([true, 44], [$at['foldedAfterReload']['folded'], $at['foldedAfterReload']['width']], $w . ': remembered: ' . $o);
                $this->assertSame([false, 400], [$at['unfolded']['folded'], $at['unfolded']['width']], $say);
            } else {
                $this->assertSame([true, false], [$at['tableView']['table'], $at['tableView']['prompt']], $say);
                $this->assertSame([false, true], [$at['backToCc']['table'], $at['backToCc']['prompt']], $say);
            }
            // 4. Done: the buttons; a note; a command not valid now; the limit; the words kept after both.
            $this->assertSame(['Find more', 'Plan', 'Columns', 'Sources'], $at['done']['cmds'], $say);
            $this->assertTrue($at['saved'], $say);
            $this->assertSame(['you' => 'Only include rows with a website', 'said' => 'Saved as a note. It affects which rows are kept, not where the search looks.', 'chip' => 'Waiting for the next run', 'prompt' => ''], $at['note'], $say);
            $this->assertTrue($at['notNow'], $say);
            $this->assertSame('', $at['notNowPrompt'], $w . ': a command\'s answer is said in the feed; the prompt is free again: ' . $o);
            $this->assertTrue($at['limited'], $say);
            $this->assertStringStartsWith('This search has had 30 messages in the last hour. Try again in', $at['limit']['said'], $say);
            $this->assertSame(['Prefer official sites', false], [$at['limit']['prompt'], $at['limit']['ok']], $say);
            // 5. axe; no sideways scroll.
            // Set aside, left to the operator (spec 6.2, point 5): the self-hosted muted grey (#9a9ba1), a contrast pair of the tokens, not of this layout. Every other violation fails.
            $known = static fn(string $node): bool => str_contains($node, 'foreground color: #9a9ba1,');
            foreach (['axeQuestion', 'axeRunning', 'axeDone'] as $k) {
                $left = [];
                foreach ($at[$k] as $v) {
                    $nodes = $v['id'] === 'color-contrast' ? array_values(array_filter($v['nodes'], static fn($n) => !$known($n))) : $v['nodes'];
                    if ($nodes !== []) { $left[] = ['id' => $v['id'], 'nodes' => $nodes]; }
                }
                $this->assertSame([], $left, $w . ' ' . $k . ': ' . json_encode($left, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
            $this->assertSame(0, $at['page'], $say);
        }
        $this->assertSame([], $out['pageErrors'] ?? [], 'no script error');
    }

    private function plan(string $id): PlanVersion
    {
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['dentists casablanca'], 'entity_type' => 'dentist'], PlanStatus::Draft, [],
            ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        return $pv;
    }

    /** A search waiting with the engine's question before its first run. */
    private function question(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Companies that use scraping APIs', [['name' => 'company', 'type' => 'string'], ['name' => 'website', 'type' => 'string']]);
        $this->plan($ds->id);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'waiting',
            'pending' => ['question' => ['text' => 'Do you want companies that buy scraping APIs, or that sell them?', 'options' => ['Buyers', 'Sellers']]]])->toArray()]);
        return $ds->id;
    }

    /** A search whose run 1 is done (2 rows, 1 complete, 120 credits) and run 2 runs. @return array{0: string, 1: Run} */
    private function running(): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string', 'required' => true]]);
        $pv = $this->plan($ds->id);
        $s = SearchState::fresh([])->with(['status' => 'running', 'passes' => 1]);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        $now = \App\Lib\Clock::now();
        $r1 = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Complete, gmdate('Y-m-d\TH:i:s\Z', $now - 600), gmdate('Y-m-d\TH:i:s\Z', $now - 300),
            ['search_id' => $s->id, 'credits' => 120], 'complete');
        $r2 = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 2, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z', $now - 60), null, ['search_id' => $s->id], null);
        $runs = new FileRunRepository($this->storage . '/runs');
        $runs->save($r1);
        $runs->save($r2);
        $events = new FileRunEventRepository($this->storage . '/events');
        foreach ([1, 2, 3] as $k) {
            $events->append(new RunEvent(bin2hex(random_bytes(8)), $r1->id, $k - 1, gmdate('Y-m-d\TH:i:s\Z', $now - 500), RunStage::Discover, 'progress', 'run one line ' . $k, 0.0, []));
            $events->append(new RunEvent(bin2hex(random_bytes(8)), $r2->id, $k - 1, gmdate('Y-m-d\TH:i:s\Z', $now - 30), RunStage::Discover, 'progress', 'run two line ' . $k, 0.0, []));
        }
        $rows = new FileRowRepository($this->storage . '/rows');
        foreach ([['Clinic A', '+212 522 00 00 01'], ['Clinic B', '']] as [$n, $p]) {
            $id = RunService::newRowId();
            $rows->save(new DatasetRow($id, $ds->id, 1, ['name' => $n, 'phone' => $p], ['host' => 'clinics.example', 'url' => 'https://clinics.example/' . rawurlencode($n)], [], 80, 'pending', null, $id));
        }
        return [$ds->id, $r2];
    }

    /** A finished search with 3 rows. */
    private function done(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = $this->plan($ds->id);
        $s = SearchState::fresh([])->with(['status' => 'done', 'passes' => 1]);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        (new FileRunRepository($this->storage . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Complete,
            gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() - 900), gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() - 800), ['search_id' => $s->id, 'credits' => 40], 'complete'));
        $rows = new FileRowRepository($this->storage . '/rows');
        foreach (['Padaria A', 'Padaria B', 'Padaria C'] as $n) {
            $id = RunService::newRowId();
            $rows->save(new DatasetRow($id, $ds->id, 1, ['name' => $n], ['host' => 'porto.example', 'url' => 'https://porto.example/' . rawurlencode($n)], [], 80, 'pending', null, $id));
        }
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
