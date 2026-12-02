<?php
namespace Test\Frontier;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\FrontierStore;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\DeferredSerpProvider;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\RunSummary;
use App\Lib\Harvester\Service\Engine\CallbackRowSink;
use App\Lib\Harvester\Store\ArrayRunRecorder;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Store\RowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\ArrayFillStore;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The orchestrator walks the frontier in rounds: per-host page shares, queries searched once,
 * a frontier that outlives the pass, plateau only after breadth, the evaluator only when
 * nothing is left to read.
 */
final class FrontierRoundsTest extends TestCase
{
    /** @var list<string> reads, searches and evaluations, in order */
    private array $log = [];

    /** SERP fake: query => result links; logs each search. @param array<string, list<string>> $links */
    private function serp(array $links): SerpProvider
    {
        $log = &$this->log;
        return new class($links, $log) implements SerpProvider {
            public function __construct(private array $links, private array &$log) {}
            public function search(string $query, array $opts = []): array
            {
                $this->log[] = 'search:' . $query;
                return array_map(static fn($u) => ['link' => $u, 'title' => $u], $this->links[$query] ?? []);
            }
        };
    }

    /** Reader: answers by URL from $pages (url => entity names); logs each read. */
    private function reader(callable|array $pages): FakePageReader
    {
        $log = &$this->log;
        return new FakePageReader(function (string $url) use ($pages, &$log): array {
            $log[] = 'read:' . $url;
            $names = is_callable($pages) ? $pages($url) : ($pages[$url] ?? []);
            return FakePageReader::page(array_map(static fn($n) => ['name' => $n], $names), 'recipe', 'listing');
        });
    }

    /** Pagination ?page=N+1 up to $last; $kill throws when asked for that page. */
    private function pager(int $last, ?int $kill = null): Paginator
    {
        return new class($last, $kill) implements Paginator {
            public function __construct(private int $last, private ?int $kill) {}
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string
            {
                $n = $currentPage + 1;
                if ($n === $this->kill) { throw new \RuntimeException('worker killed'); }
                return $n > $this->last ? null : preg_replace('/\?page=\d+$/', '', $currentUrl) . '?page=' . $n;
            }
        };
    }

