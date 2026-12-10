<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The grid's header through a search's whole life, in a real headless Chrome against a real server
 * (php -S, its live stream and HTMX), while this test plays the search on the server's storage as
 * the engine would: the workbook opened while the search plans (a search started from a prompt has
 * no columns until the planner writes them), the planner's 7 columns, rows arriving, a row filled in
 * place, two rows cut at the pass end, the pass adding the request's own 2 columns, the person adding
 * one while the pass runs (Apply this change), more rows, a state change, the rows cleared (the
 * stream says reload), the pass ending. After every event the header names every column the rows
 * carry, drawn and showing at the top of the grid, and each row's values line up under them; the
 * page reloads only where the columns changed or the rows were cleared. The same on a phone.
 *
 * The page's header is rendered once; the stream builds each row from the dataset's columns as
 * they are now. Before the stream was held to the header's columns (Workbook::headSig), a page
 * opened while planning kept a header with no column names (only Sources and Source) over rows of
 * 7 values, until a reload; a pass adding columns left them without names the same way.
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class WorkbookHeaderBrowserTest extends TestCase
{
    private const COLUMNS = ['name', 'phone', 'email', 'website', 'address', 'city', 'rating'];
    private const LABELS = ['Name', 'Phone', 'Email', 'Website', 'Address', 'City', 'Rating'];
    /** What the pass adds (PassFinalizer: the qualifiers of the item the request names). */
    private const QUALIFIERS = ['specialty', 'opening_hours'];

    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;
    /** @var array<string, int> dataset id => rows added so far */
    private array $added = [];

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_wb_header_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        mkdir($this->tmp . '/steps');
        $this->svc = RunServiceFactory::fileBacked($this->storage);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_wb_header_');
    }

    public function test_the_header_names_every_column_through_a_searchs_live_life(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $desktop = $this->planning();
        $phone = $this->planning();
        // Workers: each page's live stream holds one, and one a page left behind holds it until it notices.
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '8',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9']);

        $steps = $this->tmp . '/steps';
        $driver = proc_open(['timeout', '300', $node, __DIR__ . '/browser/workbook-header.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', $steps, $desktop, $phone],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $played = [];
        // The driver asks for each step by name (its `want` file) and goes on once it is played.
        while (proc_get_status($driver)['running']) {
            $want = @file_get_contents($steps . '/want');
            if ($want === false || $want === '' || in_array($want, $played, true)) { usleep(25000); continue; }
            $this->play($want[0] === 'd' ? $desktop : $phone, substr($want, 2));
            $played[] = $want;
            touch($steps . '/done-' . $want);
        }
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $o = json_encode($out);

        $seven = self::LABELS;
        $nine = [...$seven, 'Specialty', 'Opening hours'];
        $ten = [...$nine, 'Languages'];
        // Each event: the columns the header must name, the rows on the grid, and whether the page
        // was rendered again for it (only where the columns changed or the rows were cleared).
        $this->assertLife($out['desktop'], [
            'planning'   => [[], 0, false],
            'planned'    => [$seven, 0, true],
            'rows'       => [$seven, 5, false],
            'filled'     => [$seven, 5, false],
            // The cut rows leave the view in place, with no page load (they stay on the page, Found leaves them out).
            'cut'        => [$seven, 3, false],
            'qualifiers' => [$nine, 3, true],
            'added'      => [$ten, 3, true],
            'more'       => [$ten, 6, false],
            'state'      => [$ten, 6, false],
            'cleared'    => [$ten, 0, true],
            'again'      => [$ten, 2, false],
            'ended'      => [$ten, 2, false],
        ], 'desktop', $o);
        $this->assertLife($out['phone'], [
            'planning'   => [[], 0, false],
            'planned'    => [$seven, 0, true],
            'rows'       => [$seven, 5, false],
            'qualifiers' => [$nine, 5, true],
            'ended'      => [$nine, 5, false],
        ], 'phone', $o);
        $this->assertSame('done', end($out['desktop'])['status'], $o);
        $this->assertSame('done', end($out['phone'])['status'], $o);
    }

    /** @param array<string, array{0: list<string>, 1: int, 2: bool}> $want */
    private function assertLife(array $looks, array $want, string $width, string $o): void
    {
        $this->assertSame(array_keys($want), array_column($looks, 'step'), $width . ': every event was played: ' . $o);
        $loads = null;
        foreach ($looks as $l) {
            [$names, $rows, $reloaded] = $want[$l['step']];
            $at = $width . ', ' . $l['step'] . ': ';
            $this->assertTrue($l['waited'], $at . 'the page showed the event in time: ' . json_encode($l));
            $this->assertTrue($l['head'], $at . 'the grid and its header are on the page: ' . json_encode($l));
            $this->assertSame($names, $l['names'], $at . 'the header names every column the rows carry: ' . json_encode($l));
            $this->assertTrue($l['drawn'], $at . 'every header cell is drawn: ' . json_encode($l));
            $this->assertFalse($l['faded'], $at . 'the header is not faded: ' . json_encode($l));
            $this->assertTrue($l['shows'], $at . 'the header is what shows at the top of the grid: ' . json_encode($l));
            $this->assertTrue($l['atTop'], $at . 'the header sits at the top of the grid box: ' . json_encode($l));
            $this->assertTrue($l['inWindow'], $at . 'the header is in the window: ' . json_encode($l));
            $this->assertSame($rows, $l['rows'], $at . json_encode($l));
            if ($rows > 0) { $this->assertSame([count($names)], $l['cells'], $at . "each row's values line up under the names: " . json_encode($l)); }
            if ($loads !== null) { $this->assertSame($loads + ($reloaded ? 1 : 0), $l['loads'], $at . ($reloaded ? 'rendered again, once' : 'not reloaded') . ': ' . json_encode($l)); }
            $loads = $l['loads'];
        }
    }

    /** A search started from a prompt, still planning: no columns yet (the planner writes them). */
    private function planning(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca',
            array_map(static fn(string $c): array => ['name' => $c, 'type' => 'string'], self::COLUMNS));
        $this->svc->patchDataset($ds->id, static fn(): array => ['schema' => []]);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'planning'])->toArray()]);
        $this->added[$ds->id] = 0;
        return $ds->id;
    }

    /** One step of the search, played on the server's storage as the engine (or the person elsewhere) would. */
    private function play(string $id, string $step): void
    {
        $rows = new RowStores($this->storage . '/rows');
        $all = static fn(): array => $rows->forDataset($id);
        match ($step) {
            // The planner writes the columns it chose, the plan is approved and pass 1 runs.
            'planned' => $this->planned($id),
            'rows' => $this->rows($id, 5, 1),
            // A merge fills a value of a row already on the grid (a row update).
            'filled' => array_map(static fn(DatasetRow $r) => $rows->modify($id, $r->id, static fn(DatasetRow $x): DatasetRow => $x->with(['fields' => ['rating' => '4.9'] + $x->fields])),
                array_filter($all(), static fn(DatasetRow $r): bool => ($r->fields['rating'] ?? '') === '')),
            // The pass end's cuts (the row-kind net): two rows of another kind.
            'cut' => array_map(static fn(DatasetRow $r) => $rows->modify($id, $r->id, static fn(DatasetRow $x): DatasetRow => $x->with(['reviewState' => 'cut', 'reviewReason' => 'another kind of thing'])),
                array_slice(array_values(array_filter($all(), static fn(DatasetRow $r): bool => ($r->fields['rating'] ?? '') !== '4.9')), 0, 2)),
            // The pass end adds the qualifiers the request names as columns (PassFinalizer), and the rows get their values.
            'qualifiers' => $this->qualifiers($id, $rows),
            'more' => $this->rows($id, 3, 2),
            'state' => $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['credits' => 120.0, 'passes' => 1])->toArray()]),
            'cleared' => $this->svc->clearRows($id),
            'again' => $this->rows($id, 2, 3),
            'ended' => $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'done'])->toArray()]),
        };
    }

    private function planned(string $id): void
    {
        $this->svc->patchDataset($id, static fn(): array => ['schema' => array_map(static fn(string $c): array => ['name' => $c, 'type' => 'string'], self::COLUMNS)]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['dentists casablanca'], 'seeds' => []], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $s = SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'running']);
        $this->svc->updateDataset($id, ['search' => $s->toArray()]);
        $run = new Run(bin2hex(random_bytes(8)), $id, $pv->id, 1, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z'), null, ['search_id' => $s->id], null);
        (new FileRunRepository($this->storage . '/runs'))->save($run);
        (new FileRunEventRepository($this->storage . '/events'))->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, 0, gmdate('Y-m-d\TH:i:s\Z'),
            RunStage::Discover, 'progress', 'search: dentists casablanca', 0.0, ['credits_total' => 5.0]));
    }

    private function qualifiers(string $id, RowStores $rows): void
    {
        $this->svc->patchDataset($id, static fn($d): array => ['schema' => [...$d->schema, ...array_map(static fn(string $c): array => ['name' => $c, 'type' => 'string'], self::QUALIFIERS)]]);
        foreach ($rows->forDataset($id) as $r) {
            $rows->modify($id, $r->id, static fn(DatasetRow $x): DatasetRow => $x->with(['fields' => $x->fields + ['specialty' => 'Orthodontics', 'opening_hours' => '9:00-18:00']]));
        }
    }

    /** $n rows of pass $cycle, every column the dataset has now filled (the first row's rating left for a merge). */
    private function rows(string $id, int $n, int $cycle): void
    {
        $repo = new RowStores($this->storage . '/rows');
        $columns = array_column($this->svc->getDataset($id)->schema, 'name');
        for ($i = 0; $i < $n; $i++) {
            $k = $this->added[$id]++;
            $fields = [];
            foreach ($columns as $c) { $fields[$c] = $c === 'rating' && $k === 0 ? '' : ucfirst($c) . ' ' . $k; }
            $rid = RunService::newRowId();
            $repo->save(new DatasetRow($rid, $id, $cycle, $fields, ['host' => 'clinics.example', 'url' => 'https://clinics.example/list'], [], 80, 'pending', null, $rid));
        }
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
