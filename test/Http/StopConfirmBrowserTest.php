<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Stop on a running search, in a real headless Chrome against a real server. Its confirm used to hold the form it was
 * opened for; the stream draws the controls again while a search runs (#wb-chips, #wb-ctl), so a person who confirmed
 * a moment later confirmed a form the page had thrown away, and nothing was sent. Now confirming goes on with the form
 * that is on the page (same action, method and command): exactly one stop POST, from the command center's Stop and
 * from the status line's, and the state shows stopped. When the form is gone and nothing replaces it, nothing is sent
 * and the page says the search changed. Stop is as tall as its neighbours, its caption centred, wide and on a phone.
 * SJ_STOP_SHOTS=<dir> also saves screenshots. Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class StopConfirmBrowserTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $out = null;
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_stop_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        $this->svc = RunServiceFactory::fileBacked($this->storage);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_stop_');
    }

    public function test_confirming_stop_after_the_controls_were_drawn_again_sends_one_stop(): void
    {
        $out = $this->drive();
        foreach (['cc', 'ctl'] as $where) {
            $r = $out[$where];
            $this->assertTrue($r['held'], $where . ': the confirm opened on a live form: ' . json_encode($r));
            $this->assertSame(1, $r['posts'], $where . ': exactly one stop POST: ' . json_encode($r));
            $this->assertTrue($r['stopped'], $where . ': the state no longer says running: ' . json_encode($r));
            $this->assertSame('done', $r['status'], $where . ': a stopped search is done: ' . json_encode($r));
            $this->assertTrue($r['stopGone'], $where . ': Stop is gone from the command row: ' . json_encode($r));
        }
    }

    public function test_confirming_when_the_form_is_gone_and_nothing_replaces_it_sends_nothing_and_says_so(): void
    {
        $r = $this->drive()['vanished'];
        $this->assertSame(0, $r['posts'], json_encode($r));
        $this->assertTrue($r['said'], 'the page says the search changed: ' . json_encode($r));
        $this->assertSame('running', $r['status'], json_encode($r));
        $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}!]/u', $r['text']);
    }

    public function test_stop_is_as_tall_as_its_neighbours_with_its_caption_centred(): void
    {
        foreach ($this->drive()['look'] as $w => $l) {
            $this->assertNotEmpty($l['ccOthers'], $w . ': ' . json_encode($l));
            foreach ($l['ccOthers'] as $h) { $this->assertEqualsWithDelta($h, $l['ccStop']['h'], 0.6, $w . ': command row: ' . json_encode($l)); }
            $this->assertLessThan(1.0, $l['ccOff'], $w . ': command row caption centred: ' . json_encode($l));
            // The confirm's own Stop (a red .btn.danger) is as tall as Keep running, and level with it.
            $this->assertEqualsWithDelta($l['confirm']['cancel']['h'], $l['confirm']['ok']['h'], 0.6, $w . ': confirm buttons: ' . json_encode($l['confirm']));
            $this->assertEqualsWithDelta($l['confirm']['cancel']['top'], $l['confirm']['ok']['top'], 1.0, $w . ': confirm buttons level: ' . json_encode($l['confirm']));
            foreach (['cc' => $l['busy']['cc'] - $l['busy']['ccPause'], 'ctl' => $l['busy']['ctl'] - $l['busy']['ctlPause']] as $k => $d) {
                if ($l['ctlVisible'] || $k === 'cc') { $this->assertEqualsWithDelta(0, $d, 0.6, $w . ': Stopping… as tall as Pause (' . $k . '): ' . json_encode($l['busy'])); }
            }
            if ($l['ctlVisible'] && $l['ctlPause'] !== null) {
                $this->assertEqualsWithDelta($l['ctlPause']['h'], $l['ctlStop']['h'], 0.6, $w . ': status line: ' . json_encode($l));
                $this->assertLessThan(1.0, $l['ctlOff'], $w . ': status line caption centred: ' . json_encode($l));
            }
        }
    }

    /** @return array<string, mixed> */
    private function drive(): array
    {
        if (self::$out !== null) { return self::$out; }   // one browser run answers every test of this class
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        [$cc, $ctl, $gone, $look] = [$this->running(), $this->running(), $this->running(), $this->running()];
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '8',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9']);
        $cmd = ['timeout', '240', $node, __DIR__ . '/browser/stop-confirm.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', $cc, $ctl, $gone, $look];
        if (($shots = (string) getenv('SJ_STOP_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $driver = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? '') . ' ' . $json);
        return self::$out = $out;
    }

    private function running(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca'], 'entity_type' => 'dentist'], PlanStatus::Draft, [],
            ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $s = SearchState::fresh([])->with(['status' => 'running', 'passes' => 1]);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        (new FileRunRepository($this->storage . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Running,
            gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() - 60), null, ['search_id' => $s->id], null));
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