    /** @param list<array> $evaluations */
    private function evaluator(array $evaluations = [['diminishing_returns' => true, 'next_queries' => []]]): Llm
    {
        $fake = new FakeLlm();
        foreach ($evaluations as $e) { $fake->pushExtract($e); }
        $log = &$this->log;
        return new class($fake, $log) implements Llm {
            public function __construct(private FakeLlm $inner, private array &$log) {}
            public function complete(array $messages, array $opts = []): string { return $this->inner->complete($messages, $opts); }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->log[] = 'evaluate';
                return $this->inner->extract($schema, $messages, $opts);
            }
        };
    }

    private function harvest(Discoverer $disc, array $seeds, FrontierStore $store, ?RowSink $sink = null, ?Llm $evaluator = null, array $budget = []): RunSummary
    {
        $config = JobConfig::fromArray([
            'objective' => 'Find things',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'dedup_key' => ['name'],
            'budget' => array_merge(['max_credits' => 100000, 'max_iterations' => 10, 'target_rows' => 0, 'plateau_tolerance_pct' => 100], $budget),
        ]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new CampaignEvaluator($evaluator ?? $this->evaluator(), 'm'),
            $sink ?? new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFrontierStore($store);
        return $orch->run(Plan::fromArray(['seed_queries' => $seeds]), 'job');
    }

    /** @return list<string> the URLs read, in order */
    private function reads(): array
    {
        return array_values(array_map(static fn($e) => substr($e, 5), array_filter($this->log, static fn($e) => str_starts_with($e, 'read:'))));
    }

    /** @return array<string, string> cursor value => state, from what the store holds */
    private static function states(FrontierStore $store): array
    {
        $out = [];
        foreach ($store->stored()['cursors'] ?? [] as $c) { $out[$c['value']] = $c['state']; }
        return $out;
    }

    public function test_round_caps_pages_per_host(): void
    {
        // One query returns 8 links on the same directory; each listing has 5 pages.
        $links = array_map(static fn($i) => "https://dir.test/list{$i}", range(1, 8));
        $disc = new Discoverer($this->serp(['q' => $links]), $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(5));

        $this->harvest($disc, ['q'], FrontierStore::inMemory('s1'), budget: ['max_iterations' => 1]);

        $this->assertSame(['https://dir.test/list1', 'https://dir.test/list2'], $this->reads(),
            'one round: the host gets pages_per_round pages, however many cursors point at it');
    }

    public function test_listings_are_read_in_round_one_behind_at_most_queries_per_round_new_queries(): void
    {
        // 100 queries, each finding one listing on its own host: round 1 runs queries_per_round
        // (default 4) of them, then reads the listings they found — listings never starve behind queries.
        $links = [];
        foreach (range(1, 100) as $i) { $links["q{$i}"] = ["https://h{$i}.test/list"]; }
        $disc = new Discoverer($this->serp($links), $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));

        $this->harvest($disc, array_keys($links), FrontierStore::inMemory('s1'), budget: ['max_iterations' => 1]);

        $searches = array_values(array_filter($this->log, static fn($e) => str_starts_with($e, 'search:')));
        $this->assertSame(['search:q1', 'search:q2', 'search:q3', 'search:q4'], $searches);
        $this->assertSame(['https://h1.test/list', 'https://h2.test/list', 'https://h3.test/list', 'https://h4.test/list'], $this->reads(),
            'the listings found by the round\'s queries are read in the same round');
    }

    public function test_listings_already_in_the_frontier_are_read_in_round_one_of_the_next_pass(): void
    {
        // A pass ended with 96 queries never searched and listings never read: the next pass's
        // first round reads those listings (and only queries_per_round new queries).
        $cursors = [];
        foreach (range(1, 100) as $i) { $cursors[] = (new Cursor(Cursor::SERP_QUERY, "q{$i}"))->toArray(); }
        foreach (['https://a.test/list', 'https://b.test/list', 'https://c.test/list'] as $u) {
            $cursors[] = (new Cursor(Cursor::LISTING, $u, Cursor::hostOf($u), ['query' => 'q1'], Cursor::FROM_PLAN, Cursor::idFor(Cursor::SERP_QUERY, 'q1')))->toArray();
        }
        $store = FrontierStore::inMemory('s1', ['search_id' => 's1', 'cursors' => $cursors]);
        $disc = new Discoverer($this->serp([]), $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));
        $seeds = array_map(static fn($i) => "q{$i}", range(1, 100));

        $this->harvest($disc, $seeds, $store, budget: ['max_iterations' => 1]);

        $this->assertSame(['https://a.test/list', 'https://b.test/list', 'https://c.test/list'], $this->reads());
        $this->assertCount(4, array_filter($this->log, static fn($e) => str_starts_with($e, 'search:')));
    }

    /**
     * A deferred SERP fake: the search answers with link A now and a pending answer; each resolve
     * answers the next of $resolves ({links, pending?, retry_after?, unresolved?}).
     *
     * @param list<array<string,mixed>> $resolves
     */
    private function deferredSerp(array $resolves): DeferredSerpProvider
    {
        $log = &$this->log;
        return new class($log, $resolves) implements DeferredSerpProvider {
            private int $n = 0;
            public function __construct(private array &$log, private array $resolves) {}
            public function search(string $query, array $opts = []): array { throw new \LogicException('the deferred search is used'); }
            public function searchDeferred(string $query, array $opts = []): array
            {
                $this->log[] = 'search:' . $query;
                return ['links' => [['link' => 'https://a.test/list', 'title' => 'A']], 'pending' => ['q' => $query]];
            }
            public function resolveDeferred(array $pending): array
            {
                $this->log[] = 'resolve:' . $pending['q'];
                $r = $this->resolves[$this->n++] ?? ['links' => []];
                return ['links' => array_map(static fn($u) => ['link' => $u, 'title' => $u], $r['links']),
                    'pending' => !empty($r['pending']) ? $pending : null, 'retry_after' => $r['retry_after'] ?? 0, 'unresolved' => $r['unresolved'] ?? 0];
            }
        };
    }

    public function test_web_search_links_waiting_to_resolve_are_resolved_after_the_other_reads_of_the_round(): void
    {
        // The search answers at once with its real links; its redirect links are resolved once
        // the round has nothing else to read (not inside the search), and read in the same round.
        $store = FrontierStore::inMemory('s1');
        $disc = new Discoverer($this->deferredSerp([['links' => ['https://a.test/list', 'https://b.test/list']]]),
            $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));

        $this->harvest($disc, ['q'], $store, budget: ['max_iterations' => 1]);

        $this->assertSame(['search:q', 'read:https://a.test/list', 'resolve:q', 'read:https://b.test/list'], $this->log);
        $this->assertSame(Cursor::EXHAUSTED, self::states($store)['https://b.test/list']);
    }

    public function test_links_left_unresolved_are_tried_once_more_after_the_wait_asked_for_then_dropped_with_a_notice(): void
    {
        // The first resolve (busy, or links not ready) asks to wait 5s; the retry gives one more
        // link and still leaves one unresolved: that one is dropped, with a notice.
        $store = FrontierStore::inMemory('s1');
        $now = 1000;
        $slept = [];
        $disc = new Discoverer($this->deferredSerp([
            ['links' => ['https://b.test/list'], 'pending' => true, 'retry_after' => 5, 'unresolved' => 2],
            ['links' => ['https://c.test/list'], 'pending' => true, 'retry_after' => 5, 'unresolved' => 1],
        ]), $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));
        $disc->useClock(static function () use (&$now): int { return $now; }, static function (int $s) use (&$now, &$slept): void { $slept[] = $s; $now += $s; });

        $this->harvest($disc, ['q'], $store, budget: ['max_iterations' => 1]);

        $this->assertSame(['search:q', 'read:https://a.test/list', 'resolve:q', 'read:https://b.test/list', 'resolve:q'], $this->log,
            'the round does not wait for the retry; the pass end does');
        $this->assertSame([5], $slept);
        $this->assertSame(Cursor::OPEN, self::states($store)['https://c.test/list'] ?? null, 'the retried link joins the frontier for the next pass');
        $this->assertSame(['1 result link of the search "q" did not resolve and was left out'],
            array_column(array_filter($disc->notices, static fn($n) => $n['stage'] === 'search'), 'message'));
    }

    public function test_a_halted_pass_does_not_retry_unresolved_links(): void
    {
        $store = FrontierStore::inMemory('s1');
        $disc = new Discoverer($this->deferredSerp([['links' => [], 'pending' => true, 'retry_after' => 5, 'unresolved' => 1]]),
            $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));
        $disc->useClock(static fn(): int => 1000, static function (int $s): void { throw new \LogicException('no wait after a halt'); });
        $config = JobConfig::fromArray([
            'objective' => 'Find things',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 1, 'target_rows' => 0, 'plateau_tolerance_pct' => 100],
        ]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new CampaignEvaluator($this->evaluator(), 'm'),
            new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFrontierStore($store);
        $resolves = 0;
        $orch->haltWhen(function () use (&$resolves): bool {
            $resolves = count(array_filter($this->log, static fn($e) => str_starts_with($e, 'resolve:')));
            return $resolves >= 1;
        });

        $orch->run(Plan::fromArray(['seed_queries' => ['q']]), 'job');

        $this->assertSame(1, $resolves, 'resolved once in the round, never retried after the halt');
    }

    /**
     * A clocked pass with the default limits (no max_iterations): every read takes 10 seconds and
     * the pass has $seconds. Optionally the stored rows to gap fill (each fill read takes 10s too).
     *
     * @return array{0: RunSummary, 1: list<array{0:string,1:int}>} the summary and [what, at] for reads and fills
     */
    private function clockedPass(int $seconds, ?ArrayFillStore $fill = null): array
    {
        $now = 0;
        $timeline = [];
        $reader = new FakePageReader(function (string $url) use (&$now, &$timeline): array {
            $timeline[] = ['read', $now];
            $now += 10;
            return FakePageReader::page([['name' => 'Entry ' . md5($url)]], 'recipe', 'listing');
        });
        $disc = new Discoverer($this->serp([]), $reader, $this->pager(10000));
        $config = JobConfig::fromArray([
            'objective' => 'Find things',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 100000, 'plateau_tolerance_pct' => 100],
        ]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new CampaignEvaluator($this->evaluator(), 'm'),
            new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFrontierStore(FrontierStore::inMemory('s1'));
        if ($fill !== null) {
            $orch->useFillStore($fill);
            $orch->useGapFiller(new GapFiller(new FakePageReader(function (string $url) use (&$now, &$timeline): array {
                $timeline[] = ['fill', $now];
                $now += 10;
                return FakePageReader::page([['name' => 'Row', 'phone' => '+442079460018']], 'markdown-llm', 'detail');
            })));
        }
        $summary = $orch->run(Plan::fromArray(['seed_queries' => ['https://dir.test/list']]), 'job', $seconds, static function () use (&$now): int { return $now; });
        return [$summary, $timeline];
    }

    public function test_a_pass_with_the_default_limits_runs_until_its_deadline_while_there_is_work(): void
    {
        // One host, 2 pages a round: the old default of 12 rounds ended the pass after 24 reads
        // (240s of a 400s pass). The default round cap is now a safety net only.
        [$summary, $timeline] = $this->clockedPass(400);

        $this->assertSame('deadline', $summary->stopReason);
        $this->assertGreaterThan(24, count($timeline));
        $this->assertGreaterThan(12, count($summary->iterations));
        $this->assertSame(JobConfig::DEFAULT_MAX_ITERATIONS, 60);
    }

    public function test_the_last_tenth_of_the_pass_is_kept_for_the_closing_gap_fill(): void
    {
        // 30 stored rows with an empty phone and a detail page each. Discovery stops at 90% of
        // the pass's 400s (360s); the closing fill reads in the reserved time.
        $rows = [];
        foreach (range(1, 30) as $i) {
            $rows[] = new DatasetRow("r{$i}", 'ds', 1, ['name' => "Row {$i}"], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list', 'detail_url' => "https://dir.test/p/{$i}"],
                [], 50, 'pending', null, "r{$i}", sources: [['host' => 'dir.test', 'url' => 'https://dir.test/list', 'at' => '2026-11-12T10:00:00Z', 'detail_url' => "https://dir.test/p/{$i}"]]);
        }
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];

        [$summary, $timeline] = $this->clockedPass(400, new ArrayFillStore($schema, $rows));

        $this->assertSame('deadline', $summary->stopReason);
        $reads = array_column(array_filter($timeline, static fn($e) => $e[0] === 'read'), 1);
        $this->assertLessThan(360, max($reads), 'no discovery read starts in the reserved tenth');
        $late = array_filter($timeline, static fn($e) => $e[0] === 'fill' && $e[1] >= 360);
        $this->assertNotEmpty($late, 'the closing fill reads in the reserved tenth');
        $this->assertLessThan(400, max(array_column($timeline, 1)), 'nothing starts after the deadline');
    }

    public function test_failed_searches_do_not_use_up_the_round_and_queued_queries_still_run(): void
    {
        // 4 searches fail, 10 more are queued and nothing has a listing: the failures don't
        // count toward queries_per_round, and the pass goes on with the queued queries instead
        // of stopping with nothing to read.
        $log = &$this->log;
        $serp = new class($log) implements SerpProvider {
            public function __construct(private array &$log) {}
            public function search(string $query, array $opts = []): array
            {
                $this->log[] = 'search:' . $query;
                if (in_array($query, ['q1', 'q2', 'q3', 'q4'], true)) { throw new \RuntimeException('SERP down'); }
                return [];
            }
        };
        $disc = new Discoverer($serp, $this->reader([]), $this->pager(1));
        $seeds = array_map(static fn($i) => "q{$i}", range(1, 14));

        $this->harvest($disc, $seeds, FrontierStore::inMemory('s1'));

        $searched = array_values(array_filter($this->log, static fn($e) => str_starts_with($e, 'search:')));
        $this->assertSame(array_map(static fn($q) => 'search:' . $q, $seeds), $searched, 'every query ran, the failed ones once');
    }

    public function test_a_rate_limited_search_is_searched_again_within_the_pass_and_never_counted_as_failed(): void
    {
        // The account was rate-limited (the transport waited out its cooldown): the query is not
        // lost for the pass, nor does a rate limit move it toward being blocked.
        $log = &$this->log;
        $serp = new class($log) implements SerpProvider {
            private int $calls = 0;
            public function __construct(private array &$log) {}
            public function search(string $query, array $opts = []): array
            {
                $this->log[] = 'search:' . $query;
                if ($query === 'busy' && $this->calls++ < 1) { throw new \RuntimeException('Ujeebu /serp returned HTTP 429: {"message":"API rate limit exceeded"}'); }
                if ($query === 'always') { throw new \RuntimeException('Ujeebu /serp returned HTTP 429: {"message":"API rate limit exceeded"}'); }
                return $query === 'busy' ? [['link' => 'https://dir.test/list', 'title' => 'x']] : [];
            }
        };
        $disc = new Discoverer($serp, $this->reader(['https://dir.test/list' => ['A', 'B']]), $this->pager(1));
        $store = FrontierStore::inMemory('s1');

        $summary = $this->harvest($disc, ['busy', 'always'], $store);

        $searched = array_values(array_filter($this->log, static fn($e) => str_starts_with($e, 'search:')));
        $this->assertSame(2, count(array_keys($searched, 'search:busy')), 'searched again after the rate limit');
        $this->assertSame(1 + Discoverer::RATE_LIMIT_RETRIES, count(array_keys($searched, 'search:always')), 'bounded: then it waits for the next pass');
        $this->assertSame(2, $summary->totalRows);
        $always = array_values(array_filter($store->load()->all(), static fn(Cursor $c) => $c->value === 'always'))[0];
        $this->assertSame([Cursor::OPEN, 0], [$always->state, $always->failures], 'open for the next pass, never a failure toward blocking');
    }

    public function test_listing_reads_are_told_what_one_row_of_the_search_is(): void
    {
        $reader = $this->reader(['https://dir.test/list' => ['A']]);
        $disc = new Discoverer($this->serp([]), $reader, $this->pager(1));
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'sources' => ['entity_type' => 'channel'], 'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => 0]]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        (new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            new CampaignEvaluator($this->evaluator(), 'm'), new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config))
            ->run(Plan::fromArray(['seed_queries' => ['https://dir.test/list']]), 'job');

        $this->assertSame('channel', $reader->calls[0]['hints']['entity'] ?? null);
    }

    public function test_the_pages_a_list_of_another_kind_hands_on_are_followed_and_read_for_the_entity(): void
    {
        $reader = new FakePageReader(static function (string $url): array {
            if ($url === 'https://dir.test/list') {
                return ['follow' => ['https://dir.test/item/1', 'https://dir.test/item/2']] + FakePageReader::page([], 'recipe', 'listing');
            }
            return FakePageReader::page([['name' => 'Owner of ' . basename($url)]], 'markdown-llm', 'detail');
        });
        $disc = new Discoverer($this->serp([]), $reader, $this->pager(1));
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'sources' => ['entity_type' => 'owner'], 'budget' => ['max_credits' => 1000, 'max_iterations' => 4, 'target_rows' => 0]]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $sink = new InMemoryRowSink();
        (new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge((new FakeLlm())->pushExtract(['verdicts' => []]), 'm'),
            new RowEnricher($scrape, 'off'), new CampaignEvaluator($this->evaluator(), 'm'), $sink, new ArrayRunRecorder(), new CostMeter(), $config))
            ->run(Plan::fromArray(['seed_queries' => ['https://dir.test/list']]), 'job');

        $followed = array_values(array_filter($reader->calls, static fn(array $c): bool => str_contains($c['url'], '/item/')));
        $this->assertSame(['record', 'record'], array_column($followed, 'mode'), 'each followed page is read as one record');
        $this->assertSame('owner', $followed[0]['hints']['entity'] ?? null);
        $names = array_map(static fn($r) => $r->data['name'] ?? '', $sink->rows);
        sort($names);
        $this->assertSame(['Owner of 1', 'Owner of 2'], array_values($names));
    }

    public function test_documents_the_pass_could_not_read_are_counted_by_type_and_said(): void
    {
        $reader = new FakePageReader(static function (string $url): array {
            if (str_ends_with($url, '.pdf') || str_ends_with($url, '.docx')) { throw new \RuntimeException('Ujeebu /markdown returned HTTP 400: The URL could not be fetched'); }
            return FakePageReader::page([['name' => 'A'], ['name' => 'B']]);
        });
        $disc = new Discoverer($this->serp([]), $reader, $this->pager(1));
        $activity = [];
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 3, 'target_rows' => 0]]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            new CampaignEvaluator($this->evaluator(), 'm'), new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->onActivity(function (array $a) use (&$activity): void { $activity[] = (string) ($a['activity'] ?? ''); });

        $summary = $orch->run(Plan::fromArray(['seed_queries' => ['https://dir.test/list', 'https://docs.test/report.pdf', 'https://docs.test/brief.docx']]), 'job');

        $this->assertSame(['pdf' => ['links' => 1, 'rows' => 0], 'doc' => ['links' => 1, 'rows' => 0]], $summary->retrospective['unread_documents'] ?? null);
        $this->assertContains("Skipped 1 PDF and 1 Word file this search can't read yet", $activity);
    }

    public function test_a_search_over_several_locations_searches_each_of_them(): void
    {
        $asked = new \ArrayObject();
        $serp = new class($asked) implements SerpProvider {
            public function __construct(private \ArrayObject $asked) {}
            public function search(string $query, array $opts = []): array
            {
                $this->asked->append([$query, $opts['location'] ?? null]);
                return [['link' => 'https://dir-' . strtolower(substr((string) ($opts['location'] ?? 'x'), 0, 2)) . '.test/list', 'title' => 't']];
            }
        };
        $disc = new Discoverer($serp, $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'sources' => ['serp_location' => ['United States', 'United Kingdom']], 'budget' => ['max_credits' => 1000, 'max_iterations' => 3, 'target_rows' => 0]]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        (new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            new CampaignEvaluator($this->evaluator(), 'm'), new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config))
            ->run(Plan::fromArray(['seed_queries' => ['phones']]), 'job');

        $this->assertSame([['phones', 'United States'], ['phones', 'United Kingdom']], $asked->getArrayCopy(), 'never "Array"');
    }

    public function test_a_platform_the_search_names_is_read_as_a_source(): void
    {
        // Social and video platforms are never sources, unless the search is about one of them.
        $links = ['q' => ['https://www.youtube.com/channel/abc', 'https://www.instagram.com/someone']];
        $run = function (string $objective) use ($links): array {
            $this->log = [];
            $disc = new Discoverer($this->serp($links), $this->reader(static fn(string $u) => ['Entry ' . md5($u)]), $this->pager(1));
            $config = JobConfig::fromArray(['objective' => $objective, 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
                'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => 0]]);
            $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
            (new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                new CampaignEvaluator($this->evaluator(), 'm'), new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config))
                ->run(Plan::fromArray(['seed_queries' => ['q']]), 'job');
            return $this->reads();
        };

        $this->assertSame(['https://www.youtube.com/channel/abc'], $run('YouTube channels about cooking'));
        $this->assertSame([], $run('Cooking schools in Lyon'));
    }

    public function test_a_page_of_one_entry_is_that_entry_when_the_search_says_what_one_row_is(): void
    {
        $run = function (array $sources): int {
            $reader = new FakePageReader(static fn(): array => FakePageReader::page([['name' => 'Kitchen Lab']], 'markdown-llm', null));
            $disc = new Discoverer($this->serp(['q' => ['https://videos.example/channel/kitchen-lab']]), $reader, $this->pager(1));
            $config = JobConfig::fromArray(['objective' => 'Find channels', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
                'sources' => $sources, 'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => 0]]);
            $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
            $sink = new InMemoryRowSink();
            (new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge((new FakeLlm())->pushExtract(['verdicts' => []]), 'm'),
                new RowEnricher($scrape, 'off'), new CampaignEvaluator($this->evaluator(), 'm'), $sink, new ArrayRunRecorder(), new CostMeter(), $config))
                ->run(Plan::fromArray(['seed_queries' => ['q']]), 'job');
            return count($sink->rows);
        };

        $this->assertSame(1, $run(['entity_type' => 'channel']), "the entity's own page");
        $this->assertSame(0, $run([]), 'unsaid: a page of one entry is no listing, as before');
    }

    public function test_a_pass_that_read_no_page_says_why(): void
    {
        $run = function (array $links): array {
            $disc = new Discoverer($this->serp($links), $this->reader([]), $this->pager(1));
            $activity = [];
            $config = JobConfig::fromArray(['objective' => 'Find shops', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
                'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => 0]]);
            $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
            $orch = new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                new CampaignEvaluator($this->evaluator(), 'm'), new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
            $orch->onActivity(function (array $a) use (&$activity): void { $activity[] = (string) ($a['activity'] ?? ''); });
            $summary = $orch->run(Plan::fromArray(['seed_queries' => ['q1', 'q2']]), 'job');
            return [$summary->retrospective['zero_pages'] ?? null, $activity];
        };

        [$why, $activity] = $run(['q1' => ['https://www.instagram.com/a', 'https://www.tiktok.com/b'], 'q2' => []]);
        $this->assertSame('The 2 searches returned 2 results, none of them readable: 2 are on sites never read as sources (social and video platforms)', $why);
        $this->assertContains($why, $activity);
        [$why] = $run([]);
        $this->assertSame('None of the 2 searches returned a result to read', $why);
    }

    public function test_a_pass_that_met_its_target_from_the_searches_own_records_says_nothing_was_unreadable(): void
    {
        // A self-hosted install's bike shops in Utrecht: 8 rows from Maps places met the row target, and the bell said "The
        // search returned 20 results, none of them readable" beside them.
        $tally = ['searches' => 1, 'results' => 20, 'listings' => 0, 'not_sources' => 0, 'off_limits' => 0];
        $this->assertNull(CampaignOrchestrator::zeroPagesReason($tally, 'target_rows', 8), 'its target met: reading none did not matter');
        // Short of its target, the rows from those records: what its read for more skipped, tied to that read.
        $this->assertSame('No page was read for more rows: of the 20 results the search returned, 20 were already read or left out as sources that gave nothing',
            CampaignOrchestrator::zeroPagesReason($tally, 'complete', 5));
        // No row at all: as before.
        $this->assertSame('The search returned 20 results, none of them readable: 20 were already read or left out as sources that gave nothing',
            CampaignOrchestrator::zeroPagesReason($tally, 'complete', 0));
    }

    public function test_query_cursor_expands_once(): void
    {
        $disc = new Discoverer($this->serp(['q' => ['https://dir.test/list']]), $this->reader(['https://dir.test/list' => ['A', 'B']]), $this->pager(1));
        $store = FrontierStore::inMemory('s1');

        $this->harvest($disc, ['q'], $store);
        $this->harvest($disc, ['q'], $store);   // the next pass of the same search

        $this->assertSame(['search:q'], array_values(array_filter($this->log, static fn($e) => str_starts_with($e, 'search:'))),
            'the query is searched once; its listing carries on in the frontier');
        $this->assertSame(['https://dir.test/list'], $this->reads(), 'the exhausted listing is not read again in the same search');
        $this->assertSame(Cursor::EXHAUSTED, self::states($store)['q']);
    }

    public function test_frontier_survives_interruption_and_resumes(): void
    {
        $names = static fn(string $u) => preg_match('/page=(\d+)/', $u, $m) ? ["P{$m[1]} a", "P{$m[1]} b"] : ['P1 a', 'P1 b'];
        $store = FrontierStore::inMemory('s1');
        $sink = new InMemoryRowSink();
        // Round 1 reads pages 1-2; in round 2 the worker dies turning from page 3 to page 4.
        $killed = new Discoverer($this->serp([]), $this->reader($names), $this->pager(5, 4));
        try {
            $this->harvest($killed, ['https://dir.test/list'], $store, $sink);
            $this->fail('the kill propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame('worker killed', $e->getMessage());
        }
        $this->assertCount(6, $sink->rows, 'rows of pages 1-3 were saved before the kill');
        $this->log = [];

        // Resume: a new worker continues from the frontier, not from page 1.
        $summary = $this->harvest(new Discoverer($this->serp([]), $this->reader($names), $this->pager(5)), ['https://dir.test/list'], $store, $sink);

        $this->assertSame(['https://dir.test/list?page=3', 'https://dir.test/list?page=4', 'https://dir.test/list?page=5'], $this->reads());
        $this->assertCount(10, $sink->rows);
        $this->assertSame(4, $summary->totalRows, 'page 3 again adds nothing new; pages 4-5 add four');
        $this->assertSame(Cursor::EXHAUSTED, self::states($store)['https://dir.test/list']);
    }

    public function test_find_more_reopens_only_changed_exhausted(): void
    {
        $pages = [
            'https://a.test/list' => ['A1', 'A2'], 'https://a.test/list?page=2' => ['A3', 'A4'],
            'https://b.test/list' => ['B1', 'B2'], 'https://b.test/list?page=2' => ['B3', 'B4'],
        ];
        $seeds = ['https://a.test/list', 'https://b.test/list'];
        $first = FrontierStore::inMemory('s1');
        $this->harvest(new Discoverer($this->serp([]), $this->reader($pages), $this->pager(2)), $seeds, $first);
        $this->assertSame([Cursor::EXHAUSTED, Cursor::EXHAUSTED], array_values(self::states($first)));
        $this->log = [];

        // Find more: a new search. b's page 1 changed, a's did not.
        $pages['https://b.test/list'] = ['B1', 'B5'];
        $next = FrontierStore::inMemory('s2', $first->stored());
        $this->harvest(new Discoverer($this->serp([]), $this->reader($pages), $this->pager(2)), $seeds, $next);

        $this->assertSame(['https://a.test/list', 'https://b.test/list', 'https://b.test/list?page=2'], $this->reads(),
            'an unchanged source closes after page 1; a changed one is walked again');
        $this->assertSame(['https://a.test/list' => Cursor::EXHAUSTED, 'https://b.test/list' => Cursor::EXHAUSTED], self::states($next));
        $this->assertSame('s2', $next->stored()['search_id']);
    }

    public function test_plateau_only_after_breadth(): void
    {
        $links = ['https://dir.test/a', 'https://dir.test/b', 'https://dir.test/c'];
        $pages = static fn(bool $cKnown) => static function (string $u) use ($cKnown): array {
            $p = str_contains($u, 'page=2') ? '2' : '1';
            return match (true) {
                str_contains($u, '/a') => ["Known a{$p}"],
                str_contains($u, '/b') => ["Known b{$p}"],
                default => [($cKnown ? 'Known' : 'New') . " c{$p}"],
            };
        };
        // The sink's owner already holds every "Known" entity: those listings add nothing.
        $sink = static fn() => new CallbackRowSink(new InMemoryRowSink(), static fn(array $d) => str_starts_with($d['name'], 'Known') ? 'dropped' : 'inserted');

        // Round 1 reads a and b (the host's two pages): both dry, but c has not been read yet,
        // so the tolerance is not checked and nothing is closed for being dry.
        $store = FrontierStore::inMemory('s1');
        $summary = $this->harvest(new Discoverer($this->serp(['q' => $links]), $this->reader($pages(false)), $this->pager(2)), ['q'], $store, $sink(),
            budget: ['plateau_tolerance_pct' => 30, 'max_iterations' => 1]);

        $this->assertSame(['https://dir.test/a', 'https://dir.test/b'], $this->reads());
        $this->assertSame('max_iterations', $summary->stopReason, 'not a plateau: c is still unread');
        $states = self::states($store);
        $this->assertSame([Cursor::OPEN, Cursor::OPEN, Cursor::OPEN],
            [$states['https://dir.test/a'], $states['https://dir.test/b'], $states['https://dir.test/c']], 'dry cursors stay open');

        // The next pass reads c first (not yet started) and finds new entities.
        $this->log = [];
        $summary = $this->harvest(new Discoverer($this->serp(['q' => $links]), $this->reader($pages(false)), $this->pager(2)), ['q'], $store, $sink(),
            budget: ['plateau_tolerance_pct' => 30, 'max_iterations' => 1]);
        $this->assertSame('https://dir.test/c', $this->reads()[0]);
        $this->assertSame(1, $summary->totalRows);

        // Once every open cursor has been read, a dry round ends the pass.
        $this->log = [];
        $summary = $this->harvest(new Discoverer($this->serp(['q' => $links]), $this->reader($pages(true)), $this->pager(2)), ['q'], FrontierStore::inMemory('s1'), $sink(),
            budget: ['plateau_tolerance_pct' => 30]);
        $this->assertSame(['https://dir.test/a', 'https://dir.test/b', 'https://dir.test/c', 'https://dir.test/a?page=2'], $this->reads());
        $this->assertSame('unproductive_sources', $summary->stopReason);
        $this->assertSame(['planned' => 2, 'dry' => 2], array_intersect_key($summary->retrospective['seed_productivity'], ['planned' => 0, 'dry' => 0]));
    }

    public function test_evaluator_runs_when_frontier_empty(): void
    {
        $disc = new Discoverer(
            $this->serp(['follow up' => ['https://new.test/list']]),
            $this->reader(static fn(string $u) => [md5($u) . ' entry']),
            $this->pager(3),
        );
        $evaluator = $this->evaluator([
            ['diminishing_returns' => false, 'next_queries' => ['follow up']],
            ['diminishing_returns' => true, 'next_queries' => []],
        ]);

        $summary = $this->harvest($disc, ['https://dir.test/list'], FrontierStore::inMemory('s1'), evaluator: $evaluator);

        $this->assertSame([
            'read:https://dir.test/list', 'read:https://dir.test/list?page=2',   // round 1
            'read:https://dir.test/list?page=3',                                 // round 2: the listing ends
            'evaluate',                                                          // nothing open: new queries
            'search:follow up', 'read:https://new.test/list', 'read:https://new.test/list?page=2',
            'read:https://new.test/list?page=3',
            'evaluate',
        ], $this->log);
        $this->assertSame('no_moves', $summary->stopReason);
    }

    public function test_an_evaluator_query_already_known_ends_the_pass(): void
    {
        $disc = new Discoverer($this->serp([]), $this->reader(static fn(string $u) => [md5($u) . ' entry']), $this->pager(1));
        $evaluator = $this->evaluator([
            ['diminishing_returns' => false, 'next_queries' => ['https://dir.test/list']],
            ['diminishing_returns' => true, 'next_queries' => []],
        ]);

        $summary = $this->harvest($disc, ['https://dir.test/list'], FrontierStore::inMemory('s1'), evaluator: $evaluator);

        $this->assertSame(['read:https://dir.test/list', 'evaluate'], $this->log, 'the evaluator runs once: nothing new joined');
        $this->assertSame('no_moves', $summary->stopReason);
    }

    public function test_a_read_error_keeps_the_cursor_open_and_pauses_its_host_for_the_pass(): void
    {
        $links = ['https://dir.test/a', 'https://dir.test/b', 'https://other.test/c'];
        $log = &$this->log;
        $reader = new FakePageReader(function (string $url) use (&$log) {
            $log[] = 'read:' . $url;
            return str_contains($url, '/a') ? new \RuntimeException('HTTP 503') : FakePageReader::page([['name' => md5($url)]]);
        });
        $store = FrontierStore::inMemory('s1');

        $this->harvest(new Discoverer($this->serp(['q' => $links]), $reader, $this->pager(1)), ['q'], $store);

        $this->assertSame(['https://dir.test/a', 'https://other.test/c'], $this->reads(), 'b waits: its host failed this pass');
        $this->assertSame([Cursor::OPEN, 1, 'HTTP 503', 0], self::cursorFacts($store, 'https://dir.test/a'), 'a is tried again next pass');
        $this->assertSame(Cursor::OPEN, self::states($store)['https://dir.test/b']);
    }

    public function test_a_serp_outage_leaves_the_queries_open_for_the_next_pass(): void
    {
        $down = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array { throw new \RuntimeException('HTTP 502'); }
        };
        $store = FrontierStore::inMemory('s1');
        $summary = $this->harvest(new Discoverer($down, $this->reader([]), $this->pager(1)), ['q1', 'q2'], $store);

        $this->assertSame([Cursor::OPEN, 1, 'HTTP 502', 0], self::cursorFacts($store, 'q1'));
        $this->assertSame(Cursor::OPEN, self::states($store)['q2']);
        $this->assertNotSame('unproductive_sources', $summary->stopReason, 'an outage is not a plateau');

        // The search provider is back: the next pass searches both.
        $this->harvest(new Discoverer($this->serp(['q1' => ['https://dir.test/a']]), $this->reader(['https://dir.test/a' => ['A1', 'A2']]), $this->pager(1)), ['q1', 'q2'], $store);
        $this->assertSame([Cursor::EXHAUSTED, Cursor::EXHAUSTED], [self::states($store)['q1'], self::states($store)['q2']]);
        $this->assertSame(0, self::cursorFacts($store, 'q1')[1], 'a successful search resets the failure count');
    }

    public function test_three_failures_in_a_row_block_a_cursor_and_a_success_resets_the_count(): void
    {
        $failing = fn() => new Discoverer($this->serp([]), new FakePageReader(static fn() => new \RuntimeException('timeout')), $this->pager(3));
        $working = fn() => new Discoverer($this->serp([]), $this->reader(static fn(string $u) => [md5($u)]), $this->pager(3));
        $seed = ['https://dir.test/list'];
        $store = FrontierStore::inMemory('s1');

        $this->harvest($failing(), $seed, $store);
        $this->harvest($failing(), $seed, $store);
        $this->assertSame([Cursor::OPEN, 2], array_slice(self::cursorFacts($store, $seed[0]), 0, 2));
        $this->harvest($working(), $seed, $store, budget: ['max_iterations' => 1]);
        $this->assertSame([Cursor::OPEN, 0], array_slice(self::cursorFacts($store, $seed[0]), 0, 2), 'a successful read resets the count');

        foreach (range(1, 3) as $_) { $this->harvest($failing(), $seed, $store); }
        $this->assertSame([Cursor::BLOCKED, 3, 'timeout', 2], self::cursorFacts($store, $seed[0]), 'blocked after three failures in a row; it keeps its place');

        // Find more (a new search) gives it another try.
        $next = FrontierStore::inMemory('s2', $store->stored());
        $this->log = [];
        $this->harvest($working(), $seed, $next, budget: ['max_iterations' => 1]);
        $this->assertSame(['https://dir.test/list?page=3'], $this->reads());
    }

    public function test_the_evaluator_runs_once_when_nothing_can_be_read(): void
    {
        // The seed's host fails, and so does every search: nothing can be read this pass.
        $down = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array { throw new \RuntimeException('HTTP 502'); }
        };
        $disc = new Discoverer($down, new FakePageReader(static fn() => new \RuntimeException('HTTP 503')), $this->pager(1));
        $evaluator = $this->evaluator([
            ['diminishing_returns' => false, 'next_queries' => ['follow up']],
            ['diminishing_returns' => false, 'next_queries' => ['another one']],
        ]);

        $summary = $this->harvest($disc, ['https://dir.test/list'], FrontierStore::inMemory('s1'), evaluator: $evaluator);

        $this->assertCount(1, array_filter($this->log, static fn($e) => $e === 'evaluate'), 'one evaluator call');
        $this->assertSame('no_moves', $summary->stopReason);
    }

    public function test_a_halted_pass_leaves_the_frontier_as_it_was_before_the_halted_page(): void
    {
        $names = static fn(string $u) => preg_match('/page=(\d+)/', $u, $m) ? ["P{$m[1]} a", "P{$m[1]} b"] : ['P1 a', 'P1 b'];
        // The owner halts the run (a cancel) while page 3 is saved.
        $sink = new CallbackRowSink(new InMemoryRowSink(), static fn(array $d) => str_starts_with($d['name'], 'P3') ? 'halted' : 'inserted');
        $store = FrontierStore::inMemory('s1');

        $summary = $this->harvest(new Discoverer($this->serp([]), $this->reader($names), $this->pager(5)), ['https://dir.test/list'], $store, $sink);

        $this->assertSame('halted', $summary->stopReason);
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2', 'https://dir.test/list?page=3'], $this->reads(), 'nothing after the halted page');
        $c = $store->stored()['cursors'][0];
        $this->assertSame([Cursor::OPEN, 3, 'https://dir.test/list?page=3', 2], [$c['state'], $c['page'], $c['next'], $c['pages_read']],
            'the cursor still stands on page 3: the next pass reads it again');
    }

    public function test_a_halt_probe_stops_the_pass_before_the_next_page(): void
    {
        $stop = false;
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 10, 'target_rows' => 0]]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $sink = new CallbackRowSink(new InMemoryRowSink(), static function () use (&$stop): string { $stop = true; return 'inserted'; });
        $orch = new CampaignOrchestrator(new Discoverer($this->serp([]), $this->reader(static fn(string $u) => [md5($u)]), $this->pager(5)),
            new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            new CampaignEvaluator($this->evaluator(), 'm'), $sink, new ArrayRunRecorder(), new CostMeter(), $config);
        $store = FrontierStore::inMemory('s1');
        $orch->useFrontierStore($store);
        $orch->haltWhen(static function () use (&$stop): bool { return $stop; });

        $summary = $orch->run(Plan::fromArray(['seed_queries' => ['https://dir.test/list']]), 'job');

        $this->assertSame('halted', $summary->stopReason);
        $this->assertSame(['https://dir.test/list'], $this->reads(), 'the walk stops before page 2');
        $this->assertSame(1, $store->stored()['cursors'][0]['page'], 'the frontier keeps its state from before the halt');
    }

    /** @return array{0:string,1:int,2:?string,3:int} state, failures, last error, pages read */
    private static function cursorFacts(FrontierStore $store, string $value): array
    {
        foreach ($store->stored()['cursors'] ?? [] as $c) {
            if ($c['value'] === $value) { return [$c['state'], $c['failures'], $c['last_error'], $c['pages_read']]; }
        }
        throw new \RuntimeException("no cursor {$value}");
    }

    public function test_a_cursor_is_dead_after_two_pages_that_add_nothing(): void
    {
        // The listing goes on (new entries for the source) but every entity is already stored.
        $sink = new CallbackRowSink(new InMemoryRowSink(), static fn() => 'dropped');
        $store = FrontierStore::inMemory('s1');
        $disc = new Discoverer($this->serp([]), $this->reader(static fn(string $u) => ['Known ' . md5($u)]), $this->pager(5));

        $this->harvest($disc, ['https://dir.test/list'], $store, $sink, budget: ['max_iterations' => 3]);

        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2'], $this->reads());
        $this->assertSame(Cursor::DEAD, self::states($store)['https://dir.test/list']);
    }
}
