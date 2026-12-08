<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The workbook area (the right side) holds what acts on rows or on the workbook itself: the table, its header, the row
 * count, Cut and Restore, selecting, sorting, the column menu, the export, the cell bar. What is said about the search and
 * its runs (the line of a run that looks for more rows with adjusted rules, the leads not confirmed, the competitor-research
 * warning, "You can leave this page", the error from a failed save, the nothing-found card) and every search action (Stop,
 * Pause, Resume, Find more, Retry, OK) is in the command center's feed. In a real headless Chrome, for each state of a search: nothing of the first
 * kind shows beside the table, nothing in the hidden store shows, and the moved items are in the feed. The search's
 * title is one line, small, ellipsed, with the full text in its tooltip, long and on a phone.
 * SJ_DECLUTTER_SHOTS=<dir> also saves the screenshots. Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class WorkbookDeclutterBrowserTest extends TestCase
{
    private const LONG = 'Independent dental clinics in Casablanca and Rabat with at least four reviews, a website, an opening hours listing and a phone number that is answered during the week';

    /** @var array<string, mixed>|null */
    private static ?array $out = null;
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_declutter_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        $this->svc = RunServiceFactory::fileBacked($this->storage);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_declutter_');
    }

    public function test_no_message_or_search_action_stays_beside_the_table_in_any_state(): void
    {
        foreach ($this->drive()['states'] as $name => $p) {
            $this->assertSame([], $p['stray'], $name . ': nothing about the search shows beside the table: ' . json_encode($p['stray']));
            $this->assertSame([], $p['searchForms'], $name . ': no search action beside the table: ' . json_encode($p['searchForms']));
            $this->assertSame([], $p['actions'], $name . ': no search link beside the table: ' . json_encode($p['actions']));
            $this->assertSame([], $p['keptShown'], $name . ': the hidden store stays hidden: ' . json_encode($p['keptShown']));
            $this->assertSame(0, $p['scroll'], $name . ': no sideways scroll');
            foreach ($p['inMain'] as $k => $on) { $this->assertFalse($on, $name . ': ' . $k . ' is not in the workbook area'); }
        }
    }

    public function test_what_left_the_workbook_is_in_the_feed(): void
    {
        $s = $this->drive()['states'];
        $this->assertTrue($s['running']['feed']['adjusted'], 'run 2 says it uses the rules adjusted after run 1, in the feed');
        $this->assertStringContainsString('Run 2 looks for more rows with rules adjusted after run 1.', $s['running']['feed']['text']);
        $this->assertTrue($s['running']['feed']['leads'], 'the leads not confirmed');
        $this->assertTrue($s['running']['feed']['notice'], 'the error from ?err=, above the feed');
        $this->assertTrue($s['running']['feed']['leave']);
        $this->assertFalse($s['done']['feed']['leave']);
        foreach (['planning', 'question', 'ready'] as $k) { $this->assertTrue($s[$k]['feed']['feas'], $k . ': the competitor-research warning, in the feed'); }
        $this->assertTrue($s['zero']['feed']['zero'], 'the nothing-found card, in the feed');
        $this->assertStringContainsString('Nothing found yet', $s['zero']['feed']['text']);
        foreach (['question', 'decision', 'done', 'limit', 'failed'] as $k) { $this->assertTrue($s[$k]['feed']['strip'], $k . ': its strip, in the feed'); }
        $this->assertTrue($s['running390']['feed']['adjusted'], 'on a phone the command center is the screen and shows it');
    }

    public function test_the_title_is_one_small_line_with_its_full_text_in_the_tooltip(): void
    {
        $o = $this->drive();
        foreach ($o['states'] as $name => $p) {
            $t = $p['title'];
            $this->assertSame('nowrap', $t['ws'], $name . ': ' . json_encode($t));
            $this->assertSame('ellipsis', $t['to'], $name . ': ' . json_encode($t));
            $this->assertSame('hidden', $t['ov'], $name . ': ' . json_encode($t));
            $this->assertLessThanOrEqual(16, (float) $t['fs'], $name . ': small: ' . json_encode($t));
            $this->assertLessThanOrEqual(26, $t['h'], $name . ': one line: ' . json_encode($t));
            $this->assertNotEmpty($t['title'], $name . ': a tooltip: ' . json_encode($t));
            $this->assertStringContainsString($t['text'], (string) $t['title'], $name . ': the tooltip holds the full text');
        }
        foreach ([1440, 390] as $w) {
            $t = $o['title'][$w];
            $this->assertSame(self::LONG, $t['text'], $w . ': the whole text is in the page');
            $this->assertTrue($t['clipped'], $w . ': the long title is cut by the ellipsis: ' . json_encode($t));
            $this->assertLessThanOrEqual(26, $t['h'], $w . ': one line: ' . json_encode($t));
            $this->assertStringContainsString(self::LONG, (string) $t['title'], $w . ': the tooltip holds it all');
        }
    }

    /** @return array<string, mixed> */
    private function drive(): array
    {
        if (self::$out !== null) { return self::$out; }
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $sets = $this->seed();
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '8',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9']);
        $cmd = ['timeout', '420', $node, __DIR__ . '/browser/declutter.mjs', $chrome, $this->server->url(), $this->tmp . '/profile'];
        foreach ($sets as $k => $id) { $cmd[] = $k . '=' . $id; }
        if (($shots = (string) getenv('SJ_DECLUTTER_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $driver = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? '') . ' ' . $json);
        return self::$out = $out;
    }

    /** @return array<string, string> state => dataset id */
    private function seed(): array
    {
        $competitive = ['verdict' => 'caution', 'reason' => 'x', 'signals' => ['competitive_research']];
        $ids = [];
        $ids['planning'] = $this->search('Dentists in Casablanca', ['status' => 'planning'], plan: $competitive, approve: false);
        $ids['question'] = $this->search('Companies that use scraping APIs', ['status' => 'waiting',
            'pending' => ['question' => ['text' => 'Do you want companies that buy scraping APIs, or that sell them?', 'options' => ['Buyers', 'Sellers']]]], plan: $competitive);
        $ids['ready'] = $this->search('Dentists in Casablanca', ['status' => 'waiting', 'pending' => ['review' => true, 'step' => 'Pass 1', 'est_credits' => 300.0, 'est_seconds' => 600]], plan: $competitive);
        $ids['running'] = $this->search('Dentists in Casablanca', ['status' => 'running', 'passes' => 1], rows: 3, run: RunStatus::Running, notes: true, second: true);
        $ids['paused'] = $this->search('Dentists in Casablanca', ['status' => 'paused', 'passes' => 1], rows: 3, run: RunStatus::Running, notes: true);
        $ids['decision'] = $this->search('Dentists in Casablanca', ['status' => 'waiting', 'passes' => 2, 'credits' => 900.0,
            'pending' => ['step' => 'Pass 3', 'est_credits' => 450.0, 'est_seconds' => 60, 'crosses' => 'credits']], rows: 3, run: RunStatus::Complete);
        $ids['done'] = $this->search('Dentists in Casablanca', ['status' => 'done', 'passes' => 1], rows: 3, run: RunStatus::Complete, notes: true);
        $ids['limit'] = $this->search('Dentists in Casablanca', ['status' => 'stopped', 'stopReason' => 'out_of_credits', 'passes' => 1], rows: 2, run: RunStatus::Complete);
        $ids['failed'] = $this->search('Dentists in Casablanca', ['status' => 'stopped', 'error' => 'worker_died', 'passes' => 1], rows: 2, run: RunStatus::Complete);
        $ids['zero'] = $this->search('Dentists in Casablanca', ['status' => 'done', 'passes' => 1], rows: 0, run: RunStatus::Complete);
        $ids['long'] = $this->search(self::LONG, ['status' => 'done', 'passes' => 1], rows: 3, run: RunStatus::Complete);
        (new \App\Lib\Settings\SettingsStore($this->storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        return $ids;
    }

    /**
     * @param array<string, mixed> $search @param array<string, mixed> $plan
     * @param bool $second the run of status $run is run 2, run 1 of the search finished before it (the self-check's note followed it)
     */
    private function search(string $name, array $search, array $plan = ['verdict' => 'pass'], bool $approve = true, int $rows = 0, ?RunStatus $run = null, bool $notes = false, bool $second = false): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), $name, [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca'], 'entity_type' => 'dentist'], PlanStatus::Draft, [],
            $plan, ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        if ($approve) { $this->svc->approvePlan($pv->id); }
        $s = SearchState::fresh([])->with($search);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        if ($run !== null) {
            $now = \App\Lib\Clock::now();
            if ($second) {
                (new FileRunRepository($this->storage . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Complete, gmdate('Y-m-d\TH:i:s\Z', $now - 900),
                    gmdate('Y-m-d\TH:i:s\Z', $now - 330), ['search_id' => $s->id, 'credits' => 120], 'complete'));
            }
            (new FileRunRepository($this->storage . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, $second ? 2 : 1, $run, gmdate('Y-m-d\TH:i:s\Z', $now - 300),
                $run === RunStatus::Running ? null : gmdate('Y-m-d\TH:i:s\Z', $now - 60), ['search_id' => $s->id, 'credits' => 120], $run === RunStatus::Running ? null : 'complete'));
        }
        $repo = new FileRowRepository($this->storage . '/rows');
        for ($i = 0; $i < $rows; $i++) {
            $rid = RunService::newRowId();
            $repo->save(new DatasetRow($rid, $ds->id, 1, ['name' => 'Clinic ' . $i, 'phone' => $i === 0 ? '' : '+212 522 00 00 0' . $i], ['host' => 'clinics.example', 'url' => 'https://clinics.example/' . $i], [], 80, 'pending', null, $rid));
        }
        if ($notes) {
            $this->svc->updateDataset($ds->id, ['stats' => [
                'self_check' => ['note' => 'Adjusted after pass 1: added 5 searches (dentist casablanca phone, clinique dentaire casablanca, orthodontist casablanca, dental clinic maarif, dentiste gauthier) because the first pass found few rows.', 'search_id' => $s->id, 'pass' => 1],
                'leads' => ['count' => 1, 'items' => [['name' => 'Alpha clinic', 'host' => 'roundup.example']]],
            ]]);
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
