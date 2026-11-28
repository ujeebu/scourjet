<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, CampaignStepper, CrawlTool, DetailReads, PagePipeline, PassEvents, PassTally, ToolLedger};
use App\Lib\Harvester\{CostMeter, Discoverer, JobConfig, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Frontier\{Cursor, Frontier, FrontierStore};
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\{HostKnowledge, ToolOutcomes};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlJobRecord, CrawlJobStore, CrawlRequest, UjeebuCrawlClient};
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Eval\CrawlCases\CrawlCases;
use App\Test\Provider\Crawl\ScriptedCrawlTransport;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The crawl tool in a pass (parked crawl_tool): when the data makes a host's pages a crawl job's
 * (a listing whose walk ended with pages of it unread; a productive host's detail pages and its
 * sitemap), what it sends, how its pages reach the existing reading path, what it meters, and what
 * a refused host leaves in the host knowledge. The crawl answers are scripted from the shapes the
 * live smoke recorded (test/fixtures/crawl/live): no kind of row, host or language is named by any rule.
 */
final class CrawlToolTest extends TestCase
{
    private const LISTING = 'https://dir.example.test/firms/lyon';
    private string $dir = '';
    private CostMeter $meter;
    private PageCache $cache;
    private HostKnowledge $hosts;
    private Frontier $frontier;
    private PassTally $tally;
    private CampaignScheduler $scheduler;
    /** @var list<array<string,mixed>> */
    private array $events = [];
    private PassEvents $passEvents;
    private CrawlJobStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_crawltool_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($this->dir, 0777, true);
        $this->meter = new CostMeter();
        $this->cache = new PageCache($this->dir . '/cache');
        $this->hosts = new HostKnowledge();
        $this->store = new CrawlJobStore($this->dir . '/jobs');
        $this->frontier = new Frontier('s');
        $this->tally = new PassTally([new \App\Lib\Harvester\Field('name', 'string')]);
        $this->scheduler = CampaignScheduler::forBudget(['max_credits' => 400, 'target_rows' => 20, 'max_iterations' => 10], $this->meter, $this->tally, null, null, null, null);
        $this->passEvents = new PassEvents($this->meter, $this->tally, $this->scheduler, 20, function (array $a): void { $this->events[] = $a; }, null);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && str_starts_with($this->dir, sys_get_temp_dir() . '/sj_crawltool_')) { exec('rm -rf ' . escapeshellarg($this->dir)); }
    }

    /** @param array<string, array<string, array<string, mixed>>> $outcomes */
    private function tool(ScriptedCrawlTransport $http, array $outcomes = [], array $productive = [], array $settings = [], ?array $budget = null, bool $routerMode = false): CrawlTool
    {
        $client = new UjeebuCrawlClient($http, 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
        return new CrawlTool($client, $this->store, $this->cache, $this->meter, $outcomes, $productive, $this->hosts, 'firm', 'search', 'ds1', 'pass1',
            ['lyon', 'accounting'], $budget ?? ['max_credits' => 400, 'target_rows' => 20], $settings + ['poll_seconds' => 0], [], 10, 'ujeebu-prod', 1.0,
            static fn(): int => 1_795_000_000, static function (int $s): void {}, $routerMode);
    }

    /** A listing the plan's walk read (one page, 8 rows) and closed with no next page; its saved copy links its pages 2 and 3. */
    private function endedWalk(int $rows = 8): Cursor
    {
        $c = new Cursor(Cursor::LISTING, self::LISTING, 'dir.example.test', ['query' => 'firms in lyon'], Cursor::FROM_PLAN, null);
        $c->pagesRead = 1;
        $c->newEntities = $rows;
        $c->close(Cursor::EXHAUSTED);
        $this->frontier->add($c);
        $this->cache->put(self::LISTING, 'markdown-full', "# Firms in Lyon\n- [Firm A](/firm/firm-a-lyon)\n- [2](" . self::LISTING . "?page=2)\n- [3](" . self::LISTING . "?page=3)\n- [Paris](https://dir.example.test/firms/paris)", 10, 'markdown');
        for ($i = 0; $i < $rows; $i++) { $this->tally->inserted(new Row(['name' => "Firm $i"], ['url' => self::LISTING])); }
        return $c;
    }

    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($body, JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
    }

    /** The quote of a request for 3 pages (what the pass below asks), as the API gives it. */
    private static function quote(float $perPage = 10): HttpResponse
    {
        return self::json(200, ['estimate' => true, 'mode' => 'crawl', 'format' => 'markdown', 'js' => true, 'credits_per_page' => $perPage, 'max_pages' => 3, 'max_depth' => 2,
            'max_credits' => 200, 'credits_ceiling' => 3 * $perPage, 'note' => 'estimate']);
    }

    private static function page(int $seq, string $url, string $state = 'done', array $extra = []): array
    {
        return ['seq' => $seq, 'url' => $url, 'state' => $state, 'depth' => 0] + ($state === 'done' ? ['credits' => 10, 'http_status' => 200, 'markdown' => "# Firms\n- Firm $seq-a, Lyon\n- Firm $seq-b, Lyon", 'links' => [self::LISTING]] : []) + $extra;
    }

    public function test_a_listing_whose_walk_ended_with_pages_unread_is_crawled_from_them_read_in_full_and_capped_by_the_pass(): void
    {
        $this->endedWalk();
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_1', 'status' => 'pending']));
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $roots = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);

        $this->assertCount(1, $roots);
        $this->assertSame(['POST /crawl/quote', 'POST /crawl'], $http->calls(), 'quoted (free: its answer shows the account\'s access), then started');
        $body = json_decode($http->sent[1]['body'], true);
        $this->assertSame([self::LISTING . '?page=2', self::LISTING . '?page=3'], $body['urls'], 'from the listing\'s own unread pages, never another listing (paris)');
        $this->assertSame(['/firms/lyon?page=*'], $body['scope']['include'], 'the listing\'s pages by the number of their query: never page 1 again, nor the listing sorted');
        $this->assertSame(2, $body['scope']['max_depth'], 'within the listing\'s own pages, as many links deep as its pages (3), at least the catalog\'s 2');
        $this->assertSame(['filter' => 'raw'], $body['markdown'], 'a listing is read for its entries\' contact details: in full');
        $this->assertSame(3, $body['scope']['max_pages'], 'the rows still wanted (12) over the 8 rows a page measured (2 pages), and one more');
        $this->assertSame(30, $body['max_credits'], 'the quote\'s ceiling, within its share (half) of the pass\'s 400 credits');
        $this->assertArrayHasKey('Idempotency-Key', $http->sent[1]['headers']);
        $this->assertSame('crawl', ToolLedger::rootTool($roots[0]), 'its steps and pages are the crawl tool\'s');
        $this->assertSame(0, $this->meter->total(), 'nothing billed yet: the quote and the start are free');
        $this->assertNotNull($this->store->find('ds1', CrawlRequest::fromArray($body), 1_795_000_000), 'the job outlives its pass');
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents), 'one job a host a pass');
    }

    /** @return array<string,mixed> the body of the crawl job a pass started on a host the saved pages remember as needing the stronger proxy */
    private function startedBody(bool $routerMode): array
    {
        $this->tearDown();
        $this->setUp();
        $this->endedWalk();
        $this->cache->rememberHost('dir.example.test', ['proxy']);
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_1', 'status' => 'pending']));
        $tool = $this->tool($http, routerMode: $routerMode);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $this->assertCount(1, $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        return json_decode($http->sent[1]['body'], true);
    }

    public function test_router_mode_sends_no_automatic_proxy_type_on_a_crawl_job_and_off_mode_still_does(): void
    {
        $off = $this->startedBody(false);
        $this->assertSame('advanced', $off['page']['proxy_type'] ?? null, 'off: a host the saved pages remember as stepped up crawls with the stronger proxy');
        $on = $this->startedBody(true);
        $this->assertArrayNotHasKey('proxy_type', (array) ($on['page'] ?? []), 'router mode: the router picks the route, no automatic proxy_type');
    }

    public function test_no_crawl_without_the_data_a_productive_host_an_ended_walk_and_a_quote_no_dearer_than_its_own_reads(): void
    {
        // The walk still has pages to read: the plan's own paging goes on, no crawl.
        $c = $this->endedWalk();
        $c->state = Cursor::OPEN;
        $http = new ScriptedCrawlTransport();
        $this->assertSame([], $this->tool($http)->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame([], $http->calls());

        // Too few of its rows count: not a productive host.
        $this->setUp();
        $this->endedWalk(2);
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame([], $http->calls());

        // Its own listing reads cost less a page than a crawled page (saved copies): the crawl is no cheaper a row.
        $this->setUp();
        $this->endedWalk();
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', self::quote(10));
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 5.0, 1);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame(['POST /crawl/quote'], $http->calls(), 'quoted, never started');
        $this->assertSame('skip', $tool->trace()['decisions'][0]['action']);
        $this->assertStringContainsString('more than the 5', $tool->trace()['decisions'][0]['why']);

        // Its share of what the pass has left does not cover one page.
        $this->setUp();
        $this->endedWalk();
        $this->meter->record('ujeebu', 'serp', 385, 0.0);
        $http = new ScriptedCrawlTransport();
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame([], $http->calls(), 'not even quoted');

        // Learned: earlier searches of this kind found its rows mostly wrong.
        $this->setUp();
        $this->endedWalk();
        $http = new ScriptedCrawlTransport();
        $tool = $this->tool($http, ['crawl' => ['firm' => ['calls' => 4, 'rows' => 20, 'kept' => 6, 'cut' => 14, 'credits' => 200]]]);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame([], $http->calls());
        $this->assertStringContainsString('30% of its rows right', $tool->trace()['decisions'][0]['why']);

        // An account without crawl access: noted, and no other job tried this pass.
        $this->setUp();
        $this->endedWalk();
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', new HttpResponse(404, 'Cannot POST /crawl/quote', ['Content-Type' => 'text/html']));
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertTrue($tool->trace()['no_access']);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame(['POST /crawl/quote'], $http->calls(), 'not asked again');
    }

    public function test_crawled_pages_are_saved_where_a_page_read_finds_them_handed_on_once_and_billed_once(): void
    {
        $this->endedWalk();
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_1', 'status' => 'pending']))
            // First step: the job runs, page 2 read, page 3 in progress (the cursor waits on it).
            ->on('GET', '/crawl/c_1/pages?after=0', self::json(200, ['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
                'pages' => [self::page(1, self::LISTING . '?page=2'), self::page(2, self::LISTING . '?page=3', 'in_progress')], 'next_after' => 2, 'has_more' => false]))
            // Second step: page 3 read, a page blocked, the job finished.
            ->on('GET', '/crawl/c_1/pages?after=1', self::json(200, ['job_id' => 'c_1', 'status' => 'completed', 'finished' => true,
                'pages' => [self::page(2, self::LISTING . '?page=3'), self::page(3, self::LISTING . '?page=4', 'failed', ['error_class' => 'blocked', 'http_status' => 403])],
                'next_after' => 3, 'has_more' => false]))
            ->on('GET', '/crawl/c_1', self::json(200, ['job_id' => 'c_1', 'status' => 'completed', 'finished' => true, 'stop_reason' => 'completed',
                'credits_used' => 30, 'completed_at' => '2026-11-17T10:00:00Z', 'errors' => ['blocked' => 1], 'counts' => ['done' => 2, 'failed' => 1]]));
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->frontier->add($root);
        // While it runs, what the job may bill (its 30-credit cap) is held inside the pass's cap: the pass's reads never spend it too.
        $this->assertSame([30, 370], [$this->meter->held(), $this->meter->left()]);

        $first = $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $this->assertSame([20, 370], [$this->meter->held(), $this->meter->left()], 'a page billed is no longer held');
        $this->assertCount(1, $first, 'the page read so far, not the one still in progress');
        $this->assertSame([Cursor::LISTING, self::LISTING . '?page=2', $root->id()], [$first[0]->kind, $first[0]->value, $first[0]->parent]);
        $this->assertSame('crawl', $first[0]->params['crawl']);
        $saved = $this->cache->get(self::LISTING . '?page=2', 'markdown-full');
        $this->assertNotNull($saved, 'saved under the key a listing read looks up first');
        $this->assertSame('crawl', $saved['via']);
        $this->assertStringContainsString('## Links on the page', $saved['body'], 'its links follow its text, as a /markdown read gives them');
        $this->assertNotNull($this->cache->get(self::LISTING . '?page=2', 'markdown-full;js'));
        $this->assertSame(10, $this->meter->total(), 'the page read is billed as it is handed on');
        $this->assertTrue($root->isOpen());

        $second = $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $this->assertSame([self::LISTING . '?page=3'], array_map(static fn(Cursor $c): string => $c->value, $second));
        $this->assertSame(Cursor::EXHAUSTED, $root->state, 'read to its end');
        $this->assertSame(30, $this->meter->total(), 'billed once: each page as handed, the job\'s credits_used at its end');
        $this->assertSame([0, 370], [$this->meter->held(), $this->meter->left()], 'the job is over: nothing held for it');
        $this->assertSame('read', $this->hosts->crawl('dir.example.test', 86400, 1_795_000_000)['verdict']);
        $this->assertSame(['blocked' => 1], $this->hosts->crawl('dir.example.test', 86400, 1_795_000_000)['reasons']);
        $this->assertSame([], $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false) ?: [], 'nothing more');
        $trace = $tool->trace()['jobs'][0];
        $this->assertSame(['crawl', 'dir.example.test', 'c_1', 3, 30.0], [$trace['tool'], $trace['host'], $trace['job'], $trace['pages_handled'], $trace['credits']]);
    }

    public function test_a_real_page_read_serves_a_crawled_copy_without_fetching_it(): void
    {
        // The crawl's copy, saved as the tool saves it; the provider has no /markdown answer: a fetch would fail.
        $url = self::LISTING . '?page=2';
        $this->cache->put($url, 'markdown-full', "- Firm A | Lyon\n- Firm B | Lyon", 10, 'crawl');
        $this->cache->put($url, 'markdown-full;js', "- Firm A | Lyon\n- Firm B | Lyon", 10, 'crawl');
        $http = new \App\Lib\Harvester\Http\ArrayHttpTransport();
        $uj = new \App\Lib\Harvester\Provider\UjeebuProvider($http, $this->meter, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);
        $reader = new \App\Lib\Harvester\Read\UjeebuPageReader($uj, null, new \App\Lib\Harvester\Extract\LlmExtractor((new FakeLlm())->pushExtract(['rows' => [['name' => 'Firm A'], ['name' => 'Firm B']]]), 'm'),
            new \App\Lib\Harvester\Read\RecipeFieldMapper(null, 'm', null));
        $reader->useCache($this->cache);
        $r = $reader->read($url, [['name' => 'name', 'type' => 'string']], 'listing', []);
        $this->assertSame(['Firm A', 'Firm B'], array_column($r['entries'], 'name'));
        $this->assertSame(0, $this->meter->total(), 'read from the saved copy: nothing fetched, nothing paid twice');
    }

    public function test_a_refused_host_is_out_of_reach_not_empty_and_not_crawled_again(): void
    {
        $this->endedWalk();
        $blocked = static fn(int $seq, string $class): array => self::page($seq, self::LISTING . '?page=' . ($seq + 1), $seq === 9 ? 'skipped' : 'failed', ['error_class' => $class]);
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_2', 'status' => 'pending']))
            ->on('GET', '/crawl/c_2/pages?after=0', self::json(200, ['job_id' => 'c_2', 'status' => 'completed', 'finished' => true,
                'pages' => [$blocked(1, 'blocked'), $blocked(2, 'blocked'), $blocked(9, 'robots')], 'next_after' => 9, 'has_more' => false]))
            ->on('GET', '/crawl/c_2', self::json(200, ['job_id' => 'c_2', 'status' => 'completed', 'finished' => true, 'stop_reason' => 'completed', 'credits_used' => 0, 'errors' => ['blocked' => 2, 'robots' => 1]]));
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->frontier->add($root);
        $this->assertSame([], $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false));
        $v = $this->hosts->crawl('dir.example.test', 86400, 1_795_000_000);
        $this->assertSame('refused', $v['verdict']);
        $this->assertSame(0, $v['read']);
        $this->assertSame(0, $this->meter->total(), 'refused and robots-skipped pages are free');
        $this->assertNotEmpty(array_filter($this->events, static fn(array $e): bool => str_contains((string) ($e['activity'] ?? ''), 'not counted as a site without rows')));
        $this->assertSame([], $this->hosts->detailHosts(), 'nothing else noted against the host');

        // The next pass: the host is not crawled again (out of reach for the tool), nothing asked.
        $this->setUp();
        $this->hosts->noteCrawl('dir.example.test', 'refused', 'crawl', 0, ['blocked' => 2], 1_795_000_000 - 86400);
        $this->endedWalk();
        $http = new ScriptedCrawlTransport();
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        $this->assertSame([], $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame([], $http->calls());
        $this->assertStringContainsString('out of reach, not empty', $tool->trace()['decisions'][0]['why']);
    }

    public function test_a_productive_host_s_detail_pages_get_a_free_sitemap_listing_whose_addresses_naming_the_request_are_followed(): void
    {
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Firm $i"], ['url' => 'https://dir.example.test/firm/a-' . $i])); }
        $read = ['https://dir.example.test/firm/cabinet-alpha-lyon', 'https://dir.example.test/firm/cabinet-beta-lyon'];
        foreach ($read as $u) { $this->cache->put($u, 'markdown', 'Cabinet', 10, 'markdown'); }
        $listed = ['https://dir.example.test/firm/cabinet-gamma-lyon', 'https://dir.example.test/firm/cabinet-delta-paris', 'https://dir.example.test/firm/cabinet-alpha-lyon',
            'https://dir.example.test/firm/cabinet-epsilon-lyon'];
        $http = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_s', 'status' => 'pending']))
            ->on('GET', '/crawl/c_s/pages?after=0', self::json(200, ['job_id' => 'c_s', 'status' => 'completed', 'finished' => true,
                'pages' => array_map(static fn(int $i, string $u): array => ['seq' => $i + 1, 'url' => $u, 'state' => 'listed'], array_keys($listed), $listed), 'next_after' => 4, 'has_more' => false]))
            ->on('GET', '/crawl/c_s', self::json(200, ['job_id' => 'c_s', 'status' => 'completed', 'finished' => true, 'mode' => 'sitemap', 'credits_used' => 0, 'errors' => (object) []]));
        $tool = $this->tool($http);
        $tool->sawDetail('dir.example.test', [...$read, 'https://other.example.test/x']);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $body = json_decode($http->sent[1]['body'], true);
        $this->assertSame(['urls' => ['https://dir.example.test/'], 'scope' => ['include' => ['/firm/*'], 'max_depth' => 0, 'max_pages' => 2000], 'mode' => 'sitemap'], $body,
            'within the layout of the detail pages read, no page call, no credit cap needed');
        $this->assertSame('crawl:sitemap', ToolLedger::rootTool($root));
        $this->frontier->add($root);
        $out = $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $this->assertSame(['https://dir.example.test/firm/cabinet-gamma-lyon', 'https://dir.example.test/firm/cabinet-epsilon-lyon'], array_map(static fn(Cursor $c): string => $c->value, $out),
            'the addresses not read yet that name the request\'s words, in the listing\'s order; not the other place');
        $this->assertTrue($out[0]->params['follow'], 'each read as an entity\'s own page, as a followed link is');
        $this->assertSame('crawl:sitemap', $out[0]->params['crawl']);
        $this->assertSame(0, $this->meter->total(), 'a sitemap listing is free');
        $this->assertSame('listed', $this->hosts->crawl('dir.example.test', 86400, 1_795_000_000)['verdict']);
    }

    /**
     * The gap fill reads the rows' own pages after each round, outside any step (the PHP jobs passes of the live
     * evaluation: linkedin.com's job pages): a host whose detail pages the fill showed is weighed after the fill round,
     * as a step on it would have been; a host a step already weighed with those pages is not weighed again.
     */
    public function test_a_host_whose_detail_pages_the_fill_read_is_weighed_after_the_fill_round(): void
    {
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Firm $i"], ['url' => 'https://dir.example.test/firm/a-' . $i])); }
        $read = ['https://dir.example.test/firm/cabinet-alpha-lyon', 'https://dir.example.test/firm/cabinet-beta-lyon'];
        foreach ($read as $u) { $this->cache->put($u, 'markdown', 'Cabinet', 10, 'markdown'); }
        $http = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_f', 'status' => 'pending']));
        $tool = $this->tool($http);
        $this->assertSame([], $tool->afterFill($this->frontier, $this->tally, $this->scheduler, $this->passEvents), 'no detail page read: nothing to weigh');
        // What the fill's reads tell (GapFiller::onDetailPage, wired by the orchestrator): one page at a time.
        foreach ($read as $u) { $tool->sawDetail(\App\Lib\Harvester\Frontier\Cursor::hostOf($u), [$u]); }
        [$root] = $tool->afterFill($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->assertSame('crawl:sitemap', ToolLedger::rootTool($root));
        $this->assertSame(['urls' => ['https://dir.example.test/'], 'scope' => ['include' => ['/firm/*'], 'max_depth' => 0, 'max_pages' => 2000], 'mode' => 'sitemap'],
            json_decode($http->sent[1]['body'], true), 'within the layout of the pages the fill read');
        $this->assertSame([], $tool->afterFill($this->frontier, $this->tally, $this->scheduler, $this->passEvents), 'weighed once');

        // A host a step weighed (afterHostStep) with those pages is not weighed again after the fill.
        $other = $this->tool(new ScriptedCrawlTransport());
        $other->sawDetail('dir.example.test', $read);
        $this->assertSame([], $other->afterHostStep('www.unproductive.test', $this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $stepped = $this->tool($http2 = (new ScriptedCrawlTransport())->on('GET', '/crawl', self::json(200, ['jobs' => []]))->on('POST', '/crawl', self::json(202, ['job_id' => 'c_g', 'status' => 'pending'])));
        $stepped->sawDetail('dir.example.test', $read);
        $this->assertCount(1, $stepped->afterHostStep('dir.example.test', $this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $sent = count($http2->sent);
        $this->assertSame([], $stepped->afterFill($this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertCount($sent, $http2->sent, 'no second call for the same pages');
    }

    /**
     * The same through a pass of the real orchestrator: the plan's step reads a listing (no detail phase), the gap fill
     * after the round reads the stored rows' own pages on the host earlier searches confirmed; the sitemap listing of
     * that host starts after the fill round, and the next round reads it. Before, the fill's reads reached no tool.
     */
    public function test_in_a_pass_the_detail_pages_the_fill_read_start_the_host_s_sitemap_listing(): void
    {
        $cache = $this->cache;
        $reads = [];
        $reader = new FakePageReader(static function (string $url) use ($cache, &$reads): array {
            $reads[] = $url;
            $cache->put($url, 'markdown', '# page', 10, 'markdown');   // a page read is saved, as the real reader saves it
            if ($url === self::LISTING) { return FakePageReader::page([['name' => 'Firm North'], ['name' => 'Firm South']], 'markdown-llm', 'listing'); }
            $slug = basename((string) parse_url($url, PHP_URL_PATH));
            return FakePageReader::page([['name' => ucwords(str_replace('-', ' ', $slug)), 'phone' => '+33 4 72 00 00 0' . (strlen($slug) % 10)]], 'markdown-llm', 'detail');
        });
        $schema = [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];
        $stored = [];
        foreach (['cabinet-alpha-lyon', 'cabinet-beta-lyon'] as $i => $slug) {
            $u = 'https://dir.example.test/firm/' . $slug;
            $stored[] = new DatasetRow("r$i", 'ds1', 1, ['name' => ucwords(str_replace('-', ' ', $slug))], ['source' => 'extract', 'host' => 'dir.example.test', 'url' => self::LISTING, 'detail_url' => $u],
                [], 50, 'pending', null, "r$i", sources: [['host' => 'dir.example.test', 'url' => self::LISTING, 'at' => '2026-11-17T10:00:00Z', 'detail_url' => $u]]);
        }
        $config = JobConfig::fromArray(['objective' => 'Find accounting firms in Lyon', 'schema' => $schema, 'dedup_key' => ['name'],
            'budget' => ['max_credits' => 400, 'max_iterations' => 2, 'plateau_tolerance_pct' => 100]]);
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $pager = new class implements \App\Lib\Harvester\Paginate\Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new \App\Lib\Harvester\CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new \App\Lib\Harvester\Evaluator\CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
            new InMemoryRowSink(), new \App\Lib\Harvester\Store\ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFrontierStore(FrontierStore::inMemory('s'));
        $orch->useFillStore(new \App\Test\Support\ArrayFillStore($schema, $stored));
        $orch->useGapFiller(new \App\Lib\Harvester\Entity\GapFiller($reader));
        $listed = ['https://dir.example.test/firm/cabinet-gamma-lyon', 'https://dir.example.test/firm/cabinet-delta-paris'];
        $http = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_p', 'status' => 'pending']))
            ->on('GET', '/crawl/c_p/pages?after=0', self::json(200, ['job_id' => 'c_p', 'status' => 'completed', 'finished' => true,
                'pages' => array_map(static fn(int $i, string $u): array => ['seq' => $i + 1, 'url' => $u, 'state' => 'listed'], array_keys($listed), $listed), 'next_after' => 2, 'has_more' => false]))
            ->on('GET', '/crawl/c_p', self::json(200, ['job_id' => 'c_p', 'status' => 'completed', 'finished' => true, 'mode' => 'sitemap', 'credits_used' => 0, 'errors' => (object) []]));
        // The host earlier searches confirmed for the kind (RulesStore::productiveFor): a candidate from the start.
        $tool = $this->tool($http, [], ['dir.example.test']);
        $orch->useCrawl($tool);

        $orch->run(\App\Lib\Harvester\Plan::fromArray(['seed_queries' => [self::LISTING]]), 'ds1');

        $this->assertSame([self::LISTING, 'https://dir.example.test/firm/cabinet-alpha-lyon', 'https://dir.example.test/firm/cabinet-beta-lyon'], array_slice($reads, 0, 3),
            'round 1: the plan\'s listing (its step reads no detail page), then the fill reads the two rows\' own pages');
        $start = array_values(array_filter($http->sent, static fn(array $r): bool => $r['method'] === 'POST'));
        $this->assertCount(1, $start, 'the sitemap listing started once');
        $this->assertSame(['include' => ['/firm/*'], 'max_depth' => 0, 'max_pages' => 2000], json_decode($start[0]['body'], true)['scope'], 'within the layout of the pages the fill read');
        $this->assertContains('https://dir.example.test/firm/cabinet-gamma-lyon', $reads, 'round 2: the listed address naming the request\'s words is read');
        $this->assertNotContains('https://dir.example.test/firm/cabinet-delta-paris', $reads, 'not the other place');
    }

    public function test_listed_addresses_that_carry_no_words_are_not_read_until_the_listing_learned_its_precision(): void
    {
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Firm $i"], ['url' => 'https://dir.example.test/pros/1' . $i])); }
        $this->cache->put('https://dir.example.test/pros/123', 'markdown', 'Pro', 10, 'markdown');
        $script = fn(): ScriptedCrawlTransport => (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))->on('POST', '/crawl', self::json(202, ['job_id' => 'c_s', 'status' => 'pending']))
            ->on('GET', '/crawl/c_s/pages?after=0', self::json(200, ['job_id' => 'c_s', 'status' => 'completed', 'finished' => true,
                'pages' => [['seq' => 1, 'url' => 'https://dir.example.test/pros/456', 'state' => 'listed'], ['seq' => 2, 'url' => 'https://dir.example.test/pros/789', 'state' => 'listed']],
                'next_after' => 2, 'has_more' => false]))
            ->on('GET', '/crawl/c_s', self::json(200, ['job_id' => 'c_s', 'status' => 'completed', 'finished' => true]));
        $tool = $this->tool($script());
        $tool->sawDetail('dir.example.test', ['https://dir.example.test/pros/123']);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->frontier->add($root);
        $this->assertSame([], $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false), 'nothing tells which fit the request');

        $this->setUp();
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Firm $i"], ['url' => 'https://dir.example.test/pros/1' . $i])); }
        $this->cache->put('https://dir.example.test/pros/123', 'markdown', 'Pro', 10, 'markdown');
        $tool = $this->tool($script(), ['crawl:sitemap' => ['firm' => ['calls' => 3, 'rows' => 12, 'kept' => 11, 'cut' => 1, 'credits' => 120]]]);
        $tool->sawDetail('dir.example.test', ['https://dir.example.test/pros/123']);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->frontier->add($root);
        $this->assertCount(2, $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false), 'learned precise for the kind: read');
    }

    /**
     * Through the plan's own walk (the stepper): a listing paged by numbered file names (page-2.html, page-3.html) stops at
     * the page cap with its next page unread. The walk starts there, within the listing's pages as the walk followed them
     * (their number a "*"), as many links deep as it may read pages: a walk of "next" links goes on page after page.
     * Before, a page pattern was made for /N and /page/N only: the include held page-4.html alone, a walk of one page.
     */
    public function test_a_walk_stopped_at_its_page_cap_is_crawled_on_within_the_pages_it_followed_whatever_their_form(): void
    {
        $listing = 'https://shop.example.test/catalogue/category/all_1/index.html';
        $page = static fn(int $n): string => "https://shop.example.test/catalogue/category/all_1/page-$n.html";
        $meter = $this->meter;
        $reader = new FakePageReader(static function (string $url) use ($meter): array {
            $meter->record('ujeebu', 'markdown', 10, 0.0);
            $n = preg_match('/page-(\d+)/', $url, $m) ? (int) $m[1] : 1;
            return FakePageReader::page(array_map(static fn(int $i): array => ['name' => "Book {$n}-{$i}"], range(1, 5)), 'markdown-llm', 'listing', null, null);
        });
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        // The site's own "next" link: page-2.html after index.html, then page-(n+1).html.
        $pager = new class implements \App\Lib\Harvester\Paginate\Paginator {
            public function next(string $u, int $p, ?string $h = null): ?string { return "https://shop.example.test/catalogue/category/all_1/page-" . ($p + 1) . '.html'; }
        };
        $config = JobConfig::fromArray(['objective' => 'Find books', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'dedup_key' => ['name'], 'budget' => ['max_credits' => 400, 'max_iterations' => 5, 'target_rows' => 0]]);
        $discoverer = new Discoverer($serp, $reader, $pager, 8, 3);   // the plan's page cap: 3 pages a listing
        $discoverer->useSchema($config->schema());
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $pipeline = new PagePipeline($config, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            new InMemoryRowSink(), SteeringProfile::empty(), [], $this->scheduler, $this->tally, $this->passEvents, 1);
        $store = FrontierStore::inMemory('s');
        $frontier = $store->load();
        $stepper = new CampaignStepper($discoverer, $frontier, $store, $pipeline, new DetailReads(null, null, null, null, $meter, $this->scheduler, $this->passEvents),
            $this->scheduler, $this->passEvents, $meter, [], 2, 4);
        $frontier->add(new Cursor(Cursor::LISTING, $listing, 'shop.example.test', ['query' => 'books']));
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_w', 'status' => 'pending']));
        $client = new UjeebuCrawlClient($http, 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
        $tool = new CrawlTool($client, $this->store, $this->cache, $meter, [], [], $this->hosts, 'book', 'search', 'ds1', 'pass1', ['books'],
            ['max_credits' => 400, 'target_rows' => 0], ['poll_seconds' => 0], [], 3, 'ujeebu-prod', 1.0, static fn(): int => 1_795_000_000, static function (int $s): void {});
        $stepper->useCrawl($tool, $this->tally);

        // Rounds of the plan's own steps (2 pages a host a round) until the crawl's job joins the frontier.
        for ($round = 0; $round < 4 && !array_filter($frontier->all(), [CrawlTool::class, 'isRoot']); $round++) {
            $frontier->beginRound();
            while (($next = $stepper->next()) !== null && !CrawlTool::isCrawl($next[0])) { $stepper->step($next[0], $next[1]); }
        }
        $walk = $frontier->get(Cursor::idFor(Cursor::LISTING, $listing));
        $this->assertSame([Cursor::EXHAUSTED, $page(4)], [$walk->state, $walk->next], 'the plan\'s walk read 3 pages and stopped at its cap');
        $start = array_values(array_filter($http->sent, static fn(array $r): bool => $r['method'] === 'POST' && str_ends_with((string) parse_url($r['url'], PHP_URL_PATH), '/crawl')));
        $this->assertCount(1, $start, 'the walk is weighed after the step that closed it, and started');
        $body = json_decode($start[0]['body'], true);
        $this->assertSame([$page(4)], $body['urls'], 'from the page the walk did not read');
        $this->assertSame(['/catalogue/category/all_1/page-*.html'], $body['scope']['include'], 'the number that varies between the pages it followed; the category\'s own 1 kept');
        foreach ([5, 12, 50] as $n) { $this->assertTrue(CrawlCases::matches($body['scope']['include'][0], $page($n)), "page $n is within it"); }
        $this->assertFalse(CrawlCases::matches($body['scope']['include'][0], $listing), 'page 1, read already, is not');
        $this->assertSame([30, 20], [$body['scope']['max_pages'], $body['scope']['max_depth']],
            'its pages (no row target: the most a walk takes) and a link deep for each, at most the API\'s 20');
    }

    /** A job page written with a trailing slash: the sitemap listing's include keeps it, as the API matches the whole path. */
    public function test_a_sitemap_listing_s_include_keeps_the_detail_pages_trailing_slash(): void
    {
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Job $i"], ['url' => 'https://careers.example.test/en/jobs/'])); }
        $read = 'https://careers.example.test/en/jobs/744000162031420/business-ai-platform-architect/';
        $this->cache->put($read, 'markdown', 'Job', 10, 'markdown');
        $http = (new ScriptedCrawlTransport())->on('GET', '/crawl', self::json(200, ['jobs' => []]))->on('POST', '/crawl', self::json(202, ['job_id' => 'c_j', 'status' => 'pending']));
        $tool = $this->tool($http);
        $tool->sawDetail('careers.example.test', [$read]);
        $this->assertCount(1, $tool->afterHostStep('careers.example.test', $this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $include = json_decode($http->sent[1]['body'], true)['scope']['include'];
        $this->assertSame(['/en/jobs/*/*/'], $include);
        $this->assertTrue(CrawlCases::inLayouts('https://careers.example.test/en/jobs/744000161769663/solution-advisor-expert/', $include));

        // A page whose address names no entity gives no layout to list: no job.
        $this->setUp();
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Job $i"], ['url' => 'https://careers.example.test/en/jobs/'])); }
        $this->cache->put('https://careers.example.test/about', 'markdown', 'About', 10, 'markdown');
        $http = new ScriptedCrawlTransport();
        $tool = $this->tool($http);
        $tool->sawDetail('careers.example.test', ['https://careers.example.test/about']);
        $this->assertSame([], $tool->afterHostStep('careers.example.test', $this->frontier, $this->tally, $this->scheduler, $this->passEvents));
        $this->assertSame([], $http->calls());
    }

    /**
     * A directory whose entries' pages sit right under its listing (/membership/members and /membership/members/<id>):
     * the sitemap's addresses of that shape are its entries, by id or by name, and are read whatever they say. Before,
     * an address read only when it named the request's words, so ids and names were never read.
     */
    public function test_ids_and_names_of_the_detail_pages_shape_are_read_when_those_pages_sit_under_a_listing_the_pass_read(): void
    {
        $listing = 'https://www.club.example.test/membership/members';
        $members = new Cursor(Cursor::LISTING, $listing, 'www.club.example.test', ['query' => 'members']);
        $members->pagesRead = 1;
        $members->newEntities = 20;
        $this->frontier->add($members);
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Member $i"], ['url' => $listing])); }
        $read = 'https://www.club.example.test/membership/members/ab282151-72d7-f011-8543-000d3a66b6cb';
        $this->cache->put($read, 'markdown', 'Member', 10, 'markdown');
        $listed = ['https://www.club.example.test/membership/members/003138ad-be3b-ec11-b6e5-00224899db6e', 'https://www.club.example.test/membership/members/join',
            'https://www.club.example.test/membership/members/dbe5cafe-0001-f011-8543-000d3a66b6cb', 'https://www.club.example.test/membership/members/acme-networks-ltd', $read];
        $http = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))->on('POST', '/crawl', self::json(202, ['job_id' => 'c_m', 'status' => 'pending']))
            ->on('GET', '/crawl/c_m/pages?after=0', self::json(200, ['job_id' => 'c_m', 'status' => 'completed', 'finished' => true,
                'pages' => array_map(static fn(int $i, string $u): array => ['seq' => $i + 1, 'url' => $u, 'state' => 'listed'], array_keys($listed), $listed), 'next_after' => 5, 'has_more' => false]))
            ->on('GET', '/crawl/c_m', self::json(200, ['job_id' => 'c_m', 'status' => 'completed', 'finished' => true, 'mode' => 'sitemap', 'credits_used' => 0, 'errors' => (object) []]));
        $tool = $this->tool($http);
        $tool->sawDetail('www.club.example.test', [$read]);
        [$root] = $tool->afterHostStep('www.club.example.test', $this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->assertSame(['/membership/members/*'], json_decode($http->sent[1]['body'], true)['scope']['include']);
        $this->frontier->add($root);
        $out = $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $this->assertSame([$listed[0], $listed[2], $listed[3]], array_map(static fn(Cursor $c): string => $c->value, $out),
            'its ids and names, in the listing\'s order; not a section (join), not the page read');
        $said = array_values(array_filter(array_map(static fn(array $e): string => (string) ($e['activity'] ?? ''), $this->events), static fn(string $m): bool => str_contains($m, 'listed on')));
        $this->assertSame(['5 addresses listed on club.example.test, 4 not read yet: 3 of its detail pages\' shape to read'], $said);
    }

    /**
     * A shop's product pages (/p/<name>/<id>) are not one listing's: its sitemap lists the whole shop. There only the
     * addresses naming the request's words are read, as before: the shape tells a product, not the request's products.
     */
    public function test_where_the_detail_pages_are_not_one_listing_s_only_the_addresses_naming_the_request_are_read(): void
    {
        $listing = 'https://shop.example.test/sports/lyon-accounting-guides';
        $c = new Cursor(Cursor::LISTING, $listing, 'shop.example.test', ['query' => 'guides']);
        $c->pagesRead = 1;
        $c->newEntities = 20;
        $this->frontier->add($c);
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Guide $i"], ['url' => $listing])); }
        $read = 'https://shop.example.test/p/accounting-guide-lyon-edition/9713/c248c227';
        $this->cache->put($read, 'markdown', 'Guide', 10, 'markdown');
        $listed = ['https://shop.example.test/p/bmx-brake-cable-kit/100376/m8325303', 'https://shop.example.test/p/accounting-handbook-lyon/100377/m8325304',
            'https://shop.example.test/p/garden-hose/100386/m8333195'];
        $http = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))->on('POST', '/crawl', self::json(202, ['job_id' => 'c_p', 'status' => 'pending']))
            ->on('GET', '/crawl/c_p/pages?after=0', self::json(200, ['job_id' => 'c_p', 'status' => 'completed', 'finished' => true,
                'pages' => array_map(static fn(int $i, string $u): array => ['seq' => $i + 1, 'url' => $u, 'state' => 'listed'], array_keys($listed), $listed), 'next_after' => 3, 'has_more' => false]))
            ->on('GET', '/crawl/c_p', self::json(200, ['job_id' => 'c_p', 'status' => 'completed', 'finished' => true, 'mode' => 'sitemap', 'credits_used' => 0, 'errors' => (object) []]));
        $tool = $this->tool($http);
        $tool->sawDetail('shop.example.test', [$read]);
        [$root] = $tool->afterHostStep('shop.example.test', $this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->assertSame(['/p/*/*/*'], json_decode($http->sent[1]['body'], true)['scope']['include']);
        $this->frontier->add($root);
        $out = $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $this->assertSame([$listed[1]], array_map(static fn(Cursor $x): string => $x->value, $out), 'the one naming the request\'s words (lyon, accounting)');
    }

    public function test_a_sitemap_that_lists_none_of_the_layout_says_so_and_reads_nothing(): void
    {
        for ($i = 0; $i < 4; $i++) { $this->tally->inserted(new Row(['name' => "Event $i"], ['url' => 'https://dir.example.test/conferences/a-' . $i])); }
        $this->cache->put('https://dir.example.test/conferences/devops-pro-europe-2027/2245', 'markdown', 'Event', 10, 'markdown');
        $http = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl', self::json(200, ['jobs' => []]))->on('POST', '/crawl', self::json(202, ['job_id' => 'c_e', 'status' => 'pending']))
            // As seen live (2026-11-17, a directory of conferences): the job completed, its sitemaps held no address of the layout.
            ->on('GET', '/crawl/c_e/pages?after=0', self::json(200, ['job_id' => 'c_e', 'status' => 'completed', 'finished' => true, 'pages' => [], 'next_after' => 0, 'has_more' => false]))
            ->on('GET', '/crawl/c_e', self::json(200, ['job_id' => 'c_e', 'status' => 'completed', 'finished' => true, 'mode' => 'sitemap', 'counts' => ['listed' => 0], 'errors' => (object) []]));
        $tool = $this->tool($http);
        $tool->sawDetail('dir.example.test', ['https://dir.example.test/conferences/devops-pro-europe-2027/2245']);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->frontier->add($root);
        $this->assertSame([], $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false));
        $this->assertSame(Cursor::EXHAUSTED, $root->state);
        $said = array_values(array_filter(array_map(static fn(array $e): string => (string) ($e['activity'] ?? ''), $this->events), static fn(string $m): bool => str_contains($m, 'sitemaps of')));
        $this->assertSame(['The sitemaps of dir.example.test list no address of its detail pages\' layout (/conferences/*/*): nothing to read'], $said);
        $this->assertSame(0, $this->meter->total());
    }

    public function test_its_share_of_the_pass_s_steps_is_earned_by_its_learned_value_and_a_quarter_with_none(): void
    {
        $root = new Cursor(Cursor::SEED_URL, 'crawl:crawl:dir.example.test:f', '', ['crawl' => 'crawl', 'crawl_request' => ['urls' => [self::LISTING]]], Cursor::FROM_POLICY);
        $page = new Cursor(Cursor::LISTING, self::LISTING . '?page=2', 'dir.example.test', ['crawl' => 'crawl'], Cursor::FROM_POLICY, $root->id());
        $page3 = new Cursor(Cursor::LISTING, self::LISTING . '?page=3', 'dir.example.test', ['crawl' => 'crawl'], Cursor::FROM_POLICY, $root->id());
        $this->frontier->add($root);
        $this->frontier->add($page);
        $this->frontier->add($page3);
        $plain = new Cursor(Cursor::LISTING, 'https://a.example.test/x', 'a.example.test');

        $explore = $this->tool(new ScriptedCrawlTransport());
        $this->assertSame(['tool' => 'crawl', 'share' => PHP_INT_MAX, 'ahead' => true], $explore->share($page, $this->frontier), 'when due it takes turns with the plan\'s pages (never ahead of its new searches)');
        $this->assertSame('crawl#job', $explore->share($root, $this->frontier)['tool']);
        $this->assertNull($explore->share($plain, $this->frontier), 'the plan\'s own cursors keep their full share');
        $this->assertSame(0.25, $explore->fraction('crawl'), 'no data: a quarter of the pass\'s steps');
        // Counted in the pass's steps, never in rounds: a round can last the whole pass.
        $this->assertTrue($explore->due($page, $this->frontier), 'its first page is due');
        $explore->tick($page, $this->frontier);
        $this->assertFalse($explore->due($page3, $this->frontier), 'one step of one: over its quarter');
        foreach (range(1, 3) as $_) { $explore->tick($plain, $this->frontier); }
        $this->assertFalse($explore->due($page3, $this->frontier), 'one step of four: its quarter is used');
        $explore->tick($plain, $this->frontier);
        $this->assertTrue($explore->due($page3, $this->frontier), 'one step of five: due again');
        $this->assertTrue($explore->due($root, $this->frontier), 'a job not polled yet is due');
        $explore->tick($root, $this->frontier);
        $this->assertFalse($explore->due($root, $this->frontier));
        foreach (range(1, 4) as $_) { $explore->tick($plain, $this->frontier); }
        $this->assertTrue($explore->due($root, $this->frontier), 'polled again every poll_every_steps steps');

        $better = $this->tool(new ScriptedCrawlTransport(), ['crawl' => ['firm' => ['calls' => 2, 'rows' => 30, 'kept' => 30, 'credits' => 100]],
            'serp:search' => ['firm' => ['calls' => 10, 'rows' => 20, 'kept' => 15, 'credits' => 500]]]);
        $this->assertSame(0.5, $better->fraction('crawl'), 'more right rows a credit than the plan\'s searches: up to half the steps');
        $worse = $this->tool(new ScriptedCrawlTransport(), ['crawl' => ['firm' => ['calls' => 2, 'rows' => 10, 'kept' => 6, 'credits' => 400]],
            'serp:search' => ['firm' => ['calls' => 10, 'rows' => 20, 'kept' => 15, 'credits' => 100]]]);
        $this->assertSame(0.1, $worse->fraction('crawl'), 'fewer: a tenth');
    }

    public function test_a_stopped_pass_s_job_is_read_on_by_the_next_pass_and_a_running_one_is_cancelled_at_the_pass_end(): void
    {
        $this->endedWalk();
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_3', 'status' => 'pending']))
            ->on('GET', '/crawl/c_3/pages?after=0', self::json(200, ['job_id' => 'c_3', 'status' => 'processing', 'finished' => false,
                'pages' => [self::page(1, self::LISTING . '?page=2')], 'next_after' => 1, 'has_more' => false]))
            ->on('DELETE', '/crawl/c_3', self::json(200, ['job_id' => 'c_3', 'status' => 'cancelled', 'finished' => false, 'credits_used' => 20]));
        $tool = $this->tool($http);
        $tool->sawListing('dir.example.test', 10.0, 1);
        [$root] = $tool->afterRound($this->frontier, $this->tally, $this->scheduler, $this->passEvents);
        $this->frontier->add($root);
        $tool->step($root, $this->frontier, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $tool->finish($this->passEvents);
        $this->assertContains('DELETE /crawl/c_3', $http->calls(), 'still running at the pass end: cancelled, no billing runs on');
        $this->assertSame(20, $this->meter->total(), 'what it used, metered once (a page handed, a page in flight)');
        $record = CrawlJobRecord::fromArray((array) json_decode((string) file_get_contents((string) glob($this->dir . '/jobs/*.json')[0]), true));
        $this->assertTrue($record->cancelAsked);
        $this->assertSame(1, $record->cursor);

        // The next pass, another tool, the same frontier: its root cursor is read on from the record; nothing started, nothing billed again.
        $stored = $this->frontier->toArray();
        $meterBefore = $this->meter->total();
        $this->meter = new CostMeter();
        $next = Frontier::fromArray($stored, 's');
        $again = $next->get($root->id());
        $this->assertNotNull($again);
        $http2 = (new ScriptedCrawlTransport())
            ->on('GET', '/crawl/c_3/pages?after=1', self::json(200, ['job_id' => 'c_3', 'status' => 'cancelled', 'finished' => true,
                'pages' => [self::page(2, self::LISTING . '?page=3')], 'next_after' => 2, 'has_more' => false]))
            ->on('GET', '/crawl/c_3', self::json(200, ['job_id' => 'c_3', 'status' => 'cancelled', 'finished' => true, 'credits_used' => 20]));
        $tool2 = $this->tool($http2);
        $out = $tool2->step($again, $next, $this->passEvents, static fn(): bool => true, static fn(): bool => false);
        $this->assertSame([self::LISTING . '?page=3'], array_map(static fn(Cursor $c): string => $c->value, $out), 'the page read in flight at the cancel');
        $this->assertSame(['GET /crawl/c_3/pages?after=1&limit=50&content=true', 'GET /crawl/c_3'], $http2->calls());
        $this->assertSame(0, $this->meter->total(), 'the credits were metered by the pass that started it: never twice');
        $this->assertSame(20, $meterBefore);
        $this->assertSame('resume', $tool2->trace()['decisions'][0]['action']);
    }

    public function test_in_a_pass_the_plan_s_own_step_shows_the_host_and_its_crawl_s_pages_are_read_once_their_rows_the_crawl_s_per_host(): void
    {
        $meter = $this->meter;
        $cache = $this->cache;
        $reads = [];
        $reader = new FakePageReader(static function (string $url) use ($cache, $meter, &$reads): array {
            $reads[] = $url;
            // The plan's own read of the listing is paid; a crawled page is read from its saved copy (the real reader's lookup: test above).
            if ($cache->get($url, 'markdown-full') === null || $url === self::LISTING) { $meter->record('ujeebu', 'markdown', 10, 0.0); }
            $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            $n = $url === self::LISTING ? 8 : 2;
            return FakePageReader::page(array_map(static fn(int $i): array => ['name' => "Firm {$p}-{$i}"], range(1, $n)), 'markdown-llm', 'listing', null, null);
        });
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $pager = new class implements \App\Lib\Harvester\Paginate\Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $config = JobConfig::fromArray(['objective' => 'Find firms', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'dedup_key' => ['name'], 'budget' => ['max_credits' => 400, 'max_iterations' => 5, 'target_rows' => 0]]);
        $discoverer = new Discoverer($serp, $reader, $pager);
        $discoverer->useSchema($config->schema());
        $events = $this->passEvents;
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $sink = new InMemoryRowSink();
        $pipeline = new PagePipeline($config, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            $sink, SteeringProfile::empty(), [], $this->scheduler, $this->tally, $events, 1);
        $store = FrontierStore::inMemory('s');
        $frontier = $store->load();
        $stepper = new CampaignStepper($discoverer, $frontier, $store, $pipeline, new DetailReads(null, null, null, null, $meter, $this->scheduler, $events),
            $this->scheduler, $events, $meter, [], 2, 4);
        $ledger = new ToolLedger(null, 'firm');
        $stepper->useToolLedger($ledger);
        // The plan's own listing, not read yet; its saved copy (as its read leaves it) links its pages 2 and 3, which its paging does not find.
        $frontier->add(new Cursor(Cursor::LISTING, self::LISTING, 'dir.example.test', ['query' => 'firms in lyon']));
        $this->cache->put(self::LISTING, 'markdown-full', "# Firms\n- [2](" . self::LISTING . "?page=2)\n- [3](" . self::LISTING . "?page=3)", 10, 'markdown');
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::quote())
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_4', 'status' => 'pending']))
            ->on('GET', '/crawl/c_4/pages?after=0', self::json(200, ['job_id' => 'c_4', 'status' => 'completed', 'finished' => true,
                'pages' => [self::page(1, self::LISTING . '?page=2'), self::page(2, self::LISTING . '?page=3')], 'next_after' => 2, 'has_more' => false]))
            ->on('GET', '/crawl/c_4', self::json(200, ['job_id' => 'c_4', 'status' => 'completed', 'finished' => true, 'credits_used' => 20]));
        $tool = $this->tool($http, [], [], [], ['max_credits' => 400, 'target_rows' => 0]);
        $stepper->useCrawl($tool, $this->tally);

        $frontier->beginRound();
        $steps = [];
        while (($next = $stepper->next()) !== null) {
            $steps[] = $next[0]->value;
            $stepper->step($next[0], $next[1]);
        }
        $this->assertSame(self::LISTING, $steps[0], 'the plan\'s own listing first');
        $this->assertStringStartsWith('crawl:crawl:dir.example.test:', $steps[1], 'its walk ended with pages unread: the crawl is weighed at once, in the same round');
        $this->assertSame([self::LISTING, self::LISTING . '?page=2', self::LISTING . '?page=3'], $reads, 'each crawled page read once, never walked on from it (its next page is the crawl\'s)');
        $this->assertSame(Cursor::EXHAUSTED, $frontier->get(Cursor::idFor(Cursor::LISTING, self::LISTING . '?page=2'))->state);
        $this->assertSame(4, $ledger->totals('crawl')['entities'], 'its pages\' rows are the crawl\'s');
        $this->assertSame(8, $ledger->totals('listing')['entities'] + $ledger->totals('serp:search')['entities'] + $ledger->totals('seed_url')['entities'], 'the plan\'s own rows stay its own');
        $this->assertSame(1, $ledger->totals('crawl')['calls'], 'one step of the job itself');
        $this->assertSame(20.0, $ledger->totals('crawl')['credits']);
        $this->assertSame(30, $meter->total(), 'the plan\'s own read and the crawl\'s two pages, each paid once');
        $this->assertSame('crawl', $ledger->toolOfRow(['url' => self::LISTING . '?page=3']));

        // At the pass end, per tool, kind and host: kept and cut rows, as any tool's.
        $rows = [];
        foreach (array_values($sink->rows) as $i => $r) {
            $rows[] = new DatasetRow('r' . $i, 'ds1', 1, $r->data, ['url' => (string) ($r->provenance['url'] ?? '')], [], 0, $i === 0 ? 'cut' : 'kept', null, '');
        }
        $byTool = ToolOutcomes::ofPass($ledger->summary(), $rows, 1);
        $this->assertSame(['rows' => 4, 'kept' => 4, 'cut' => 0], $byTool['crawl']['hosts']['dir.example.test']);
        $this->assertSame(['rows' => 8, 'kept' => 7, 'cut' => 1], $byTool[$ledger->toolOfRow(['url' => self::LISTING])]['hosts']['dir.example.test']);
    }
}
