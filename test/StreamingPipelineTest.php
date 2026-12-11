<?php
namespace App\Test;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\HarvesterFactory;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Lib\Harvester\Row;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\Store\ArrayRunRecorder;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Store\RowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * Streaming per page: candidates flow from each listing page straight through the
 * orchestrator's pipeline into the sink, so an interrupted walk keeps what it found;
 * enrichment respects the deadline; max_pages is wired; provider errors are visible.
 */
final class StreamingPipelineTest extends TestCase
{
    /** Shared ordered call log: "extract:N", "upsert:<name>", "scrape:<url>". */
    private \ArrayObject $log;

    protected function setUp(): void
    {
        $this->log = new \ArrayObject();
    }

    /** Page reader: page N of dir.test/list yields two fresh rows named "A<N>", "B<N>". */
    private function extractor(bool $withPhone = true, bool $withUrl = false): FakePageReader
    {
        $log = $this->log;
        return new FakePageReader(static function (string $url) use ($log, $withPhone, $withUrl): array {
            $page = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            $log->append("extract:$page");
            $rows = [];
            foreach (['A', 'B'] as $i => $p) {
                $r = ['name' => "$p$page Clinic"];
                if ($withPhone) { $r['phone'] = sprintf('+1512555%02d%02d', $page, $i); }
                if ($withUrl)   { $r['url'] = "https://dir.test/detail/$p$page"; }
                $rows[] = $r;
            }
            return FakePageReader::page($rows, 'recipe', 'listing');
        });
    }

    /** Paginator: ?page=N+1 up to $last pages. Optionally throws when asked for page $throwAt. */
    private function paginator(int $last, ?int $throwAt = null): Paginator
    {
        return new class($last, $throwAt) implements Paginator {
            public function __construct(private int $last, private ?int $throwAt) {}
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string
            {
                $next = $currentPage + 1;
                if ($this->throwAt !== null && $next === $this->throwAt) {
                    throw new \RuntimeException('worker killed');
                }
                return $next > $this->last ? null : 'https://dir.test/list?page=' . $next;
            }
        };
    }

    private function sink(): RowSink
    {
        return new class($this->log) implements RowSink {
            public InMemoryRowSink $inner;
            public function __construct(private \ArrayObject $log) { $this->inner = new InMemoryRowSink(); }
            public function upsert(Row $row, ?int $runId): string
            {
                $r = $this->inner->upsert($row, $runId);
                if ($r === 'inserted') { $this->log->append('upsert:' . ($row->data['name'] ?? '')); }
                return $r;
            }
            public function isExcluded(string $dedupKey): bool { return $this->inner->isExcluded($dedupKey); }
            public function exists(string $dedupKey): bool { return $this->inner->exists($dedupKey); }
            public function countForRun(int $runId): int { return $this->inner->countForRun($runId); }
        };
    }

    private function scraper(): ScrapeProvider
    {
        return new class($this->log) implements ScrapeProvider {
            public function __construct(private \ArrayObject $log) {}
            public function fetch(string $url, array $opts = []): string
            {
                $this->log->append("scrape:$url");
                return '<a href="tel:+15125550999">call</a>';
            }
        };
    }

    private function serp(?\Throwable $throw = null): SerpProvider
    {
        return new class($throw) implements SerpProvider {
            public function __construct(private ?\Throwable $throw) {}
            public function search(string $query, array $opts = []): array
            {
                if ($this->throw !== null) { throw $this->throw; }
                return [['link' => 'https://dir.test/list']];
            }
        };
    }

    private function config(bool $phoneRequired = false): JobConfig
    {
        return JobConfig::fromArray([
            'objective' => 'Find clinics',
            'schema' => [
                ['name' => 'name',  'type' => 'string', 'required' => true, 'priority' => 'high'],
                ['name' => 'phone', 'type' => 'phone',  'required' => $phoneRequired, 'priority' => 'high', 'role' => 'contact'],
                ['name' => 'url',   'type' => 'string', 'required' => false, 'priority' => 'low'],
            ],
            'dedup_key' => ['name'],
            // Rounds read a host two pages at a time: enough rounds to walk a whole listing.
            'budget' => ['max_credits' => 100000, 'max_iterations' => 10, 'target_rows' => 0],
        ]);
    }

