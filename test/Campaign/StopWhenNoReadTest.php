<?php
namespace Test\Campaign;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The parked change stop_when_no_read: once a pass's AI budget is spent, a page without a recipe can no longer be read
 * (the reader answers llm_budget without fetching it). A web search then only buys results nothing can read, so it waits
 * for the next pass (its own budget); a search whose results are rows themselves (Maps, jobs) still runs, its rows read
 * without the AI. Once nothing it can still do is left, the pass ends (no_moves), said in the Log. Off, the pass goes on
 * buying web searches until its deadline, as the comparison study's P2 and P3 v2 runs did (325 and 345 credits, no row).
 */
final class StopWhenNoReadTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** @var list<string> what the pass did, in order: "web <query>", "maps <query>", "read <url>" */
    private array $log = [];
    /** @var list<string> */
    private array $said = [];
    /** @var list<Row> */
    private array $rows = [];

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    private function pass(int $tolerance = 30, bool $mapsDry = false): string
    {
        $this->log = $this->said = $this->rows = [];
        $log = &$this->log;
        $serp = new class($log, $mapsDry) implements SerpProvider {
            public function __construct(private array &$log, private bool $mapsDry) {}
            public function search(string $q, array $o = []): array
            {
                if (($o['search_type'] ?? '') === 'maps') {
                    $this->log[] = "maps $q";
                    if ($this->mapsDry) { return []; }
                    return [['title' => 'Agence Alpha', 'address' => '1 rue Test, Bordeaux', 'phone' => '+33556000001', 'cid' => 'a1', 'maps' => true, 'position' => 1],
                        ['title' => 'Agence Beta', 'address' => '2 rue Test, Bordeaux', 'phone' => '+33556000002', 'cid' => 'b2', 'maps' => true, 'position' => 2]];
                }
                $this->log[] = "web $q";
                $slug = preg_replace('/\W+/', '-', $q);
                return [['link' => "https://list-$slug.test/agences"], ['link' => "https://guide-$slug.test/top"]];
            }
        };
        // The pass's AI budget is spent: every page without a recipe answers llm_budget, unfetched.
        $reader = new FakePageReader(function (string $url) use (&$log): array {
            $log[] = "read $url";
            return ['entries' => [], 'via' => 'none', 'stopped' => 'llm_budget'];
        });
        $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scraper = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $rows = &$this->rows;
        $sink = new class($rows) implements RowSink {
            private InMemoryRowSink $inner;
            public function __construct(private array &$rows) { $this->inner = new InMemoryRowSink(); }
            public function upsert(Row $row, ?int $runId): string { $this->rows[] = $row; return $this->inner->upsert($row, $runId); }
            public function isExcluded(string $k): bool { return $this->inner->isExcluded($k); }
            public function exists(string $k): bool { return $this->inner->exists($k); }
            public function countForRun(int $r): int { return $this->inner->countForRun($r); }
        };
        $config = JobConfig::fromArray([
            'objective' => 'Web agencies in France with name, city and phone',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'address', 'type' => 'string', 'role' => 'contact'],
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ],
            'sources' => ['serp_location' => 'France', 'keep_incomplete' => true],
            'dedup_key' => ['name'],
            // A low plateau tolerance: the pages the spent budget left unread look like dry sources. They are no plateau
            // (unproductive_sources ends the whole search); the pass ends for the budget alone (no_moves), the next one reads on.
            'budget' => ['max_credits' => 1000, 'max_iterations' => 3, 'target_rows' => 0, 'plateau_tolerance_pct' => $tolerance],
        ]);
        $orch = new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scraper), new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config);
        $said = &$this->said;
        $orch->onActivity(static function (array $a) use (&$said): void { $said[] = (string) ($a['activity'] ?? ''); });
        $summary = $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'estimated_credits' => 1, 'seed_queries' => [
            'agence web paris', 'agence web lyon', 'agence web lille', 'agence web nantes',
            ['query' => 'agence web bordeaux', 'search_type' => 'maps'],
        ]]), 'job');
        return $summary->stopReason;
    }

    /** @return list<string> the web searches sent after the first page the spent budget refused */
    private function webAfterTheFirstRefusal(): array
    {
        $first = null;
        foreach ($this->log as $i => $e) { if (str_starts_with($e, 'read ')) { $first = $i; break; } }
        return $first === null ? [] : array_values(array_filter(array_slice($this->log, $first + 1), static fn(string $e): bool => str_starts_with($e, 'web ')));
    }

    public function test_on_a_pass_that_can_no_longer_read_sends_no_more_web_searches_and_ends(): void
    {
        putenv('SJ_PARKED_ON=stop_when_no_read');
        $stop = $this->pass();

        $this->assertSame([], $this->webAfterTheFirstRefusal(), 'no web search once a page could not be read for the budget');
        $this->assertContains('maps agence web bordeaux', $this->log, 'a search whose results are rows still runs');
        $this->assertNotEmpty(array_filter($this->rows, static fn(Row $r): bool => ($r->data['name'] ?? '') === 'Agence Alpha'), 'its rows are kept, read without the AI');
        $this->assertSame('no_moves', $stop);
        $line = array_values(array_filter($this->said, static fn(string $s): bool => str_contains($s, 'for the next pass')));
        $this->assertCount(1, $line, 'said once in the Log');
        $this->assertMatchesRegularExpression('/AI budget is spent.*\d+ web (search left waits|searches left wait) for the next pass/', $line[0]);
    }

    public function test_on_unread_pages_are_no_plateau_the_pass_ends_for_the_budget_alone(): void
    {
        putenv('SJ_PARKED_ON=stop_when_no_read');
        $this->assertSame('no_moves', $this->pass(1, true), 'never unproductive_sources while the pass cannot read');
        $this->assertSame([], $this->webAfterTheFirstRefusal());
    }

    public function test_off_the_pass_goes_on_buying_web_searches_it_cannot_read(): void
    {
        $this->pass();
        $this->assertNotSame([], $this->webAfterTheFirstRefusal(), 'as before: the searches go on after the budget is spent');
        $this->assertSame([], array_filter($this->said, static fn(string $s): bool => str_contains($s, 'for the next pass')));
    }
}
