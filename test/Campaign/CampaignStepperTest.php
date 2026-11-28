<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, CampaignStepper, DetailReads, PagePipeline, PassEvents, PassTally};
use App\Lib\Harvester\{CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Frontier\{Cursor, Frontier, FrontierStore};
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** One step at a time, with a fake search and a fake reader: what it did, and what it left in the frontier. */
final class CampaignStepperTest extends TestCase
{
    private CostMeter $meter;
    private Frontier $frontier;
    private FrontierStore $store;
    /** @var list<array<string,mixed>> */
    private array $events = [];
    private bool $halted = false;
    private CampaignScheduler $scheduler;
    private PassTally $tally;
    private FakePageReader $reader;
    private Discoverer $discoverer;
    private SerpProvider $serp;

    private function stepper(int $perPage = 3, int $last = 3): CampaignStepper
    {
        $this->meter = new CostMeter();
        $meter = $this->meter;
        $this->reader = new FakePageReader(static function (string $url) use ($meter, $perPage): array {
            $meter->record('ujeebu', 'markdown', 10, 0.0);
            $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            $host = (string) parse_url($url, PHP_URL_HOST);
            return FakePageReader::page(array_map(static fn($j) => ['name' => "{$host} {$p}-{$j}"], range(1, $perPage)));
        });
        $serp = new class($meter) implements SerpProvider {
            /** @var list<array<string,mixed>> the options each search was sent with */
            public array $sent = [];
            public function __construct(private CostMeter $meter) {}
            public function search(string $query, array $opts = []): array
            {
                $this->sent[] = $opts;
                $this->meter->record('ujeebu', 'serp', 25, 0.0);
                return [['link' => 'https://a.test/list', 'title' => 'a'], ['link' => 'https://b.test/list', 'title' => 'b']];
            }
        };
        $pager = new class($last) implements Paginator {
            public function __construct(private int $last) {}
            public function next(string $u, int $p, ?string $h = null): ?string { return $p >= $this->last ? null : preg_replace('/\?page=\d+$/', '', $u) . '?page=' . ($p + 1); }
        };
        $config = JobConfig::fromArray([
            'objective' => 'Find things',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 5, 'target_rows' => 0],
        ]);
        $this->serp = $serp;
        $discoverer = new Discoverer($serp, $this->reader, $pager);
        $discoverer->useSchema($config->schema());
        $this->discoverer = $discoverer;
        $this->tally = $tally = new PassTally($config->schema());
        $this->scheduler = CampaignScheduler::forBudget($config->budget(), $meter, $tally, null, null, fn(): bool => $this->halted, null);
        $discoverer->stopWhen($this->scheduler->discoveryStop(...));
        $events = new PassEvents($meter, $tally, $this->scheduler, 0, function (array $a): void { $this->events[] = $a; }, null);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $pipeline = new PagePipeline($config, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new InMemoryRowSink(), SteeringProfile::empty(), [], $this->scheduler, $tally, $events, 1);
        $details = new DetailReads(null, null, null, null, $meter, $this->scheduler, $events);
        $this->store = FrontierStore::inMemory('s');
        $this->frontier = $this->store->load();
        return new CampaignStepper($discoverer, $this->frontier, $this->store, $pipeline, $details, $this->scheduler, $events, $meter, [], 2, 4);
    }

    public function test_a_listing_step_reads_its_page_share_and_reports_rows_credits_and_pages(): void
    {
        $stepper = $this->stepper();
        $this->frontier->add($c = new Cursor(Cursor::LISTING, 'https://a.test/list', 'a.test'));
        $this->frontier->beginRound();
        [$cursor, $pages] = $stepper->next();
        $this->assertSame([$c, 2], [$cursor, $pages]);

        $r = $stepper->step($cursor, $pages);

        $this->assertSame([2, 0], [$r->pages, $r->joined]);
        $this->assertSame([6, 6, 2, 20.0], [$c->newEntities, $c->roundNew, $c->pagesRead, $c->credits], "the step's yield and spend are the cursor's");
        $this->assertSame([6, 6], [$this->tally->total(), $this->tally->roundNew()]);
        $this->assertSame('https://a.test/list?page=3', $c->next, 'the cursor stands where the step left it');
        $this->assertSame(2, $this->store->stored()['cursors'][0]['pages_read'], 'saved after the step');
        $this->assertNull($stepper->next(), "the host's page share is used");
        $this->assertSame([], $stepper->usedQueries());
    }

    public function test_a_query_step_adds_its_listings_to_the_frontier_and_counts_as_used(): void
    {
        $stepper = $this->stepper();
        $this->frontier->add($q = new Cursor(Cursor::SERP_QUERY, 'things'));
        $this->frontier->beginRound();
        [$cursor, $pages] = $stepper->next();

        $r = $stepper->step($cursor, $pages);

        $this->assertSame([1, 2], [$r->pages, $r->joined], 'a search is one page of results, and its listings join');
        $this->assertSame([0, 25.0], [$this->tally->total(), $q->credits]);
        $this->assertTrue($q->roundExpanded);
        $this->assertSame(['things'], $stepper->usedQueries());
        $this->assertSame('search: things', $this->events[0]['activity']);
        $this->assertCount(3, $this->frontier->all());
        $this->assertSame('https://a.test/list', $stepper->next()[0]->value, 'its listings are read next');
    }

    public function test_a_search_for_a_leads_own_page_follows_only_the_result_that_names_it(): void
    {
        // The search's results: a.test titled "a", b.test titled "b"; the lead is named "b".
        $stepper = $this->stepper();
        $this->frontier->add($q = new Cursor(Cursor::SERP_QUERY, '"b" channel', '', ['lead' => 'b']));
        $this->frontier->beginRound();
        [$cursor, $pages] = $stepper->next();

        $r = $stepper->step($cursor, $pages);

        $this->assertSame(1, $r->joined);
        $followed = array_values(array_filter($this->frontier->all(), static fn(Cursor $c): bool => !$c->isQuery()));
        $this->assertSame(['https://b.test/list'], array_map(static fn(Cursor $c): string => $c->value, $followed));
        $this->assertSame([Cursor::SEED_URL, true, 'b'], [$followed[0]->kind, $followed[0]->params['follow'] ?? null, $followed[0]->params['lead'] ?? null]);
    }

    public function test_a_leads_search_carries_where_its_listing_shows_own_pages_to_the_result_it_follows_never_to_the_search(): void
    {
        $stepper = $this->stepper();
        $this->frontier->add(new Cursor(Cursor::SERP_QUERY, '"b" channel', '', ['lead' => 'b', 'own_hosts' => ['videos.test']]));
        $this->frontier->beginRound();
        [$cursor, $pages] = $stepper->next();

        $stepper->step($cursor, $pages);

        $followed = array_values(array_filter($this->frontier->all(), static fn(Cursor $c): bool => !$c->isQuery()));
        $this->assertSame([['videos.test'], PagePipeline::FOLLOW_SEARCH], [$followed[0]->params['own_hosts'] ?? null, $followed[0]->params['follow_origin'] ?? null]);
        $this->assertArrayNotHasKey('own_hosts', $this->serp->sent[0], 'the evidence is ours: never sent with the search');
        $this->assertArrayNotHasKey('lead', $this->serp->sent[0]);
    }

    public function test_what_a_search_result_resolved_to_is_told_with_its_search_type(): void
    {
        $stepper = $this->stepper();
        $this->discoverer->useEntityType('thing');
        $seen = [];
        $this->discoverer->onResolved(static function (string $type, string $host, string $outcome) use (&$seen): void { $seen[] = [$type, $host, $outcome]; });
        $this->frontier->add(new Cursor(Cursor::SERP_QUERY, 'things', '', ['search_type' => 'videos']));
        $this->frontier->beginRound();
        [$q, $pages] = $stepper->next();
        $stepper->step($q, $pages);
        [$listing, $pages] = $stepper->next();
        $stepper->step($listing, $pages);

        $this->assertSame([['videos', 'a.test', 'list']], $seen, 'a page of three entries is a list; only its first page counts');
    }

    public function test_a_halted_step_leaves_the_saved_frontier_as_it_was(): void
    {
        $stepper = $this->stepper();
        $this->frontier->add($c = new Cursor(Cursor::LISTING, 'https://a.test/list', 'a.test'));
        $stepper->save();
        $this->frontier->beginRound();
        [$cursor, $pages] = $stepper->next();
        $this->halted = true;

        $r = $stepper->step($cursor, $pages);

        $this->assertSame(1, $r->pages, 'the first page was let through, the walk stopped before the next');
        $this->assertSame(0, $this->store->stored()['cursors'][0]['pages_read'], 'nothing saved past the halt');
    }

    public function test_the_pages_a_step_hands_over_go_through_the_pipeline_and_count_as_the_cursor_yield(): void
    {
        $stepper = $this->stepper(perPage: 2, last: 1);
        $this->frontier->add($c = new Cursor(Cursor::LISTING, 'https://b.test/list', 'b.test'));
        $this->frontier->beginRound();
        [$cursor, $pages] = $stepper->next();

        $stepper->step($cursor, $pages);

        $this->assertSame([2, 2], [$c->newEntities, $this->tally->total()]);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'no next page');
        $this->assertSame(['scoring: 2 of 2 rows passed the gate', 'page 1 of b.test: 2 new'],
            array_column($this->events, 'activity'));
        $this->assertSame(0, $stepper->backlog('b.test')->pages, 'no detail reads: no backlog');
    }
}
