<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{CostEntry, Dataset, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FilePlanVersionRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Details, Runs in a real headless Chrome against a real server, with what each run spent in its words (SpendSummary),
 * long ones too: a finished run of 1,234 credits and $0.37 of AI, and the run going on, so far. On a phone (390 and 360
 * px) no row overflows, the run's name keeps its room and the figures go under it; on a desktop (1440 and 1024 px) every
 * row is on one line as before. The same with the longest hosted wordings ("12,345 credits plus AI, not priced yet") put
 * in the rows. Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class RunsViewBrowserTest extends TestCase
{
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_runs_view_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_runs_view_');
    }

    public function test_a_runs_row_fits_a_phone_with_a_long_spend_and_stays_on_one_line_on_a_desktop(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        [$id, $done, $live] = $this->seed();
        (new \App\Lib\Settings\SettingsStore($this->storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '4',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'], dirname(__DIR__) . '/Support/steer-test-router.php');
        $cmd = [$node, __DIR__ . '/browser/runs-view.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', $id];
        $json = (string) shell_exec('timeout 300 ' . implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null');
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? '') . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $o = json_encode($out);

        foreach (['1440', '1024', '390', '360'] as $w) {
            $at = $out['widths'][$w] ?? [];
            $phone = (int) $w < 600;
            $this->assertTrue($at['open'] ?? false, $w . ': Runs open over the table: ' . $o);
            // The real rows: the words of each run's block (newest first: the run going on, then the finished one).
            $this->assertMatchesRegularExpression('#^\+0 · 2,345 credits and \$0\.12 of AI so far · \d+ min$#', $at['real']['rows'][0]['text'], $w . ': ' . $o);
            $this->assertSame('+12 · 1,234 credits and $0.37 of AI · 12 min', $at['real']['rows'][1]['text'], $w . ': ' . $o);
            foreach (['real', 'hosted'] as $case) {
                $say = $w . ' ' . $case . ': ' . $o;
                $this->assertSame([0, 0], [$at[$case]['pane'], $at[$case]['page']], $say);
                foreach ($at[$case]['rows'] as $row) {
                    $this->assertLessThanOrEqual(0, $row['overflow'], 'no row overflows: ' . $say);
                    $this->assertTrue($row['inside'], $say);
                    if ($phone) {
                        // The name and the state on one line, the figures under them; the name keeps most of the line.
                        $this->assertTrue($row['under'], $say);
                        $this->assertGreaterThanOrEqual(200, $row['name'], $say);
                    } else {
                        // As before this change: name, figures and state on one line.
                        $this->assertTrue($row['oneLine'], $say);
                        $this->assertGreaterThanOrEqual(130, $row['name'], $say);
                    }
                }
            }
        }
        $this->assertSame([], $out['pageErrors'] ?? [], 'no script error');
    }

    /** A running search: run 1 finished (12 rows, 12 min, 1,234 credits and $0.37 of AI), run 2 going on. @return array{0: string, 1: Run, 2: Run} */
    private function seed(): array
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->storage, null, $exec, $dispatcher);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], ['verdict' => 'pass'], [], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $s = SearchState::fresh([])->with(['status' => 'running', 'passes' => 1]);
        $svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        $now = \App\Lib\Clock::now();
        $done = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Complete, gmdate('Y-m-d\TH:i:s\Z', $now - 1800), gmdate('Y-m-d\TH:i:s\Z', $now - 1080),
            ['search_id' => $s->id, 'newRows' => 12], 'complete');
        $live = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 2, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z', $now - 300), null, ['search_id' => $s->id], null);
        $runs = new FileRunRepository($this->storage . '/runs');
        $runs->save($done);
        $runs->save($live);
        // The finished run's 12 rows: a run block says the rows of its own the table has.
        $rows = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->storage . '/rows');
        for ($i = 0; $i < 12; $i++) {
            $rows->saveWithNextRev(new \App\Lib\Harvester\Domain\DatasetRow("c$i", $ds->id, 1, ['name' => "Clinic $i"], [], [], 50, 'pending', null, "name:$i"));
        }
        $costs = new FileCostRepository($this->storage . '/cost');
        $costs->record(new CostEntry(bin2hex(random_bytes(8)), $ds->id, $done->id, 'ujeebu', 'discover:page', 1234.0, gmdate('Y-m-d\TH:i:s\Z', $now - 1100)));
        $costs->record(new CostEntry(bin2hex(random_bytes(8)), $ds->id, $done->id, 'LLM', 'llm:tokens', 370.0, gmdate('Y-m-d\TH:i:s\Z', $now - 1100)));
        (new FileRunEventRepository($this->storage . '/events'))->append(new RunEvent(bin2hex(random_bytes(8)), $live->id, 0, gmdate('Y-m-d\TH:i:s\Z', $now - 60),
            RunStage::Discover, 'progress', 'Reading clinics.example: 6 new', 2345.0, ['credits_total' => 2345.0, 'llm_usd' => 0.12]));
        return [$ds->id, $done, $live];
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
