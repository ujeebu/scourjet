<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, RowEnricher, RowNormalizer, RunSummary};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The parked budgeted_frontier, a pass end to end: its one round starts as many of the plan's searches as the credits left
 * for discovery cover (here a search costs 5 credits and its one listing 10), in the plan's order, and says once when they
 * do not cover them all. Off, the round starts engine.queries_per_round of them, as on release 63 (the frozen 3,000-credit
 * passes ran 4 to 16 of their 47 to 123 planned searches and spent at most 21% of their budget).
 */
final class BudgetedFrontierPassTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** @var list<string> the queries searched, in order */
    private array $searched = [];
    /** @var list<string> */
    private array $said = [];

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    private function pass(int $queries, int $maxCredits, int $pageCredits = 10, int $rounds = 1): RunSummary
    {
        $this->searched = $this->said = [];
        $meter = new CostMeter();
        $searched = &$this->searched;
        $serp = new class($searched, $meter) implements SerpProvider {
            public function __construct(private array &$searched, private CostMeter $meter) {}
            public function search(string $q, array $o = []): array
            {
                $this->searched[] = $q;
                $this->meter->record('ujeebu', 'serp', 5, 0.0);
                return [['link' => 'https://h' . count($this->searched) . '.test/list']];
            }
        };
        $reader = new FakePageReader(static function (string $url) use ($meter, $pageCredits): array {
            $meter->record('ujeebu', 'markdown', $pageCredits, 0.0);
            return FakePageReader::page([['name' => 'Entity of ' . (string) parse_url($url, PHP_URL_HOST)]]);
        });
        $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scraper = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $config = JobConfig::fromArray([
            'objective' => 'Entities with a name',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'sources' => ['keep_incomplete' => true],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => $maxCredits, 'max_iterations' => $rounds, 'target_rows' => 0],
        ]);
        $orch = new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scraper), new CampaignEvaluator(new FakeLlm(), 'm'),
            new InMemoryRowSink(), new ArrayRunRecorder(), $meter, $config);
        $said = &$this->said;
        $orch->onActivity(static function (array $a) use (&$said): void { $said[] = (string) ($a['activity'] ?? ''); });
        $plan = array_map(static fn(int $i): string => sprintf('q%02d', $i), range(1, $queries));
        return $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'estimated_credits' => 1, 'seed_queries' => $plan]), 'job');
    }

    /** @return list<string> q01 to q<n> */
    private static function first(int $n): array
    {
        return array_map(static fn(int $i): string => sprintf('q%02d', $i), range(1, $n));
    }

    /** @return list<string> what the Log said of the budget's share */
    private function budgetLines(): array
    {
        return array_values(array_filter($this->said, static fn(string $s): bool => str_starts_with($s, 'The budget left covers')));
    }

    public function test_on_a_plan_its_budget_covers_runs_every_search_in_rank_order(): void
    {
        putenv('SJ_PARKED_ON=budgeted_frontier');
        $summary = $this->pass(12, 100000);
        $this->assertSame(self::first(12), $summary->retrospective['tried_queries']);
        $this->assertSame(self::first(12), $this->searched);
        $this->assertSame([], $this->budgetLines(), 'the budget covers them all: nothing to say');
    }

    public function test_off_the_round_runs_four_new_searches_as_today(): void
    {
        $summary = $this->pass(12, 100000);
        $this->assertSame(self::first(4), $summary->retrospective['tried_queries']);
        $this->assertSame([], $this->budgetLines());
    }

    public function test_on_a_plan_its_budget_does_not_cover_runs_the_covered_ones_first_and_says_so_once(): void
    {
        putenv('SJ_PARKED_ON=budgeted_frontier');
        $summary = $this->pass(30, 1000);
        $this->assertSame(self::first(10), $summary->retrospective['tried_queries'], '600 of the 1000 credits are discovery\'s, at the prior 60 a search');
        $lines = $this->budgetLines();
        $this->assertCount(1, $lines, 'said once in the Log');
        $this->assertStringContainsString("covers 10 of the plan's 30", $lines[0]);
        $this->assertLessThanOrEqual(1000, $summary->totalCredits, 'never past the credit cap');
    }

    public function test_on_searches_dearer_than_the_prior_still_end_at_the_credit_cap(): void
    {
        // A search and its listing cost 105 credits, not the prior 60: the round starts the 10 the prior covers, and the
        // pass's own limits end it. The step that crosses the cap is the last, as with it off (no spend guard here).
        putenv('SJ_PARKED_ON=budgeted_frontier');
        $summary = $this->pass(30, 1000, 100, 3);
        $this->assertSame('max_credits', $summary->stopReason);
        $this->assertSame(self::first(10), $summary->retrospective['tried_queries']);
        $this->assertLessThan(1000 + 100, $summary->totalCredits, 'at most the one page that crossed the cap');
    }
}
