<?php
namespace App\Test\Refresh;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Refresh\RefreshSessions;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A refresh session through the real engine (v1's stepper, the frontier, the Discoverer, the row writer), on a scripted web:
 * Find more with refresh_core on reads the listings its rows came from again first, to their end, and tells at its end a
 * price its listing now shows otherwise (written, its versions kept), an entry its listing no longer shows (missing), the
 * rows of a listing that failed to load (unconfirmed, never removed), and nothing else; identity holds across refreshes.
 */
final class RefreshPassTest extends TestCase
{
    private string $dir;
    private FakePageReader $reader;
    /** @var array<string, list<array<string, string>>> url => the entries it lists now */
    private array $web = [];
    /** @var list<string> pages whose read fails */
    private array $failing = [];
    private string|false $parked = false;

    private const LIST = 'https://dir.test/list';
    private const LIST2 = 'https://dir.test/list?page=2';
    private const DEALS = 'https://deals.test/robots';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_refresh_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->parked = getenv('SJ_PARKED_ON');
        $this->web = [
            self::LIST => [['name' => 'Entry 1', 'price' => '10.00 EUR'], ['name' => 'Entry 2', 'price' => '12.00 EUR'], ['name' => 'Entry 3', 'price' => '13.00 EUR']],
            self::LIST2 => [['name' => 'Entry 4', 'price' => '14.00 EUR'], ['name' => 'Entry 5', 'price' => '15.00 EUR'], ['name' => 'Entry 6', 'price' => '16.00 EUR']],
            self::DEALS => [['name' => 'Deal A', 'price' => '99.00 EUR'], ['name' => 'Deal B', 'price' => '89.00 EUR']],
        ];
        $this->reader = new FakePageReader(function (string $url): array {
            if (in_array($url, $this->failing, true)) {
                throw new \RuntimeException('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}');
            }
            return ['fetched' => true] + FakePageReader::page($this->web[$url] ?? []);
        });
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{RunService, string} */
    private function ready(): array
    {
        $exec = new class($this->reader) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator {
                    public function next(string $u, int $p, ?string $h = null): ?string { return $u === 'https://dir.test/list' ? 'https://dir.test/list?page=2' : null; }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                return new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'robot vacuum prices', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price'],
        ]);
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 4])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => [self::LIST, self::DEALS]], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return array<string, \App\Lib\Harvester\Domain\DatasetRow> name => row */
    private static function byName(RunService $svc, string $id): array
    {
        $out = [];
        foreach ($svc->rows($id) as $r) { $out[(string) $r->fields['name']] = $r; }
        return $out;
    }

    /** @return array<string, string> row name => status, the rows a change set lists */
    private static function statuses(array $set): array
    {
        $out = [];
        foreach ($set['rows'] as $r) { $out[$r['name']] = $r['status']; }
        ksort($out);
        return $out;
    }

    public function test_a_refresh_reads_its_listings_again_and_tells_changed_missing_and_unconfirmed_rows(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $first = self::byName($svc, $id);
        $this->assertCount(8, $first);

        // The web changes: a price rises, an entry leaves the second page, the deals site refuses the read.
        $this->web[self::LIST][1]['price'] = '15.50 EUR';
        array_splice($this->web[self::LIST2], 1, 1);
        $this->failing = [self::DEALS];
        putenv('SJ_PARKED_ON=' . RefreshSessions::SWITCH);
        $this->reader->calls = [];

        $state = $svc->searchLoop()->findMore($id);

        $this->assertNotNull(SearchState::fromArray($svc->getDataset($id)->search)->refresh);
        $read = array_column($this->reader->calls, 'url');
        $this->assertSame([self::LIST, self::LIST2], array_values(array_slice(array_filter($read, static fn($u) => str_contains($u, 'dir.test')), 0, 2)),
            'the listing is read again to its end');
        $this->assertContains(self::DEALS, $read);
        $set = $svc->refresh()->latest($id);
        $this->assertNotNull($set, 'the session told its changes when it ended');
        $this->assertSame(['new' => 0, 'changed' => 1, 'unchanged' => 4, 'missing' => 1, 'unconfirmed' => 2, 'merged' => 0], $set['counts']);
        $this->assertSame(['Deal A' => 'unconfirmed', 'Deal B' => 'unconfirmed', 'Entry 2' => 'changed', 'Entry 5' => 'missing'], self::statuses($set));
        $this->assertSame(1, $set['pages_failed']);

        // The changed price is the row's now (the merge rules kept the old one); both versions are kept, and the old one is
        // where it was read first.
        $now = self::byName($svc, $id);
        // (Prices are stored as amounts: the row normaliser drops the currency the page writes.)
        $this->assertSame('15.50', $now['Entry 2']->fields['price']);
        $history = $svc->refresh()->cellHistory($id, $now['Entry 2']->id, 'price');
        $this->assertSame(['12.00', '15.50'], array_column($history, 'value'));
        $this->assertSame(['first', 'changed'], array_column($history, 'kind'));
        $this->assertSame(self::LIST, $history[0]['url']);
        $this->assertTrue($history[1]['current']);
        // The old reading at that source is gone from the field's sources (its version stays in the history).
        $this->assertSame(['15.50'], array_column($now['Entry 2']->fieldSources['price'], 'value'));
        // A missing row is kept, as it was: the person decides.
        $this->assertSame($first['Entry 5']->id, $now['Entry 5']->id);
        // Identity: every row kept its id.
        foreach ($first as $name => $r) { $this->assertSame($r->id, $now[$name]->id, $name); }

        // Restore the old price: the row holds it again, and the restore is a version of its own.
        $svc->refresh()->restore($id, $now['Entry 2']->id, 'price', 0);
        $this->assertSame('12.00', self::byName($svc, $id)['Entry 2']->fields['price']);
        $this->assertSame(['first', 'changed', 'restored'], array_column($svc->refresh()->cellHistory($id, $now['Entry 2']->id, 'price'), 'kind'));
    }

    public function test_a_second_refresh_on_an_unchanged_web_confirms_every_row_and_finds_no_change(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $ids = array_map(static fn($r) => $r->id, self::byName($svc, $id));
        putenv('SJ_PARKED_ON=' . RefreshSessions::SWITCH);

        $svc->searchLoop()->findMore($id);
        $svc->searchLoop()->findMore($id);

        $sets = $svc->refresh()->all($id);
        $this->assertCount(2, $sets);
        foreach ($sets as $set) {
            $this->assertSame(['new' => 0, 'changed' => 0, 'unchanged' => 8, 'missing' => 0, 'unconfirmed' => 0, 'merged' => 0], $set['counts']);
        }
        $this->assertSame($ids, array_map(static fn($r) => $r->id, self::byName($svc, $id)));
    }

    public function test_with_the_switch_off_find_more_is_no_refresh(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        putenv('SJ_PARKED_ON');

        $svc->searchLoop()->findMore($id);

        $this->assertNull(SearchState::fromArray($svc->getDataset($id)->search)->refresh);
        $this->assertNull($svc->refresh()->latest($id));
        $this->assertFalse(is_dir($this->dir . '/refresh/' . $id));
    }

    /** @var array<int, list<array<string, mixed>>> page => the Maps places a search gives on it */
    private array $places = [];

    /** @return array{RunService, string} a search whose rows are a Maps search's places, two pages of them */
    private function readyMaps(): array
    {
        $this->places = [
            1 => [['title' => 'Clinic One', 'address' => '1 Main St, Berlin', 'website' => 'https://one.test/', 'place_url' => 'https://maps.google.com/?cid=1', 'maps' => true],
                  ['title' => 'Clinic Two', 'address' => '2 Main St, Berlin', 'website' => 'https://two.test/', 'place_url' => 'https://maps.google.com/?cid=2', 'maps' => true]],
            2 => [['title' => 'Clinic Three', 'address' => '3 Main St, Berlin', 'website' => 'https://three.test/', 'place_url' => 'https://maps.google.com/?cid=3', 'maps' => true],
                  ['title' => 'Clinic Four', 'address' => '4 Main St, Berlin', 'website' => 'https://four.test/', 'place_url' => 'https://maps.google.com/?cid=4', 'maps' => true]],
        ];
        $exec = new class(fn(int $p): array => $this->places[$p] ?? [], $this->reader) extends EngineRunExecutor {
            public function __construct(private \Closure $page, private FakePageReader $reader) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class($this->page) implements SerpProvider {
                    public function __construct(private \Closure $page) {}
                    public function search(string $query, array $opts = []): array
                    {
                        return ($opts['search_type'] ?? '') === 'maps' ? ($this->page)((int) ($opts['page'] ?? 1)) : [];
                    }
                };
                $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                return new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'dental clinics in Berlin', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ], ['serp_search_type' => 'maps']);
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 4])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => [['query' => 'dental clinic berlin', 'params' => ['search_type' => 'maps']]]], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    public function test_a_maps_search_is_run_again_page_by_page_and_a_place_gone_from_its_results_is_unconfirmed(): void
    {
        [$svc, $id] = $this->readyMaps();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $first = self::byName($svc, $id);
        $this->assertCount(4, $first);

        // The second page's place moves its website; the first page loses a place; another renames itself (its place link stays).
        $this->places[2][0]['website'] = 'https://three-new.test/';
        unset($this->places[1][1]);
        $this->places[1][0]['title'] = 'Clinic One Berlin-Mitte';
        putenv('SJ_PARKED_ON=' . RefreshSessions::SWITCH);
        $svc->searchLoop()->findMore($id);

        $set = $svc->refresh()->latest($id);
        $this->assertSame(['new' => 0, 'changed' => 2, 'unchanged' => 1, 'missing' => 0, 'unconfirmed' => 1, 'merged' => 0], $set['counts']);
        $this->assertSame(['Clinic One Berlin-Mitte' => 'changed', 'Clinic Three' => 'changed', 'Clinic Two' => 'unconfirmed'], self::statuses($set));
        $now = self::byName($svc, $id);
        $this->assertSame($first['Clinic One']->id, $now['Clinic One Berlin-Mitte']->id, 'renamed, the same place: the same row');
        $this->assertSame('https://three-new.test/', rtrim((string) $now['Clinic Three']->fields['website'], '/') . '/');
    }
}
