<?php
namespace Test\Service;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Enrich\AttemptRecord;
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * Detail pages as part of discovery: a host whose listings leave a wanted field to each entity's
 * own page gets those pages read right after its listing steps, counted as discovery, learned
 * per host across searches, and backfilled for earlier rows on Find more.
 */
final class DetailPhaseTest extends TestCase
{
    private string $dir;
    private FakePageReader $reader;
    private ?CostMeter $meter = null;
    /** Credits each fetched page costs. */
    private int $pageCredits = 0;
    /** @var array<string,int> url => credits for that page (a proxy step-up costs more) */
    private array $pricey = [];
    /** Entries per listing page. */
    private int $perPage = 3;
    /** Listing pages a listing has. */
    private int $lastPage = 4;
    /** @var array{0:int,1:float,2:int}|null detail reads: learn_after, missing_share, max_per_step (null: off) */
    private ?array $detail = [5, 0.8, 25];
    /** The gap fill's share of the pass's credit cap (null: the engine default). */
    private ?float $fillShare = null;
    /** @var list<string> detail pages without a phone */
    private array $noPhone = [];
    /** @var list<string> pages whose read fails */
    private array $failing = [];
    /** Listing entries carry no link to their own page (a text view that drops links). */
    private bool $noLinks = false;
    /** Detail pages show an email too. */
    private bool $withEmail = false;
    /** Listing entries carry their links only when read so as to keep them (a relink read). */
    private bool $linksOnlyWhenKept = false;
    /** Detail pages show a price (listings never do). */
    private bool $withPrice = false;
    /** The dataset's schema. */
    private array $schema = [
        ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
    ];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_detail_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->reader = new FakePageReader(function (string $url): array {
            if (in_array($url, $this->failing, true)) { throw new \RuntimeException('HTTP 500'); }
            $credits = $this->pricey[$url] ?? $this->pageCredits;
            if ($credits > 0) { $this->meter?->record('ujeebu', 'markdown', $credits, 0.0); }
            return ['fetched' => true] + $this->answer($url);
        });
    }

    private function answer(string $url): array
    {
        if (preg_match('#/p/(\d+)$#', $url, $m)) {
            $entry = ['name' => "Entry {$m[1]}"];
            if (!in_array($url, $this->noPhone, true)) { $entry['phone'] = '+44 20 7946 0' . str_pad($m[1], 3, '0', STR_PAD_LEFT); }
            if ($this->withEmail) { $entry['email'] = "entry{$m[1]}@entry.example"; }
            if ($this->withPrice) { $entry['price'] = ((int) $m[1] + 10) . '.00 EUR'; }
            return FakePageReader::page([$entry], 'markdown-llm', 'detail');
        }
        $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
        $entries = [];
        for ($j = 1; $j <= $this->perPage; $j++) {
            $e = ($p - 1) * $this->perPage + $j;
            $kept = !empty($this->reader->calls[count($this->reader->calls) - 1]['hints']['links']);
            $linked = $this->linksOnlyWhenKept ? $kept : !$this->noLinks;
            $entries[] = ['name' => "Entry {$e}"] + ($linked ? ['_detail_url' => "https://dir.test/p/{$e}"] : []);
        }
        return FakePageReader::page($entries);
    }

    /** @return array{RunService, string} */
    private function ready(): array
    {
        $exec = new class($this->reader, fn(CostMeter $m) => $this->meter = $m, fn() => [$this->detail, $this->fillShare, $this->lastPage]) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private \Closure $onMeter, private \Closure $settings) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                [$detail, $share, $last] = ($this->settings)();
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class($last) implements Paginator {
                    public function __construct(private int $last) {}
                    public function next(string $u, int $p, ?string $h = null): ?string { return $p >= $this->last ? null : 'https://dir.test/list?page=' . ($p + 1); }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), $meter = new CostMeter(), $config);
                ($this->onMeter)($meter);
                $orch->useGapFiller(new GapFiller($this->reader));
                if ($share !== null) { $orch->gapFillShare($share); }
                if ($detail !== null) { $orch->detailReads(...$detail); }
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', $this->schema);
        // Two rounds per pass: pages 1-2, then pages 3-4.
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 2])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return list<string> the URLs read, in order */
    private function urls(): array
    {
        return array_column($this->reader->calls, 'url');
    }

    /** @return list<string> the detail pages read, in order */
    private function detailReads(): array
    {
        return array_values(array_filter($this->urls(), static fn($u) => str_contains($u, '/p/')));
    }

    private static function p(int ...$n): array
    {
        return array_map(static fn($i) => "https://dir.test/p/{$i}", $n);
    }

    /** @return array<string, \App\Lib\Harvester\Domain\DatasetRow> name => row */
    private static function byName(RunService $svc, string $id): array
    {
        $out = [];
        foreach ($svc->rows($id) as $r) { $out[(string) $r->fields['name']] = $r; }
        ksort($out, SORT_NATURAL);
        return $out;
    }

    public function test_host_learns_detail_fields_after_learn_after_rows(): void
    {
        // Unit: 4 rows without a phone teach nothing; the 5th (of 5 linking their own page) does.
        $f = new Frontier('s1');
        $rows = array_fill(0, 4, ['fields' => ['name' => 'X', 'phone' => ''], 'detail' => true]);
        $this->assertSame([], $f->learnFields('www.dir.test', $rows, ['phone'], 5, 0.8));
        $this->assertSame(['phone'], $f->learnFields('www.dir.test', [['fields' => ['name' => 'Y'], 'detail' => true]], ['phone'], 5, 0.8));
        $this->assertSame(['phone'], $f->detailFields('dir.test'));
        // Rows that don't link their own page teach nothing: nothing could be read there.
        $g = new Frontier('s1');
        $this->assertSame([], $g->learnFields('other.test', array_fill(0, 6, ['fields' => [], 'detail' => false]), ['phone'], 5, 0.8));

        // In a pass: the host is learned once its listings yielded 5 rows, kept on the frontier
        // and in the host knowledge (by field kind, for later searches).
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $stored = $svc->frontier($id);
        $this->assertSame(['phone'], $stored['hosts']['dir.test']['detail_fields']);
        $this->assertSame(['phone'], $svc->hostKnowledge()->detailKeys('dir.test'));
        $this->assertSame(1, $svc->hostKnowledge()->all()['dir.test']['detail_fields_seen']['phone']);
        $this->assertFileExists($this->dir . '/knowledge/rules.json', 'kept with the site rules');
    }

    public function test_detail_reads_follow_listing_page_and_fill_fields_via_detail(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(array_merge(['https://dir.test/list', 'https://dir.test/list?page=2'], self::p(1, 2, 3, 4, 5, 6),
            ['https://dir.test/list?page=3', 'https://dir.test/list?page=4'], self::p(7, 8, 9, 10, 11, 12)), $this->urls(),
            "each listing step is followed by its rows' detail pages; the gap fill has nothing left to read");
        foreach (self::byName($svc, $id) as $r) {
            $this->assertNotSame('', (string) ($r->fields['phone'] ?? ''));
            $this->assertSame('detail', $r->fieldSources['phone'][0]['via']);
            $this->assertSame(AttemptRecord::READ, AttemptRecord::state($r, 'phone', AttemptRecord::DETAIL));
            $this->assertCount(1, $r->sources, 'a detail page is no listing the entity was seen on');
        }
        $run = $svc->runs($id)[0];
        $this->assertSame(12, $run->summary['detailPages']);
        $this->assertSame(16, $run->summary['pages'], 'detail pages are discovery pages');
        $this->assertSame(12, $run->summary['filled']);
        $events = array_map(static fn($e) => $e->message, $svc->runEvents($run->id));
        $this->assertContains('read 6 detail pages on dir.test: 6 fields filled', $events);
        $state = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame(12, $state->summary['detail_pages'] ?? null, 'the end-of-search summary counts them');
        $cursor = $svc->frontier($id)['cursors'][0];
        $this->assertSame([4, 12], [$cursor['pages_read'], $cursor['detail_pages']], 'the host page share counts listing pages only');
    }

    public function test_detail_reads_not_limited_by_gap_fill_share_but_by_pass_caps(): void
    {
        // The gap fill alone may spend 10% of 60 credits (two pages); detail reads are discovery
        // and go on to the pass's credit cap, checked before each read.
        [$svc, $id] = $this->ready();
        $this->perPage = 10;
        $this->pageCredits = 3;
        $this->fillShare = 0.1;
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 60, 'ask_credits' => 60])]);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(...range(1, 18)), $this->detailReads(), '2 listing pages (6 credits), then 18 detail pages up to the cap');
        $run = $svc->runs($id)[0];
        $this->assertLessThanOrEqual(60.0, (float) $run->summary['credits']);

        // The search's approval threshold stops them too: 30 credits left before it.
        $this->reader->calls = [];
        $this->fillShare = 0.0;
        [$svc2, $id2] = $this->ready();
        $svc2->updateDataset($id2, ['budget' => array_merge($svc2->getDataset($id2)->budget, ['max_credits' => 60])]);
        $svc2->searchLoop()->begin($id2, ['max_passes' => 1, 'ask_credits' => 30]);
        $this->assertSame(self::p(...range(1, 8)), $this->detailReads(), '6 + 8 x 3 = 30 credits: no detail read past the threshold');
    }

    public function test_new_search_uses_host_knowledge_from_first_page(): void
    {
        // An earlier search found the host's phones on its detail pages. This search can't learn
        // it itself (it would need 100 rows), yet reads them after its first listing page.
        [$svc, $id] = $this->ready();
        $this->detail = [100, 0.8, 25];
        $this->perPage = 1;
        $this->lastPage = 1;
        $svc->hostKnowledge()->noteDetailFields('www.dir.test', ['phone']);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(['https://dir.test/list', 'https://dir.test/p/1'], $this->urls());
        $this->assertSame('detail', self::byName($svc, $id)['Entry 1']->fieldSources['phone'][0]['via']);
    }

    public function test_find_more_backfills_existing_rows_from_detail_hosts_once(): void
    {
        // A first search read no detail pages (no gap fill could reach them either).
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame([], $this->detailReads());
        $this->assertCount(12, $svc->rows($id));

        // Later the host is known to hold phones on its detail pages: Find more reads the earlier
        // rows' detail pages first (its listings are unchanged and add nothing).
        $this->detail = [5, 0.8, 25];
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame(self::p(...range(1, 12)), $this->detailReads());
        $this->assertSame('https://dir.test/p/1', $this->urls()[0], 'the backlog is the first step');
        foreach (self::byName($svc, $id) as $r) {
            $this->assertSame('detail', $r->fieldSources['phone'][0]['via']);
        }

        // Once read, never again.
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);
        $this->assertSame([], $this->detailReads());
    }

    public function test_detail_tried_prevents_rereads_across_searches(): void
    {
        // p/1 has no phone; p/2 fails twice. Each is read at most as the rule allows: a page read
        // once is never read again for that field; a failed read is retried once.
        [$svc, $id] = $this->ready();
        $this->perPage = 5;
        $this->lastPage = 1;
        $this->noPhone = ['https://dir.test/p/1'];
        $this->failing = ['https://dir.test/p/2'];
        $this->fillShare = 0.0;

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame(self::p(1, 2, 3, 4, 5), $this->detailReads());
        $rows = self::byName($svc, $id);
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($rows['Entry 1'], 'phone', AttemptRecord::DETAIL));
        $this->assertSame(AttemptRecord::FAILED, AttemptRecord::state($rows['Entry 2'], 'phone', AttemptRecord::DETAIL));

        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);
        $this->assertSame(self::p(2), $this->detailReads(), 'only the failed page, once more');
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state(self::byName($svc, $id)['Entry 2'], 'phone', AttemptRecord::DETAIL));

        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);
        $this->assertSame([], $this->detailReads());
    }

    public function test_an_install_whose_providers_bill_in_their_own_units_estimates_no_credit(): void
    {
        // A self-hosted install on Serper and ScrapingBee, no Ujeebu (QA A-2): no credit is metered, so none is estimated.
        [$svc, $id] = $this->ready();
        $was = getenv('SCOURJET_STORAGE');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        try {
            (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['connections' => [
                'serper' => ['adapter' => 'serper', 'key' => 'serper-key-1234567'], 'scrapingbee' => ['adapter' => 'scrapingbee', 'key' => 'bee-key-1234567'],
            ]]);
            $this->assertSame(0.0, $svc->perPage($svc->getDataset($id))[0]);
            // With a Ujeebu key beside them: its credits are metered, so estimated.
            (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
            $this->assertSame(RunService::DEFAULT_CREDITS_PER_PAGE, $svc->perPage($svc->getDataset($id))[0]);
        } finally {
            putenv($was === false ? 'SCOURJET_STORAGE' : 'SCOURJET_STORAGE=' . $was);
        }
    }

    public function test_estimate_uses_measured_credits_per_page_with_proxy(): void
    {
        // No history anywhere: a conservative 10 credits a page.
        [$svc, $id] = $this->ready();
        $this->assertSame(RunService::DEFAULT_CREDITS_PER_PAGE, $svc->perPage($svc->getDataset($id))[0]);

        // A pass whose listing pages cost 10 credits, one of them stepped up to a stronger proxy
        // (40): its pages, detail pages included, cost what was measured.
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->perPage = 1;
        $this->pageCredits = 10;
        $this->pricey = ['https://dir.test/list?page=2' => 40];
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $run = $svc->runs($id)[0];
        $this->assertSame(4, $run->summary['pages']);
        $measured = 70.0 / 4;   // 10 + 40 + 10 + 10

        // Find more starts a search with no history of its own: the dataset's measured price is
        // used, for a fill and for its first pass (the backlog of detail pages included).
        $svc->patchDataset($id, static fn($d): array => ['search' => SearchState::fresh(SearchState::defaultLimits())->with(['status' => 'done'])->toArray()]);
        $svc->patchDataset($id, static fn($d): array => ['schema' => array_merge($d->schema, [['name' => 'email', 'type' => 'email', 'role' => 'contact']])]);
        $this->assertEqualsWithDelta($measured, $svc->perPage($svc->getDataset($id))[0], 0.001);
        $est = $svc->fillEstimate($id, ['email']);
        $this->assertSame((int) ceil($est['pages'] * $measured), $est['credits']);
        $this->assertSame(4, $est['pages']);

        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);
        $pass = $svc->passEstimate($id, true);
        $this->assertSame(4 + 4, $pass['pages'], 'the pages a pass read, plus the four rows still needing their detail page');
        $this->assertEqualsWithDelta(8 * $measured, $pass['credits'], 0.001);
        $this->assertSame(0, $pass['leads'], 'no leads waiting');
        $svc->patchDataset($id, static fn($d): array => ['stats' => array_replace($d->stats, ['leads' => ['count' => 3, 'items' => []]])]);
        $this->assertSame(3, $svc->passEstimate($id, true)['leads'], 'the leads a pass would follow are counted');

        // A dataset with no runs of its own uses what the host knowledge measured (the pass
        // recorded its host's 70 credits over 4 pages; another search 130 over 4 more).
        $this->assertEquals(['credits' => 70.0, 'pages' => 4], array_intersect_key($svc->hostKnowledge()->all()['dir.test'], ['credits' => 1, 'pages' => 1]));
        $svc->hostKnowledge()->notePages('dir.test', 130.0, 4);
        $other = $svc->createCustomDataset(WorkspaceContext::default(), 'other', [['name' => 'name', 'type' => 'string', 'role' => 'identity']])->id;
        $this->assertEqualsWithDelta(200.0 / 8, $svc->perPage($svc->getDataset($other))[0], 0.001);
    }

    public function test_find_more_asks_first_when_its_estimate_crosses_the_approval_threshold(): void
    {
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->pageCredits = 300;   // 4 listing pages: 1200 credits a pass, past the default 1000
        $svc->searchLoop()->begin($id, ['max_passes' => 1, 'ask_credits' => 100000, 'max_credits' => 100000]);
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 100000])]);
        $this->reader->calls = [];

        $state = $svc->searchLoop()->findMore($id);

        $this->assertSame('waiting', $state->status);
        $this->assertSame('Find more', $state->pending['step']);
        // The pass's 4 listing pages, and the 12 stored rows' detail pages: they link their own
        // pages and all lack a phone, so their host holds it there (learned from stored rows).
        $this->assertEqualsWithDelta(1200.0 + 12 * 300.0, $state->pending['est_credits'], 0.001);
        $this->assertSame([], $this->urls(), 'nothing is read before the go-ahead');
        $svc->searchLoop()->approve($id);
        $this->assertNotSame([], $this->urls());
    }

    public function test_find_more_gives_earlier_rows_their_detail_links_from_saved_listing_pages(): void
    {
        // The first search read the listings' text views, which dropped every link.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->noLinks = true;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertCount(12, $svc->rows($id));
        // Its saved copies of the listing pages hold the links (an HTML copy).
        $cache = $svc->pageCache($svc->getDataset($id));
        foreach (range(1, 4) as $p) {
            $anchors = '';
            foreach (range(($p - 1) * 3 + 1, $p * 3) as $e) { $anchors .= "<li><a href=\"/p/{$e}\">Entry {$e}</a></li>"; }
            $cache->put($p === 1 ? 'https://dir.test/list' : "https://dir.test/list?page={$p}", 'html-text;js', "<html><body><ul>{$anchors}</ul></body></html>", 5, 'html');
        }

        // The host is now known to hold phones on its detail pages: Find more gives the earlier
        // rows their links from the saved copies (nothing fetched for that), then reads them first.
        $this->detail = [5, 0.8, 25];
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame(self::p(...range(1, 12)), array_slice($this->urls(), 0, 12), 'no listing page is read to find the links');
        foreach (self::byName($svc, $id) as $name => $r) {
            $this->assertSame('https://dir.test/p/' . substr($name, 6), $r->source['detail_url']);
            $this->assertSame('detail', $r->fieldSources['phone'][0]['via']);
        }
    }

    public function test_find_more_rereads_listing_pages_whose_rows_lack_detail_links(): void
    {
        // The first search read listing views that dropped every link: 12 rows, no phones, no
        // links to their own pages; its listing was exhausted after 4 pages.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->noLinks = true;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame('exhausted', $svc->frontier($id)['cursors'][0]['state']);

        // Find more: the listing now shows the links, and has grown to 6 pages. Its 4 pages are
        // read again (not page 5: at most what was read before), the rows are seen with their
        // links, and their detail pages follow. The estimate counts those pages.
        $this->noLinks = false;
        $this->lastPage = 6;
        $this->detail = [5, 0.8, 25];
        $est = $svc->passEstimate($id, true);
        $this->assertSame(4 + 4 + 12, $est['pages'], "a pass's 4 pages, 4 listing pages again, 12 detail pages");
        $this->assertArrayHasKey('llm_usd', $est);
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame(array_merge(['https://dir.test/list', 'https://dir.test/list?page=2'], self::p(1, 2, 3, 4, 5, 6),
            ['https://dir.test/list?page=3', 'https://dir.test/list?page=4'], self::p(7, 8, 9, 10, 11, 12)), $this->urls());
        foreach (self::byName($svc, $id) as $name => $r) {
            $this->assertSame('https://dir.test/p/' . substr($name, 6), $r->sources[0]['detail_url']);
            $this->assertSame('detail', $r->fieldSources['phone'][0]['via']);
        }
        $cursor = $svc->frontier($id)['cursors'][0];
        $this->assertSame(['exhausted', 0], [$cursor['state'], $cursor['relink_left']], 'back to its state afterwards');
    }

    /** @return list<string> the listing pages read, in order */
    private function listingReads(): array
    {
        return array_values(array_filter($this->urls(), static fn($u) => str_contains($u, '/list')));
    }

    public function test_a_second_find_more_on_a_host_whose_pages_carry_no_entity_links_reads_no_listing_page_again(): void
    {
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->noLinks = true;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->detail = [5, 0.8, 25];

        // Find more reads the 4 pages again: they carry no links to the entities' own pages.
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2', 'https://dir.test/list?page=3', 'https://dir.test/list?page=4'], $this->listingReads());

        // The next Find more doesn't: nothing improved (page 1 is only rechecked, as always).
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);
        $this->assertSame(['https://dir.test/list'], $this->listingReads());

        // Once the host's link share improves (saved pages give 3 rows theirs), a later search
        // reads them again — the walk's 4 pages, not the count of pages it has read by now, though
        // the listing has 6 pages by now.
        $this->assertGreaterThan(4, $svc->frontier($id)['cursors'][0]['pages_read']);
        $svc->pageCache($svc->getDataset($id))->put('https://dir.test/list', 'html-text;js',
            '<ul><li><a href="/p/1">Entry 1</a></li><li><a href="/p/2">Entry 2</a></li><li><a href="/p/3">Entry 3</a></li></ul>', 5, 'html');
        $this->noLinks = false;
        $this->lastPage = 6;
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2', 'https://dir.test/list?page=3', 'https://dir.test/list?page=4'], $this->listingReads());
    }

    public function test_a_field_the_detail_pages_never_give_is_unlearned_for_the_host(): void
    {
        // Earlier searches said the host's detail pages hold its phones; they no longer do.
        [$svc, $id] = $this->ready();
        $this->noPhone = self::p(...range(1, 12));
        $this->fillShare = 0.0;   // the gap fill's own once-per-search tries left out
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        // The first step probes learn_after = 5 pages; they gave none: no more detail reads this search.
        $this->assertSame(self::p(1, 2, 3, 4, 5), $this->detailReads());
        $this->assertSame(['phone'], $svc->frontier($id)['hosts']['dir.test']['dropped']);
        $this->assertSame([], $svc->hostKnowledge()->detailKeys('dir.test'), 'the knowledge forgot its one count: it falls out');
        $this->assertSame([5, 0], $svc->hostKnowledge()->all()['dir.test']['detail_yield']['phone']);
    }

    public function test_unlearning_is_per_field_not_per_host(): void
    {
        // The detail pages give emails but no phones: only the phone is dropped.
        [$svc, $id] = $this->ready();
        $svc->patchDataset($id, static fn($d): array => ['schema' => array_merge($d->schema, [['name' => 'email', 'type' => 'email', 'role' => 'contact']])]);
        $this->noPhone = self::p(...range(1, 12));
        $this->fillShare = 0.0;
        $this->withEmail = true;
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone', 'email']);
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['email']);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(...range(1, 12)), $this->detailReads(), 'the email is still read there');
        $this->assertSame(['phone'], $svc->frontier($id)['hosts']['dir.test']['dropped']);
        $this->assertSame(['email'], $svc->hostKnowledge()->detailKeys('dir.test'));
        $this->assertSame(3, $svc->hostKnowledge()->all()['dir.test']['detail_fields_seen']['email'], 'this search found it there too');
        $this->assertSame(0, $svc->hostKnowledge()->all()['dir.test']['detail_fields_seen']['phone'], 'its count and this search\'s own both taken back');
        foreach (self::byName($svc, $id) as $r) {
            $this->assertSame('detail', $r->fieldSources['email'][0]['via']);
        }
    }

    public function test_the_relink_estimate_finds_a_row_host_from_its_source_url(): void
    {
        // Rows saved without a source host (an older build): their source URL names it.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->noLinks = true;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        foreach ($svc->rows($id) as $r) {
            $svc->updateRow($id, $r->id, static fn($row) => $row->with(['source' => array_diff_key($row->source, ['host' => 1])]));
        }

        $this->assertSame(['pages' => 4, 'details' => 12], $svc->estimates()->relinkEstimate($svc->getDataset($id)));
    }

    public function test_a_product_schema_whose_price_is_only_on_detail_pages_reads_them(): void
    {
        // Every non-identity field is a candidate, not only contact fields: listings show names,
        // each product's own page its price.
        $this->schema = [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price', 'role' => 'value'],
        ];
        $this->withPrice = true;
        [$svc, $id] = $this->ready();

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(...range(1, 12)), $this->detailReads());
        $this->assertSame(['price'], $svc->frontier($id)['hosts']['dir.test']['detail_fields']);
        $this->assertSame(['price'], $svc->hostKnowledge()->detailKeys('dir.test'), 'known by its type for later searches');
        foreach (self::byName($svc, $id) as $name => $r) {
            $this->assertSame(((int) substr($name, 6) + 10) . '.00 EUR', $r->fields['price']);
            $this->assertSame('detail', $r->fieldSources['price'][0]['via']);
        }
        $this->assertContains('dir.test lists price only on its detail pages: reading them',
            array_map(static fn($e) => $e->message, $svc->runEvents($svc->runs($id)[0]->id)));
    }

    public function test_the_gap_fill_and_the_detail_phase_share_the_attempt_record(): void
    {
        // p/1 has no phone: the detail phase read it for the phone, so the gap fill after the
        // round doesn't read it again; it records its own attempt beside the detail one.
        [$svc, $id] = $this->ready();
        $this->perPage = 5;
        $this->lastPage = 1;
        $this->noPhone = self::p(1);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(1, 2, 3, 4, 5), $this->detailReads(), 'each detail page once');
        $row = self::byName($svc, $id)['Entry 1'];
        $sid = SearchState::fromArray($svc->getDataset($id)->search)->id;
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($row, 'phone', AttemptRecord::DETAIL));
        $this->assertSame($sid, AttemptRecord::of($row)['phone'][AttemptRecord::FILL][AttemptRecord::READ] ?? null, 'the gap fill counts it as tried');
        $this->assertSame(['phone'], array_keys($row->notes['attempts']));
        $this->assertSame([AttemptRecord::DETAIL, AttemptRecord::FILL], array_keys($row->notes['attempts']['phone']), 'one record, an entry per via');
    }

    public function test_the_gap_fill_honours_the_fields_the_detail_phase_dropped_and_so_does_the_estimate(): void
    {
        // Two earlier searches said the host's detail pages hold its phones; this one finds none
        // on the 5 pages the first step probes and drops the phone there. The rows the next round finds
        // are read for it neither by the detail phase nor by the gap fill (which runs: its share
        // is the default), and the estimate of what the search still needs agrees.
        [$svc, $id] = $this->ready();
        $this->noPhone = self::p(...range(1, 12));
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(1, 2, 3, 4, 5), $this->detailReads());
        $this->assertSame(['phone'], $svc->frontier($id)['hosts']['dir.test']['dropped']);
        $this->assertSame(['phone'], $svc->hostKnowledge()->detailKeys('dir.test'), 'still known from the other search');
        $ds = $svc->getDataset($id);
        $this->assertSame(0, $svc->estimates()->detailBacklog($ds), 'this search reads no more of them');
        $this->assertSame(0, $svc->estimates()->detailBacklog($ds, true), 'nor would a new search: the drop carries over, so Find more does not probe again');
        $sid = SearchState::fromArray($ds->search)->id;
        $this->assertSame($sid, AttemptRecord::of(self::byName($svc, $id)['Entry 12'])['phone'][AttemptRecord::FILL][AttemptRecord::READ] ?? null, 'nothing left for the gap fill there');
        $this->assertNull(AttemptRecord::state(self::byName($svc, $id)['Entry 12'], 'phone', AttemptRecord::DETAIL));
    }

    /**
     * The next search's estimate reads every row with its saved pages (seconds on a search of thousands of rows, on every page
     * that says its price): its detail and reveal pages are worked out once per change and read back until one.
     */
    public function test_the_next_search_estimates_pages_are_worked_out_once_per_change(): void
    {
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $first = $svc->passEstimate($id, true);
        // As if 100 more detail pages were counted: read back, not counted again.
        $this->changeStoredEstimate($id, static function (array $v): array { $v[0] += 100; return $v; });
        $this->assertSame($first['pages'] + 100, $svc->passEstimate($id, true)['pages']);
        $row = $svc->rows($id)[0];
        $svc->updateRow($id, $row->id, static fn($r) => $r->with(['fields' => ['name' => $r->fields['name'] . ' Ltd'] + $r->fields]));
        $this->assertSame($first['pages'], $svc->passEstimate($id, true)['pages'], 'a row changed: counted again');
    }

    /**
     * The next search's stored estimate ([detail pages, fresh ones, reveal pages, fresh ones]) changed by $change where the
     * search keeps it, whichever store holds its rows (RowStores says): its database's memo, else its files' .memo.json.
     */
    private function changeStoredEstimate(string $id, callable $change): void
    {
        $rows = $this->dir . '/rows';
        if ((new RowStores($rows))->storeOf($id) === 'db') {
            $pdo = new \PDO('sqlite:' . "$rows/$id/" . SqliteRowRepository::FILE, null, null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READWRITE]);
            $pdo->exec('PRAGMA busy_timeout=5000');
            $v = $pdo->query("SELECT v FROM memo WHERE what = 'value:estimate_new'")->fetchColumn();
            $this->assertIsString($v, 'the estimate is stored');
            $pdo->prepare("UPDATE memo SET v = ? WHERE what = 'value:estimate_new'")->execute([json_encode($change(json_decode($v, true)))]);
            return;
        }
        $memo = "$rows/$id/.memo.json";
        $this->assertFileExists($memo, 'the estimate is stored');
        $stored = json_decode((string) file_get_contents($memo), true);
        $stored['estimate_new']['v'] = $change($stored['estimate_new']['v']);
        file_put_contents($memo, json_encode($stored));
    }

    public function test_the_backlog_estimate_and_the_backlog_reads_agree(): void
    {
        // A first search read no detail pages. Later the host is known to hold prices on them:
        // Find more's estimate counts the rows its backlog reads, and the backlog reads them.
        $this->schema = [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price', 'role' => 'value'],
        ];
        $this->withPrice = true;
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['price']);
        $this->detail = [5, 0.8, 25];

        $estimate = $svc->estimates()->detailBacklog($svc->getDataset($id), true);
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame(12, $estimate);
        $this->assertSame(self::p(...range(1, 12)), array_slice($this->urls(), 0, $estimate), 'the backlog is the first step');
        $this->assertSame($estimate, count($this->detailReads()));
    }

    public function test_a_relink_reads_listing_pages_so_that_entry_links_are_kept(): void
    {
        // The first search read text views that drop every link. Find more reads the listing
        // pages again for the links, asking the reader to keep them: the rows are seen with their
        // links, and their detail pages follow.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->noLinks = true;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->detail = [5, 0.8, 25];
        $this->linksOnlyWhenKept = true;
        $this->reader->calls = [];

        $svc->searchLoop()->findMore($id);

        $relinkReads = array_values(array_filter($this->reader->calls, static fn($c) => str_contains($c['url'], '/list')));
        $this->assertTrue(!empty($relinkReads[0]['hints']['links']), 'the relink read keeps entry links');
        $this->assertSame(self::p(...range(1, 12)), $this->detailReads());
    }

    /** Find more after a first search whose listing views dropped every link; page 1's saved HTML holds its three entries' links. */
    private function readyWithSavedLinksForPageOne(): array
    {
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->noLinks = true;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $svc->pageCache($svc->getDataset($id))->put('https://dir.test/list', 'html-text;js',
            '<ul><li><a href="/p/1">Entry 1</a></li><li><a href="/p/2">Entry 2</a></li><li><a href="/p/3">Entry 3</a></li></ul>', 5, 'html');
        $this->detail = [5, 0.8, 25];
        return [$svc, $id];
    }

    public function test_a_host_that_qualified_for_relink_and_gained_links_has_its_rows_detail_read(): void
    {
        // Nothing says the host holds phones on its detail pages; it qualified for relinking
        // (all its rows lack the phone and a link). Its rows that gain their links from the saved
        // page are read on their detail pages, first thing.
        [$svc, $id] = $this->readyWithSavedLinksForPageOne();
        $this->reader->calls = [];

        $svc->searchLoop()->findMore($id);

        $this->assertSame(self::p(1, 2, 3), array_slice($this->urls(), 0, 3), 'the backlog is the first step');
        $this->assertContains('phone', $svc->frontier($id)['hosts']['dir.test']['held']);
        foreach (['Entry 1', 'Entry 2', 'Entry 3'] as $name) {
            $this->assertSame('detail', self::byName($svc, $id)[$name]->fieldSources['phone'][0]['via']);
        }
    }

    public function test_the_estimate_counts_the_links_saved_pages_give_before_the_reads(): void
    {
        [$svc, $id] = $this->readyWithSavedLinksForPageOne();

        $estimate = $svc->estimates()->detailBacklog($svc->getDataset($id), true);
        $this->assertSame(['pages' => 4, 'details' => 9], $svc->estimates()->relinkEstimate($svc->getDataset($id)),
            'the other nine rows wait for the listing pages read again; the three linked ones are the backlog');
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame(3, $estimate, 'the free links count, as the pass gets them');
        $this->assertSame(self::p(1, 2, 3), array_slice($this->urls(), 0, $estimate));
    }

    public function test_detail_reads_on_a_host_stop_at_its_cap_for_the_pass(): void
    {
        [$svc, $id] = $this->ready();
        $this->detail = [5, 0.8, 25, 4];
        $this->fillShare = 0.0;   // the gap fill's own reads are its share's

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(1, 2, 3, 4), $this->detailReads(), 'detail.max_per_host_pass');
    }

    public function test_a_field_the_detail_pages_seldom_give_is_dropped(): void
    {
        // One fill in 11 reads (under a tenth) drops the field; one in 6 doesn't.
        $f = new Frontier('s1');
        $this->assertSame([], $f->noteDetailYield('dir.test', ['phone' => [6, 1]], 5));
        $this->assertSame(['phone'], $f->noteDetailYield('dir.test', ['phone' => [5, 0]], 5));
        $g = new Frontier('s1');
        $this->assertSame([], $g->noteDetailYield('dir.test', ['phone' => [10, 1]], 5));
    }

    public function test_stored_rows_teach_which_fields_a_host_holds_on_its_detail_pages(): void
    {
        // The first search read no detail pages; its 12 stored rows all link their own page and
        // lack a phone. Nothing is known about the host, and its listings add nothing new: the
        // next search learns from the stored rows, counts the reads in its estimate, and reads
        // them first.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame([], $svc->hostKnowledge()->detailKeys('dir.test'));
        $this->detail = [5, 0.8, 25];

        $estimate = $svc->estimates()->detailBacklog($svc->getDataset($id), true);
        $this->assertSame([], $svc->hostKnowledge()->detailKeys('dir.test'), 'an estimate only looks');
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame(12, $estimate);
        $this->assertSame(self::p(...range(1, 12)), array_slice($this->urls(), 0, 12), 'the backlog is the first step');
        $this->assertSame(['phone'], $svc->frontier($id)['hosts']['dir.test']['held']);
        $this->assertSame(['phone'], $svc->hostKnowledge()->detailKeys('dir.test'), 'counted like a listing\'s learning');

        // Fewer than learn_after rows, or rows that don't link their own pages, teach nothing.
        $f = new Frontier('s');
        $phase = new \App\Lib\Harvester\Enrich\DetailPhase($svc->getDataset($id)->schema, $f, null, 13, 0.8);
        $this->assertSame([], $phase->learnFromStored($svc->rows($id)));
    }

    public function test_a_host_whose_detail_pages_gave_nothing_yet_is_probed_on_learn_after_pages_first(): void
    {
        // One listing page of 20 entries, each with a detail page, on a host known to hold its
        // phones there. Its detail pages give none: the probe stops at learn_after = 5 pages, not
        // at the step's 25.
        [$svc, $id] = $this->ready();
        $this->perPage = 20;
        $this->lastPage = 1;
        $this->fillShare = 0.0;
        $this->noPhone = self::p(...range(1, 20));
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(1, 2, 3, 4, 5), $this->detailReads());
        $this->assertSame(['phone'], $svc->frontier($id)['hosts']['dir.test']['dropped']);
    }

    public function test_once_the_probe_yields_the_step_reads_its_full_share(): void
    {
        // The same host, whose detail pages do give phones: after the 5-page probe the step goes
        // on to its share in the same step, in row order.
        [$svc, $id] = $this->ready();
        $this->perPage = 20;
        $this->lastPage = 1;
        $this->fillShare = 0.0;
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(self::p(...range(1, 20)), $this->detailReads());
        $events = array_map(static fn($e) => $e->message, $svc->runEvents($svc->runs($id)[0]->id));
        $this->assertContains('read 20 detail pages on dir.test: 20 fields filled', $events, 'one step, one event');
    }

    public function test_a_detail_page_the_gap_fill_read_for_a_field_is_not_read_again_by_the_detail_phase(): void
    {
        // A first search with no detail reads: the gap fill reads each row's detail page for its
        // phone (none there). Later the host is known to hold phones on its detail pages: Find
        // more reads none of those pages again.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->perPage = 5;
        $this->lastPage = 1;
        $this->noPhone = self::p(1, 2, 3, 4, 5);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame(self::p(1, 2, 3, 4, 5), $this->detailReads(), 'the gap fill read them');
        foreach (self::byName($svc, $id) as $r) {
            $this->assertSame(AttemptRecord::READ, AttemptRecord::state($r, 'phone', AttemptRecord::DETAIL), 'recorded as a detail read too');
        }

        $this->detail = [5, 0.8, 25];
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame([], $this->detailReads());
    }

    public function test_stored_rows_whose_detail_pages_the_gap_fill_read_teach_nothing(): void
    {
        // Rows saved by an earlier build: the gap fill read their detail pages for the phone, and
        // recorded only a fill read. They link their own pages and lack the phone, which alone
        // would make the host hold it; the fill read says those pages were read for it.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->perPage = 6;
        $this->lastPage = 1;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        foreach ($svc->rows($id) as $r) {
            $svc->updateRow($id, $r->id, static fn($row) => $row->with(['notes' => ['fill_tried' => ['phone' => 'earlier-search']] + $row->notes]));
        }

        $this->detail = [5, 0.8, 25];
        $this->reader->calls = [];
        $svc->searchLoop()->findMore($id);

        $this->assertSame([], $this->detailReads());
        $this->assertNotContains('phone', $svc->frontier($id)['hosts']['dir.test']['detail_fields'] ?? []);
        $this->assertSame(0, $svc->estimates()->detailBacklog($svc->getDataset($id), true));
    }

    public function test_find_more_asks_for_what_fits_in_a_pass_and_says_what_finishing_takes(): void
    {
        // A first pass of 4 listing pages at 300 credits each. Find more's work is those 4 pages
        // and the 12 rows' detail pages: 16 pages, 4800 credits. A pass may spend 3000 (the
        // dataset's credit cap), so this pass is 10 pages; finishing takes 2 passes and more than
        // the search's 3000 credits.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->pageCredits = 300;
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 100000])]);
        $svc->searchLoop()->begin($id, ['max_passes' => 1, 'ask_credits' => 100000, 'max_credits' => 100000]);
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 3000])]);
        $this->detail = [5, 0.8, 25];

        $est = $svc->passEstimate($id, true);
        $this->assertSame([3000.0, 10], [$est['credits'], $est['pages']], 'this pass: what fits in its credit cap');
        $this->assertSame([4800.0, 16, 2, false], [$est['to_finish']['credits'], $est['to_finish']['pages'], $est['to_finish']['passes'], $est['to_finish']['within_limits']]);

        $state = $svc->searchLoop()->findMore($id);
        $this->assertSame('waiting', $state->status);
        $this->assertSame(3000.0, $state->pending['est_credits'], 'the approval is for this pass');
        $this->assertSame(4800.0, $state->pending['to_finish']['credits']);
    }

    public function test_detail_pages_saved_for_the_current_search_cost_nothing_in_its_estimate(): void
    {
        // The current search's backlog: 12 rows' detail pages, 8 of them saved this search. Its
        // estimate fetches the other 4; a new search reads them all fresh.
        [$svc, $id] = $this->ready();
        $this->detail = null;
        $this->fillShare = 0.0;
        $this->pageCredits = 10;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $svc->hostKnowledge()->noteDetailFields('dir.test', ['phone']);
        $ds = $svc->getDataset($id);
        $cache = $svc->pageCache($ds);
        foreach (range(1, 8) as $n) {
            $cache->put("https://dir.test/p/{$n}", 'markdown', "# Entry {$n}", 10, 'markdown');
        }

        $this->assertSame(['pages' => 12, 'fresh' => 4], $svc->estimates()->detailPages($ds));
        $this->assertSame(['pages' => 12, 'fresh' => 12], $svc->estimates()->detailPages($ds, true), 'a new search reads fresh');
    }
}
