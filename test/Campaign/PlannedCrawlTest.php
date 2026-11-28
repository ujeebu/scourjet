<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, CrawlTool, PassEvents, PassTally};
use App\Lib\Harvester\{CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Frontier\{Cursor, Frontier, FrontierStore};
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlJobStore, UjeebuCrawlClient};
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Provider\Crawl\ScriptedCrawlTransport;
use App\Test\Support\{FakePageReader, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * A crawl the plan asks for (the parked planner_crawl; Engine\Plan\CrawlSite): the pass starts it through the crawl tool at
 * its start, without waiting for the host to prove productive, within the tool's caps and the pass's credits; its pages are
 * read once by the existing reader (a holds_detail crawl's pages as rows' own pages), its rows the crawl tool's. A quote that
 * does not fit, a host that refused a crawl, an account without crawl access each end it with a notice; an earlier pass's
 * job is read on, never started again. The crawl answers are scripted in the shapes the live smoke recorded.
 */
final class PlannedCrawlTest extends TestCase
{
    private const START = 'https://members.example.test/directory';
    private string $dir = '';
    private CostMeter $meter;
    private PageCache $cache;
    private HostKnowledge $hosts;
    private Frontier $frontier;
    private PassTally $tally;
    private CampaignScheduler $scheduler;
    /** @var list<string> */
    private array $notices = [];
    private PassEvents $events;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_plannedcrawl_');
        $this->meter = new CostMeter();
        $this->cache = new PageCache($this->dir . '/cache');
        $this->hosts = new HostKnowledge();
        $this->frontier = new Frontier('s');
        $this->tally = new PassTally([new \App\Lib\Harvester\Field('name', 'string')]);
        $this->scheduler = CampaignScheduler::forBudget(['max_credits' => 400, 'target_rows' => 200, 'max_iterations' => 10], $this->meter, $this->tally, null, null, null, null);
        $this->notices = [];
        $this->events = new PassEvents($this->meter, $this->tally, $this->scheduler, 200, function (array $a): void {
            if (($a['type'] ?? '') === 'notice') { $this->notices[] = (string) ($a['activity'] ?? $a['message'] ?? ''); }
        }, null);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_plannedcrawl_');
    }

    /** @param list<array<string, mixed>> $planned */
    private function tool(ScriptedCrawlTransport $http, array $planned, ?CrawlJobStore $store = null, string $pass = 'pass1'): CrawlTool
    {
        $client = new UjeebuCrawlClient($http, 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
        $tool = new CrawlTool($client, $store ?? new CrawlJobStore($this->dir . '/jobs'), $this->cache, $this->meter, [], [], $this->hosts, 'company', 'search', 'ds1', $pass,
            ['members'], ['max_credits' => 400, 'target_rows' => 200], ['poll_seconds' => 0], [], 10, 'ujeebu-prod', 1.0,
            static fn(): int => 1_795_000_000, static function (int $s): void {});
        $tool->usePlanned($planned);
        return $tool;
    }

    private static function planned(string $role = 'holds_detail', array $over = []): array
    {
        return $over + ['url' => self::START, 'include' => ['/directory/**'], 'role' => $role, 'pages' => 30, 'why' => 'each member has its own page'];
    }

    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($body, JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
    }

    private static function quote(float $perPage = 10, int $pages = 30): HttpResponse
    {
        return self::json(200, ['estimate' => true, 'mode' => 'crawl', 'format' => 'markdown', 'js' => true, 'credits_per_page' => $perPage, 'max_pages' => $pages, 'max_depth' => 20,
            'max_credits' => 200, 'credits_ceiling' => $pages * $perPage, 'note' => 'estimate']);
    }

    private static function page(int $seq, string $url, string $markdown): array
    {
        return ['seq' => $seq, 'url' => $url, 'state' => 'done', 'depth' => $seq === 1 ? 0 : 1, 'credits' => 10, 'http_status' => 200, 'markdown' => $markdown, 'links' => []];
    }

    public function test_a_planned_crawl_starts_at_the_pass_start_with_no_productive_host_within_the_tool_s_caps_and_the_pass_s_credits(): void
    {
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_1', 'status' => 'pending']));
        $tool = $this->tool($http, [self::planned('lists_rows', ['include' => ['/directory?page=*']])]);

        $roots = $tool->startPlanned($this->frontier, $this->scheduler, $this->events);

        $this->assertCount(1, $roots, 'no row from the host yet, and no earlier search confirmed it: the plan chose it');
        $this->assertSame(['POST /crawl/quote', 'POST /crawl'], $http->calls(), 'quoted (free), then started');
        $body = json_decode($http->sent[1]['body'], true);
        $this->assertSame([self::START], $body['urls']);
        $this->assertSame(['include' => ['/directory?page=*'], 'max_depth' => 20, 'max_pages' => 30], $body['scope'],
            'the plan\'s pattern; the tool\'s 30 pages; as many links deep as they may be (a later pass finds the same job)');
        $this->assertSame(['filter' => 'raw'], $body['markdown'], 'read in full, as a page read reads it for its rows\' contact details');
        $this->assertSame(200, $body['max_credits'], 'its share: half of the pass\'s 400 credits, under the tool\'s 300, and the quote\'s ceiling (300)');
        $this->assertSame('lists_rows', $roots[0]->params['crawl_planned']);
        $this->assertTrue(CrawlTool::isPlanned($roots[0]));
        $this->assertSame('crawl', \App\Lib\Harvester\Campaign\ToolLedger::rootTool($roots[0]));
        $this->assertSame(['Crawling members.example.test (up to 30 pages, 200 credits at most): the plan asked for it: its pages /directory?page=* hold the rows (each member has its own page)'],
            $this->notices);
        $this->assertSame(['tool' => 'crawl', 'host' => 'members.example.test', 'action' => 'start', 'planned' => true],
            array_intersect_key($tool->trace()['decisions'][0], ['tool' => 1, 'host' => 1, 'action' => 1, 'planned' => 1]));
        $this->assertSame(0, $this->meter->total(), 'nothing billed yet');
        $this->assertSame([], $tool->startPlanned($this->frontier, $this->scheduler, $this->events), 'once a pass');
    }

    public function test_a_quote_that_does_not_fit_a_refusing_host_or_no_crawl_access_ends_it_with_a_notice(): void
    {
        // What the pass has left gives the crawl less than a page: not even quoted.
        $this->meter->record('ujeebu', 'serp', 385, 0.0);
        $http = new ScriptedCrawlTransport();
        $this->assertSame([], $this->tool($http, [self::planned()])->startPlanned($this->frontier, $this->scheduler, $this->events));
        $this->assertSame([], $http->calls());
        $this->assertSame(['Not crawling members.example.test as planned: it does not fit: 7 credits are its share of the 15 the pass has left'], $this->notices);

        // The quote's page costs more than the crawl's share.
        $this->tearDown();
        $this->setUp();
        $this->meter->record('ujeebu', 'serp', 370, 0.0);
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', self::quote(20));
        $this->assertSame([], $this->tool($http, [self::planned()])->startPlanned($this->frontier, $this->scheduler, $this->events));
        $this->assertSame(['POST /crawl/quote'], $http->calls(), 'quoted, never started');
        $this->assertSame(['Not crawling members.example.test as planned: it does not fit: 15 credits are its share of the 30 the pass has left, a page costs 20'], $this->notices);

        // A host that refused a crawl within refused_days: out of reach, nothing asked.
        $this->tearDown();
        $this->setUp();
        $this->hosts->noteCrawl('members.example.test', 'refused', 'crawl', 0, ['robots' => 3], 1_795_000_000 - 2 * 86400);
        $http = new ScriptedCrawlTransport();
        $this->assertSame([], $this->tool($http, [self::planned()])->startPlanned($this->frontier, $this->scheduler, $this->events));
        $this->assertSame([], $http->calls());
        $this->assertSame(['Not crawling members.example.test as planned: it refused a crawl 2 days ago (blocked or robots): out of reach, not empty'], $this->notices);

        // An account without crawl access.
        $this->tearDown();
        $this->setUp();
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', 'note/no_access_403');
        $this->assertSame([], $this->tool($http, [self::planned(), self::planned('lists_rows', ['url' => 'https://other.example.test/list', 'include' => ['/list/*']])])
            ->startPlanned($this->frontier, $this->scheduler, $this->events));
        $this->assertSame(['POST /crawl/quote'], $http->calls(), 'no crawl call again in the pass');
        $this->assertSame(["Crawl jobs are not available for this account: members.example.test is read with the plan's own tools only"], $this->notices);
    }

    public function test_a_holds_detail_crawl_s_pages_are_rows_own_pages_its_start_page_its_way_in_saved_where_the_reader_finds_them(): void
    {
        $member = static fn(string $slug): string => 'https://members.example.test/directory/' . $slug;
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_2', 'status' => 'pending']))
            ->on('GET', '/crawl/c_2/pages?after=0', self::json(200, ['job_id' => 'c_2', 'status' => 'completed', 'finished' => true,
                'pages' => [self::page(1, self::START . '/', "# Members\n- Acme\n- Globex"), self::page(2, $member('acme'), "# Acme\nwww.acme.test"),
                    self::page(3, $member('globex'), "# Globex\nwww.globex.test")], 'next_after' => 3, 'has_more' => false]))
            ->on('GET', '/crawl/c_2', self::json(200, ['job_id' => 'c_2', 'status' => 'completed', 'finished' => true, 'credits_used' => 30]));
        $tool = $this->tool($http, [self::planned()]);
        [$root] = $tool->startPlanned($this->frontier, $this->scheduler, $this->events);
        $this->frontier->add($root);

        $pages = $tool->step($root, $this->frontier, $this->events, static fn(): bool => true, static fn(): bool => false);

        $this->assertSame([[Cursor::SEED_URL, $member('acme'), true], [Cursor::SEED_URL, $member('globex'), true]],
            array_map(static fn(Cursor $c): array => [$c->kind, $c->value, !empty($c->params['follow'])], $pages), 'each page past its start page is one row\'s own, read as a record');
        foreach ($pages as $c) {
            $this->assertSame('crawl', $c->params['crawl']);
            $this->assertSame($root->id(), $c->parent);
            $this->assertNotNull($this->cache->get($c->value, 'markdown-full'), 'saved where a page read looks first: read once, never paid twice');
        }
        $this->assertNotNull($this->cache->get(self::START . '/', 'markdown-full'), 'its start page (its way in, its trailing slash aside) is saved, not read');
        $this->assertSame(30, $this->meter->total());
        $this->assertSame(Cursor::EXHAUSTED, $root->state);
        $this->assertSame('holds_detail', $tool->trace()['jobs'][0]['planned']);
    }

    public function test_an_earlier_pass_s_planned_crawl_is_read_on_never_started_again_and_one_the_plan_dropped_is_closed(): void
    {
        $store = new CrawlJobStore($this->dir . '/jobs');
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_3', 'status' => 'pending']));
        [$root] = $this->tool($http, [self::planned()], $store)->startPlanned($this->frontier, $this->scheduler, $this->events);
        $this->frontier->add($root);

        // The next pass, whatever its budget: the same job's root cursor is in the frontier; nothing is asked.
        $next = new ScriptedCrawlTransport();
        $this->assertSame([], $this->tool($next, [self::planned('holds_detail', ['pages' => 12])], $store, 'pass2')->startPlanned($this->frontier, $this->scheduler, $this->events));
        $this->assertSame([], $next->calls());
        $this->assertTrue($root->isOpen(), 'its root cursor reads on from the job\'s record');

        // The person took it out of the plan: its job is no longer read.
        $this->tool($next, [], $store, 'pass3')->startPlanned($this->frontier, $this->scheduler, $this->events);
        $this->assertSame(Cursor::EXHAUSTED, $root->state);
        $this->assertSame([], $next->calls());
    }

    public function test_with_no_crawl_planned_nothing_is_asked_or_said(): void
    {
        $http = new ScriptedCrawlTransport();
        $this->assertSame([], $this->tool($http, [])->startPlanned($this->frontier, $this->scheduler, $this->events));
        $this->assertSame([[], [], []], [$http->calls(), $this->notices, $this->tool($http, [])->trace()['decisions']]);
    }

    public function test_a_busy_account_starts_the_planned_crawl_after_a_later_step(): void
    {
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', 'note/busy_429')
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_5', 'status' => 'pending']));
        $tool = $this->tool($http, [self::planned()]);
        $this->assertSame([], $tool->startPlanned($this->frontier, $this->scheduler, $this->events), 'the account runs its two jobs');
        $this->assertSame('wait', $tool->trace()['decisions'][0]['action']);
        $roots = $tool->afterHostStep('elsewhere.example.test', $this->frontier, $this->tally, $this->scheduler, $this->events);
        $this->assertCount(1, $roots, 'tried again after a later step');
        $this->assertTrue(CrawlTool::isPlanned($roots[0]));
    }

    public function test_in_a_pass_the_planned_crawl_starts_before_any_row_and_its_pages_rows_are_the_crawl_s(): void
    {
        $member = static fn(string $slug): string => 'https://members.example.test/directory/' . $slug;
        $reads = [];
        $meter = $this->meter;
        $cache = $this->cache;
        $reader = new FakePageReader(static function (string $url) use (&$reads, $cache, $meter): array {
            $reads[] = $url;
            if ($cache->get($url, 'markdown-full') === null) { $meter->record('ujeebu', 'markdown', 10, 0.0); }   // a crawled page is read from its saved copy
            return $url === self::START . '/' ? FakePageReader::page([['name' => 'Acme'], ['name' => 'Globex']], 'markdown-llm', 'listing')
                : FakePageReader::page([['name' => ucfirst(basename($url)), 'website' => 'www.' . basename($url) . '.test']], 'markdown-llm', 'detail');
        });
        $schema = [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'website', 'type' => 'url']];
        $config = JobConfig::fromArray(['objective' => 'Find member companies', 'schema' => $schema, 'dedup_key' => ['name'],
            'budget' => ['max_credits' => 400, 'max_iterations' => 3, 'target_rows' => 0]]);
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $pager = new class implements \App\Lib\Harvester\Paginate\Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $sink = new InMemoryRowSink();
        $orch = new \App\Lib\Harvester\CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new \App\Lib\Harvester\Evaluator\CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
            $sink, new \App\Lib\Harvester\Store\ArrayRunRecorder(), $meter, $config);
        $orch->useFrontierStore(FrontierStore::inMemory('s'));
        $ledger = new \App\Lib\Harvester\Campaign\ToolLedger(null, 'company');
        $orch->useToolLedger($ledger);
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_6', 'status' => 'pending']))
            ->on('GET', '/crawl/c_6/pages?after=0', self::json(200, ['job_id' => 'c_6', 'status' => 'completed', 'finished' => true,
                'pages' => [self::page(1, self::START . '/', "# Members\n- Acme\n- Globex"), self::page(2, $member('acme'), "# Acme"), self::page(3, $member('globex'), "# Globex")],
                'next_after' => 3, 'has_more' => false]))
            ->on('GET', '/crawl/c_6', self::json(200, ['job_id' => 'c_6', 'status' => 'completed', 'finished' => true, 'credits_used' => 30]));
        $orch->useCrawl($this->tool($http, [self::planned()]));

        // The plan's own sources: one web search that finds nothing; the crawl alone reads the members' pages.
        $orch->run(\App\Lib\Harvester\Plan::fromArray(['seed_queries' => ['member companies directory']]), 'ds1');

        $this->assertSame(['POST /crawl/quote', 'POST /crawl'], array_slice($http->calls(), 0, 2), 'started at the pass\'s start');
        $this->assertSame([$member('acme'), $member('globex')], $reads, 'each member\'s page read once, from its saved copy; the start page was the way in');
        $this->assertSame(30, $meter->total(), 'the crawl\'s three pages, each paid once');
        $this->assertSame(['record', 'record'], array_column($reader->calls, 'mode'), 'read as rows\' own pages');
        $this->assertSame(2, $ledger->totals('crawl')['entities'], 'its rows are the crawl\'s');
        $this->assertSame(['Acme', 'Globex'], array_values(array_unique(array_map(static fn($r): string => (string) $r->data['name'], array_values($sink->rows)))));
    }
}
