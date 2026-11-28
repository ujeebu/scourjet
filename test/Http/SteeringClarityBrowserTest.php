<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Operator feedback 2026-11-18 (spec 6.1) in a real headless Chrome against a real server (php -S, its live stream and
 * HTMX), at 1280, 1024 and 360 px, in the command center (spec 6.4): a finished search of three runs names "Run 3" and
 * has their three blocks in the feed; a note sent from the prompt shows at once in the feed with its chip "Waiting for
 * the next run", the prompt clears, and Find more names the note; Find more's plan card in the feed names run 4 and the
 * note; Proceed queues run 4; this test runs run 4 through the real run start (RunCoordinator: the notes marked, its
 * first Log line), and the page turns the chip to "Used in run 4" from the stream, with no reload; run 4's Log, opened
 * inline, starts with the note. Nothing scrolls the page
 * sideways at any step. SJ_STEER_SHOTS=<dir> also saves the screenshots. Skipped when no Chrome or Chromium binary is
 * installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class SteeringClarityBrowserTest extends TestCase
{
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_steer_clarity_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        mkdir($this->tmp . '/steps');
        // This side runs a queued run as its worker would (inline, one row, no page read).
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onRow(['name' => 'Clinic Nour', 'phone' => '+212522000009'], ['host' => 'clinic-nour.example', 'url' => 'https://clinic-nour.example/']);
                return ['credits' => 0.0];
            }
        };
        $this->svc = RunServiceFactory::fileBacked($this->storage, null, $exec, false);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_steer_clarity_');
    }

    public function test_a_note_from_the_prompt_is_seen_waiting_then_used_by_the_run_it_names_at_three_widths(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $ids = ['d' => $this->finished(), 'l' => $this->finished(), 'p' => $this->finished()];
        // A provider key on file (never used: no page is read), so the page opens as a set-up workspace's does.
        (new \App\Lib\Settings\SettingsStore($this->storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '6',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'], dirname(__DIR__) . '/Support/steer-test-router.php');

        $steps = $this->tmp . '/steps';
        $cmd = ['timeout', '300', $node, __DIR__ . '/browser/steering-clarity.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', $steps];
        foreach ($ids as $k => $id) { $cmd[] = $k . ':' . $id; }
        if (($shots = (string) getenv('SJ_STEER_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $driver = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $played = [];
        // The driver asks for each step by name (its want file) and goes on once it is played.
        while (proc_get_status($driver)['running']) {
            $want = @file_get_contents($steps . '/want');
            if ($want === false || $want === '' || in_array($want, $played, true)) { usleep(25000); continue; }
            [$key, $step] = explode(' ', $want, 2);
            if ($step === 'run') { $this->runQueued($ids[$key]); }
            $played[] = $want;
            touch($steps . '/done-' . $want);
        }
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? '') . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $o = json_encode($out);

        foreach (['desktop', 'laptop', 'phone'] as $w) {
            $at = $out['widths'][$w] ?? [];
            $say = $w . ': ' . $o;
            // 1. The run on screen, the three runs' blocks in the feed, and a plain Find more.
            $l = $at['atLoad'];
            $this->assertSame(['Run 3', 'Done', ['Find more', 'Plan', 'Columns', 'Sources'], ['Run 1', 'Run 2', 'Run 3'], [], 0],
                [$l['run'], $l['pill'], $l['cmds'], $l['runs'], $l['notes'], $l['overflow']], $say);
            // 2. The note, from the prompt: said in the feed with its chip, in view; the prompt cleared; Find more names it; no reload.
            $this->assertTrue($at['saved'], $say);
            $s = $at['afterSave'];
            $this->assertSame(['Saved as a note. It affects which rows are kept, not where the search looks.', '', true], [$s['msg'], $s['input'], $s['replyInView']], $say);
            $this->assertSame([['Only include rows with a website', 'Waiting for the next run']], $s['notes'], $say);
            $this->assertSame('Find more · uses your 1 new note', $s['cmds'][0] ?? null, $say);
            $this->assertSame(['Run 3', 0, $l['loads']], [$s['run'], $s['overflow'], $s['loads']], $w . ': no sideways scroll, no reload: ' . $o);
            // 3. Find more: the plan card for run 4 in the feed names the note; Proceed queues run 4.
            $this->assertTrue($at['ready'], $say);
            $this->assertSame(['The plan for run 4', 'Uses your 1 new note'], [$at['who'], $at['card']['Your notes'] ?? null], $say);
            $this->assertSame(['Run 4', 'Needs you', 0], [$at['atReady']['run'], $at['atReady']['pill'], $at['atReady']['overflow']], $say);
            $this->assertTrue($at['queued'], $say);
            $this->assertSame(['Run 4', 'Run 4 · running', [['Only include rows with a website', 'Waiting for the next run']]],
                [$at['atQueued']['run'], $at['atQueued']['pill'], $at['atQueued']['notes']], $say);
            // 4. Run 4 starts with it: the stream turns its chip, no reload; run 4's Log starts with it.
            $this->assertTrue($at['used'] && $at['done'], $say);
            $r = $at['afterRun'];
            $this->assertSame(['Run 4', 'Done', [['Only include rows with a website', 'Used in run 4']], ['Run 1', 'Run 2', 'Run 3', 'Run 4'], 0, $l['loads']],
                [$r['run'], $r['pill'], $r['notes'], $r['runs'], $r['overflow'], $r['loads']], $w . ': from the stream, no reload: ' . $o);
            $this->assertSame('Find more', $r['cmds'][0] ?? null, $w . ': nothing waits now: ' . $o);
            $this->assertTrue($at['logLoaded'], $say);
            $this->assertSame(['first' => 'Started with your note: “Only include rows with a website”', 'overflow' => 0], $at['log'], $say);
        }
        $this->assertSame([], $out['pageErrors'] ?? [], 'no script error');
    }

    /** A finished search of three runs (cycles 1 to 3), two rows, each start limited to one run. */
    private function finished(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string'],
        ]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->updateDataset($ds->id, ['budget' => ['max_cycles' => 1]]);
        $state = SearchState::fresh(['max_passes' => 1])->with(['status' => 'done', 'passes' => 3, 'stopReason' => 'max_passes']);
        $this->svc->updateDataset($ds->id, ['search' => $state->toArray()]);
        foreach ([1, 2, 3] as $c) {
            $run = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, $c, RunStatus::Complete, sprintf('2026-11-%02dT10:00:00Z', $c), sprintf('2026-11-%02dT10:04:00Z', $c),
                ['search_id' => $state->id, 'newRows' => 1], 'complete');
            (new FileRunRepository($this->storage . '/runs'))->save($run);
            (new \App\Lib\Harvester\Repository\File\FileRunEventRepository($this->storage . '/events'))->append(new \App\Lib\Harvester\Domain\RunEvent(
                bin2hex(random_bytes(8)), $run->id, 0, sprintf('2026-11-%02dT10:01:00Z', $c), \App\Lib\Harvester\Domain\RunStage::Discover, 'progress', 'search: dentists casablanca', 0.0, []));
        }
        foreach (['Clinic Atlas', 'Dr Amal'] as $name) {
            $id = RunService::newRowId();
            (new FileRowRepository($this->storage . '/rows'))->save(new DatasetRow($id, $ds->id, 1, ['name' => $name, 'phone' => '+212522000001'],
                ['host' => 'clinic.example', 'url' => 'https://clinic.example/'], [], 80, 'pending', null, $id));
        }
        return $ds->id;
    }

    /** The queued run of the search, run as its worker would: the real run start (the notes marked, its first line), the pass, its end. */
    private function runQueued(string $id): void
    {
        foreach ($this->svc->runs($id) as $r) {
            if ($r->status === RunStatus::Queued) { $this->svc->executeRun($r->id); return; }
        }
        throw new \RuntimeException('no queued run for ' . $id);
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
