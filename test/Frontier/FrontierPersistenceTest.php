<?php
namespace Test\Frontier;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The frontier lives in the dataset's frontier file per search: a pass leaves it there, Find more carries it
 * over, Clear rows and a new search reset it, and a stale writer can't put old cursors back.
 */
final class FrontierPersistenceTest extends TestCase
{
    private string $dir;
    private FakePageReader $reader;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Production\TempDir::make('sj_frontier_');
        $this->reader = new FakePageReader(static function (string $url): array {
            $p = preg_match('/page=(\d+)/', $url, $m) ? $m[1] : '1';
            return FakePageReader::page([['name' => "Entry {$p}a"], ['name' => "Entry {$p}b"]]);
        });
    }

    protected function tearDown(): void { \App\Test\Production\TempDir::remove($this->dir, 'sj_frontier_'); }

    /** @return array{RunService, string} */
    private function ready(): array
    {
        $reader = $this->reader;
        $exec = new class($reader) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator {
                    public function next(string $u, int $p, ?string $h = null): ?string { return $p >= 6 ? null : 'https://dir.test/list?page=' . ($p + 1); }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                return new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']]);
        // One round per pass: the listing is read two pages at a time.
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 1])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return list<string> */
    private function reads(): array
    {
        $urls = array_column($this->reader->calls, 'url');
        $this->reader->calls = [];
        return $urls;
    }

    private static function cursor(RunService $svc, string $id): array
    {
        return $svc->frontier($id)['cursors'][0];
    }

    public function test_a_pass_leaves_the_frontier_on_the_dataset_and_find_more_continues_it(): void
    {
        [$svc, $id] = $this->ready();
        $loop = $svc->searchLoop();

        $loop->begin($id, ['max_passes' => 1]);

        $search = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame($search->id, $svc->frontier($id)['search_id'], 'kept under the search id');
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2'], $this->reads());
        $c = self::cursor($svc, $id);
        $this->assertSame([Cursor::OPEN, 3, 'https://dir.test/list?page=3'], [$c['state'], $c['page'], $c['next']], 'it stands on page 3');

        // Find more is a new search that continues the open cursor where it stopped.
        $loop->findMore($id);
        $this->assertSame(['https://dir.test/list?page=3', 'https://dir.test/list?page=4'], $this->reads());
        $this->assertSame(SearchState::fromArray($svc->getDataset($id)->search)->id, $svc->frontier($id)['search_id']);
        $this->assertNotSame($search->id, $svc->frontier($id)['search_id']);
    }

    public function test_clear_rows_and_a_new_search_reset_the_frontier(): void
    {
        [$svc, $id] = $this->ready();
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);
        $searchId = SearchState::fromArray($svc->getDataset($id)->search)->id;
        $stale = $svc->frontier($id);

        $svc->clearRows($id);

        $cleared = $svc->frontier($id);
        $this->assertSame([], $cleared['cursors'] ?? [], 'Clear rows empties the frontier');
        $this->assertNotEmpty($cleared['epoch']);
        // A pass still running when the rows were cleared can't write its old cursors back.
        $svc->frontierStore($id, $searchId)->save(Frontier::fromArray($stale, $searchId));
        $this->assertSame($cleared, $svc->frontier($id));
        // Nor can a pass of another search.
        $svc->frontierStore($id, 'another-search')->save(Frontier::fromArray($cleared, 'another-search'));
        $this->assertSame($cleared, $svc->frontier($id));

        // The next pass reads the listing from page 1 again.
        $this->reads();
        $loop->findMore($id);
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2'], $this->reads());
        $this->assertSame(3, self::cursor($svc, $id)['page']);

        // A new search (begin) starts from an empty frontier too.
        $loop->begin($id, ['max_passes' => 1]);
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2'], $this->reads());
        $this->assertSame(SearchState::fromArray($svc->getDataset($id)->search)->id, $svc->frontier($id)['search_id']);
    }

    public function test_a_frontier_save_never_rewrites_the_dataset_record(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $searchId = SearchState::fromArray($svc->getDataset($id)->search)->id;
        $record = $this->dir . '/datasets/' . $id . '.json';
        $before = (string) file_get_contents($record);

        $f = $svc->frontierStore($id, $searchId)->load();
        $f->all()[0]->pagesRead = 99;
        $svc->frontierStore($id, $searchId)->save($f);

        $this->assertSame($before, (string) file_get_contents($record), 'dataset.json is untouched');
        $this->assertArrayNotHasKey('frontier', json_decode($before, true));
        $this->assertSame(99, $svc->frontier($id)['cursors'][0]['pages_read']);
        $this->assertFileExists($this->dir . '/frontier/' . $id . '.json');
    }

    public function test_a_frontier_kept_in_the_dataset_record_moves_to_its_own_file(): void
    {
        [$svc, $id] = $this->ready();
        $record = $this->dir . '/datasets/' . $id . '.json';
        $raw = json_decode((string) file_get_contents($record), true);
        $raw['frontier'] = ['search_id' => 'old', 'epoch' => null, 'cursors' => [['kind' => 'seed_url', 'value' => 'https://dir.test/list', 'page' => 4]]];
        file_put_contents($record, json_encode($raw));

        $this->assertSame(4, $svc->frontier($id)['cursors'][0]['page']);
        $this->assertArrayNotHasKey('frontier', json_decode((string) file_get_contents($record), true), 'moved out of the record');
        $this->assertSame(4, json_decode((string) file_get_contents($this->dir . '/frontier/' . $id . '.json'), true)['cursors'][0]['page']);
    }

    /**
     * Another process holds $lock, reads the record, waits $holdMs and (when $write) writes its
     * copy back with search.status=paused; $edit runs once it holds it. Returns how long $edit took (seconds).
     */
    private function whileAnotherProcessHolds(string $lock, string $record, int $holdMs, bool $write, callable $edit): float
    {
        $held = $this->dir . '/held-' . bin2hex(random_bytes(3));
        $script = sys_get_temp_dir() . '/sj_lockholder_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($script, <<<'PHP'
<?php
[, $lock, $record, $held, $holdMs, $write] = $argv;
@mkdir(dirname($lock), 0777, true);
$h = fopen($lock, 'c');
flock($h, LOCK_EX);
$d = json_decode(file_get_contents($record), true);   // its copy, read under the lock
touch($held);
usleep((int) $holdMs * 1000);
if ($write === '1') {
    $d['search']['status'] = 'paused';
    file_put_contents($record, json_encode($d));
}
flock($h, LOCK_UN);
PHP);
        $proc = proc_open([PHP_BINARY, $script, $lock, $record, $held, (string) $holdMs, $write ? '1' : '0'], [], $pipes);
        try {
            for ($i = 0; $i < 300 && !is_file($held); $i++) { usleep(10000); }
            $this->assertFileExists($held, 'the other process holds the lock');
            $t = microtime(true);
            $edit();
            return microtime(true) - $t;
        } finally {
            proc_close($proc);
            @unlink($script);
        }
    }

    public function test_a_web_edit_waits_for_the_record_lock_and_keeps_the_search_state_written_meanwhile(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $record = $this->dir . '/datasets/' . $id . '.json';

        // The engine (another process) holds the record lock, then writes the search state.
        $this->whileAnotherProcessHolds($this->dir . '/locks/record-' . $id . '.lock', $record, 400, true,
            fn() => $svc->updateDataset($id, ['name' => 'Renamed']));

        $after = $svc->getDataset($id);
        $this->assertSame('Renamed', $after->name);
        $this->assertSame('paused', $after->search['status'], 'the search state written meanwhile survives');
    }

    public function test_a_web_edit_does_not_wait_for_a_search_in_progress(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        // An inline pass holds the search lock for the whole search: edits go ahead regardless.
        $took = $this->whileAnotherProcessHolds($this->dir . '/locks/search-' . $id . '.lock', $this->dir . '/datasets/' . $id . '.json', 1500, false,
            fn() => $svc->patchDataset($id, static fn($d): array => ['output' => array_merge($d->output, ['sources_hidden' => true])]));

        $this->assertLessThan(1.0, $took, 'the edit returned while the search lock was held');
        $this->assertTrue($svc->getDataset($id)->output['sources_hidden']);
    }

    public function test_a_cancel_mid_pass_leaves_the_frontier_unchanged(): void
    {
        $svc = null;
        $id = null;
        $dir = $this->dir;
        // The user cancels while page 2 is being read.
        $this->reader = new FakePageReader(static function (string $url) use (&$svc, &$id, $dir): array {
            if (str_contains($url, 'page=2')) {
                foreach ($svc->runs($id) as $r) { (new FileCancellationStore($dir . '/cancel'))->cancel($r->id); }
            }
            $p = preg_match('/page=(\d+)/', $url, $m) ? $m[1] : '1';
            return FakePageReader::page([['name' => "Entry {$p}a"], ['name' => "Entry {$p}b"]]);
        });
        [$svc, $id] = $this->ready();

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2'], $this->reads(), 'the engine stopped at the cancel');
        $c = self::cursor($svc, $id);
        $this->assertSame([Cursor::OPEN, 1, 0], [$c['state'], $c['page'], $c['pages_read']], 'the frontier is as it was before the halted step');
    }
}