    private function orchestrator(Discoverer $disc, RowSink $sink, JobConfig $config): CampaignOrchestrator
    {
        return new CampaignOrchestrator(
            $disc,
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'haiku'),
            new RowEnricher($this->scraper()),
            new CampaignEvaluator(new FakeLlm(), 'sonnet'),
            $sink,
            new ArrayRunRecorder(),
            new CostMeter(),
            $config,
        );
    }

    private function plan(string $seed = 'https://dir.test/list'): Plan
    {
        return Plan::fromArray(['discovery_mode' => 'search', 'seed_queries' => [$seed], 'estimated_credits' => 10]);
    }

    /** Clock that advances one tick per extractor call. */
    private function clock(): callable
    {
        return fn(): int => 100 + count(array_filter($this->log->getArrayCopy(), static fn($e) => str_starts_with($e, 'extract:')));
    }

    public function test_rows_of_a_page_reach_the_sink_before_the_next_page_is_fetched(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(), $this->extractor(), $this->paginator(3));
        $this->orchestrator($disc, $sink, $this->config())->run($this->plan(), 'job');

        $this->assertSame([
            'extract:1', 'upsert:A1 Clinic', 'upsert:B1 Clinic',
            'extract:2', 'upsert:A2 Clinic', 'upsert:B2 Clinic',
            'extract:3', 'upsert:A3 Clinic', 'upsert:B3 Clinic',
        ], $this->log->getArrayCopy());
    }

    /**
     * Activity always says what the pass is doing now (2026-12-10: the log looked frozen for up to a minute while a page was
     * read): a "started" event when a page's read begins, before its result line.
     */
    public function test_each_page_says_it_started_before_its_result(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(), $this->extractor(), $this->paginator(2));
        $o = $this->orchestrator($disc, $sink, $this->config());
        $events = [];
        $o->onActivity(function (array $a) use (&$events): void { $events[] = [(string) ($a['type'] ?? 'progress'), (string) $a['activity']]; });
        $o->run($this->plan(), 'job');
        $pages = array_values(array_filter($events, static fn(array $e): bool => preg_match('/^(Reading page \d of dir\.test|Page \d of dir\.test)/', $e[1]) === 1));
        $this->assertSame([
            ['started', 'Reading page 1 of dir.test'], ['progress', 'Page 1 of dir.test: 2 new'],
            ['started', 'Reading page 2 of dir.test'], ['progress', 'Page 2 of dir.test: 2 new'],
        ], $pages);
    }

    public function test_interrupted_walk_has_already_saved_pages_one_to_three(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(), $this->extractor(), $this->paginator(6));
        $persistedWhenStopped = null;
        $clock = $this->clock();
        // Discovery's deadline (90% of the pass's time; the rest is kept for the closing fill)
        // trips once page 3 has been fetched: pass deadline 104 from clock 100 → 103.
        $spy = function () use ($clock, $sink, &$persistedWhenStopped): int {
            $t = $clock();
            if ($t >= 103 && $persistedWhenStopped === null) {
                $persistedWhenStopped = count($sink->inner->rows);
            }
            return $t;
        };

        $summary = $this->orchestrator($disc, $sink, $this->config())->run($this->plan(), 'job', 104, $spy);

        $this->assertSame('deadline', $summary->stopReason);
        $this->assertSame(6, $summary->totalRows, 'pages 1-3 saved, pages 4-6 never fetched');
        $this->assertCount(6, $sink->inner->rows);
        $this->assertNotContains('extract:4', $this->log->getArrayCopy());
        $this->assertGreaterThanOrEqual(4, (int) $persistedWhenStopped,
            'pages 1-2 were already in the sink when the deadline tripped');
    }

    public function test_a_killed_walk_keeps_rows_already_streamed(): void
    {
        $sink = $this->sink();
        // The worker "dies" while turning to page 4 (an uncaught throw out of the walk).
        $disc = new Discoverer($this->serp(), $this->extractor(), $this->paginator(6, 4));
        try {
            $this->orchestrator($disc, $sink, $this->config())->run($this->plan(), 'job');
            $this->fail('expected the simulated kill to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('worker killed', $e->getMessage());
        }
        $this->assertCount(6, $sink->inner->rows, 'rows of pages 1-3 were persisted before the kill');
    }

    public function test_enrichment_is_skipped_once_the_deadline_has_passed(): void
    {
        $sink = $this->sink();
        // Rows carry a url but no phone (a contact field) → they would escalate to enrichment.
        $disc = new Discoverer($this->serp(), $this->extractor(false, true), $this->paginator(1));
        // Discovery's deadline 101 (pass deadline 102, its last 10% kept for the closing fill):
        // passes as soon as page 1 is fetched.
        $summary = $this->orchestrator($disc, $sink, $this->config())->run($this->plan(), 'job', 102, $this->clock());

        $this->assertSame(2, $summary->totalRows, 'rows saved un-enriched');
        $this->assertSame([], array_values(array_filter($this->log->getArrayCopy(), static fn($e) => str_starts_with($e, 'scrape:'))),
            'no enrichment fetch after the deadline');
        foreach ($sink->inner->rows as $row) {
            $this->assertEmpty($row->data['phone'] ?? null);
        }
    }

    public function test_unenriched_rows_missing_a_wanted_field_are_saved_incomplete_after_the_deadline(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(), $this->extractor(false, true), $this->paginator(1));
        $summary = $this->orchestrator($disc, $sink, $this->config(true))->run($this->plan(), 'job', 102, $this->clock());

        $this->assertSame(2, $summary->totalRows, 'only the name is needed to store a row: the phone is wanted');
        $this->assertNotContains('scrape:https://dir.test/detail/A1', $this->log->getArrayCopy());
    }

    public function test_enrichment_still_runs_when_time_remains(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(), $this->extractor(false, true), $this->paginator(1));
        $summary = $this->orchestrator($disc, $sink, $this->config())->run($this->plan(), 'job', 1000, $this->clock());

        $this->assertSame(2, $summary->totalRows);
        $this->assertContains('scrape:https://dir.test/detail/A1', $this->log->getArrayCopy());
    }

    public function test_configured_max_pages_caps_a_listing_walk(): void
    {
        $global = HarvesterConfig::fromArray(['pagination' => ['max_pages' => 3]]);
        $disc = HarvesterFactory::buildDiscoverer($global, $this->serp(), $this->extractor(), $this->paginator(20));
        $rows = $disc->discover(['https://dir.test/list']);

        $this->assertCount(6, $rows);
        $this->assertSame(['extract:1', 'extract:2', 'extract:3'], $this->log->getArrayCopy());
        $this->assertSame(10, HarvesterConfig::defaults()->paginationMaxPages(), 'shipped default from harvester.yml defaults');
    }

    public function test_seed_productivity_counts_rows_streamed_across_pages(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(), $this->extractor(), $this->paginator(3));
        $summary = $this->orchestrator($disc, $sink, $this->config())->run($this->plan(), 'job');

        $this->assertSame(6, array_sum(array_column($summary->iterations, 'new_rows')), 'the seed is credited with all six streamed rows');
        $this->assertSame([4, 2], array_slice(array_column($summary->iterations, 'new_rows'), 0, 2), 'two pages a round');
        $this->assertSame(0, $summary->retrospective['seed_productivity']['dry']);
    }

    public function test_serp_failure_is_emitted_as_an_error_event_and_kept_in_source_diagnostics(): void
    {
        $sink = $this->sink();
        $disc = new Discoverer($this->serp(new \RuntimeException("HTTP 400 Invalid value for 'search_type'")), $this->extractor(), $this->paginator(1));
        $orch = $this->orchestrator($disc, $sink, $this->config());
        $events = [];
        $orch->onActivity(function (array $a) use (&$events): void { $events[] = $a; });

        $summary = $orch->run($this->plan('dentists casablanca'), 'job');

        $errors = array_values(array_filter($events, static fn($a) => ($a['type'] ?? 'progress') === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame('search', $errors[0]['stage']);
        $this->assertSame("search failed for dentists casablanca: HTTP 400 Invalid value for 'search_type'", $errors[0]['activity']);
        $this->assertSame(
            ['stage' => 'search', 'error' => "HTTP 400 Invalid value for 'search_type'"],
            $summary->retrospective['source_diagnostics']['last_errors']['serp'] ?? null,
        );
    }

    public function test_extract_failure_is_emitted_per_host_with_a_truncated_message(): void
    {
        $sink = $this->sink();
        $failing = new FakePageReader(static fn(string $url) => new \RuntimeException('HTTP 503 ' . str_repeat('x', 400)));
        $disc = new Discoverer($this->serp(), $failing, $this->paginator(1));
        $orch = $this->orchestrator($disc, $sink, $this->config());
        $events = [];
        $orch->onActivity(function (array $a) use (&$events): void { $events[] = $a; });

        $summary = $orch->run($this->plan(), 'job');

        $errors = array_values(array_filter($events, static fn($a) => ($a['type'] ?? 'progress') === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame('discover', $errors[0]['stage']);
        $this->assertStringStartsWith('discover failed for dir.test: HTTP 503 xxx', $errors[0]['activity']);
        $this->assertLessThanOrEqual(260, mb_strlen($errors[0]['activity']), 'provider message truncated');
        $this->assertSame('discover', $summary->retrospective['source_diagnostics']['last_errors']['dir.test']['stage'] ?? null);
    }

    public function test_repeated_page_is_announced_in_the_run_activity(): void
    {
        $sink = $this->sink();
        $same = [['name' => 'A1 Clinic', 'phone' => '+15125550101'], ['name' => 'B1 Clinic', 'phone' => '+15125550102']];
        $reader = new FakePageReader([$same, $same, $same]);
        $disc = new Discoverer($this->serp(), $reader, $this->paginator(3));
        $orch = $this->orchestrator($disc, $sink, $this->config());
        $events = [];
        $orch->onActivity(function (array $a) use (&$events): void { $events[] = $a; });

        $orch->run($this->plan(), 'job');

        $this->assertCount(2, $reader->calls, 'page 3 never fetched');
        $this->assertContains('page repeated on dir.test, stopped', array_column($events, 'activity'));
    }
}
