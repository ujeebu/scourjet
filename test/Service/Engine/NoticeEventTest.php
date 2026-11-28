<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, PlanVersion};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository, FileCostRepository};
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\Service\{EngineRunExecutor, TemplateStore, PlanDrafter};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse, RetryingTransport};
use PHPUnit\Framework\TestCase;

/**
 * Things the engine says in passing (a rate-limit cooldown, an HTML fallback, a proxy step-up)
 * reach the run's events as `notice` events on the search stage, so Activity can show them.
 */
final class NoticeEventTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_notice_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Runs one pass with the orchestrator $build returns; the run's events. */
    private function events(\Closure $build): array
    {
        $exec = new class($build) extends EngineRunExecutor {
            public function __construct(private \Closure $build) { parent::__construct(); }
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                return ($this->build)($config, $sink);
            }
        };
        return $this->eventsOf($exec);
    }

    /** Runs one pass through $exec; the run's notice events. */
    private function eventsOf(EngineRunExecutor $exec): array
    {
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], [])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['vegan restaurants berlin', 'vegan cafes berlin', 'plant based bakery berlin', 'vegan brunch berlin'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        $svc = RunServiceFactory::compose(templates: $templates, datasets: new FileDatasetRepository($this->dir . '/ds'), plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $drafter, feasibility: new HeuristicFeasibilityEstimator(), cost: new PricingCostEstimator(1.0), runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'), rows: new FileRowRepository($this->dir . '/rows'), scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(), executor: $exec, costRepo: new FileCostRepository($this->dir . '/cost'));
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'vegan restaurants berlin');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $run = $svc->startRun($ds->id);
        return array_values(array_filter($svc->runEvents($run->id), static fn($e) => $e->type === 'notice'));
    }

    private function orchestrator(JobConfig $config, RowSink $sink, SerpProvider $serp, $reader): CampaignOrchestrator
    {
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        return new CampaignOrchestrator(
            new Discoverer($serp, $reader),
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape),
            new CampaignEvaluator(new FakeLlm(), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config,
        );
    }

    public function test_a_rate_limit_cooldown_notice_becomes_a_notice_event(): void
    {
        $inner = (new ArrayHttpTransport())
            ->on(null, new HttpResponse(429, 'x', ['Retry-After' => '3600']))
            ->on(null, new HttpResponse(200, '[]'));
        $http = new RetryingTransport($inner, static function (float $s): void {}, 3, 0.0, static fn(): float => 1000.0);
        $logged = ini_set('error_log', '/dev/null');

        try {
            $events = $this->events(function (JobConfig $config, RowSink $sink) use ($http): OrchestratorRunner {
                $serp = new class($http) implements SerpProvider {
                    public function __construct(private RetryingTransport $http) {}
                    public function search(string $query, array $opts = []): array
                    {
                        $this->http->get('https://api.ujeebu.com/serp?search=a');   // 429: starts the cooldown
                        $this->http->get('https://api.ujeebu.com/serp?search=a');   // waits it out: announced
                        return [];
                    }
                };
                $o = $this->orchestrator($config, $sink, $serp, new FakePageReader(fn(string $url) => []));
                $o->useNoticeSource(fn(): array => $http->drainNotices());
                return $o;
            });
        } finally {
            ini_set('error_log', (string) $logged);
        }

        // The pass read no page, so it also says why (a notice of its own); the cooldown is the other one.
        $this->assertCount(2, $events);
        $this->assertSame('search', $events[0]->stage->value);
        $this->assertSame('Ujeebu rate limit: waiting 300s', $events[0]->message);
        $this->assertSame('The search returned no result to read', $events[1]->message);
    }

    public function test_a_page_reader_notice_becomes_a_notice_event(): void
    {
        $events = $this->events(function (JobConfig $config, RowSink $sink): OrchestratorRunner {
            $serp = new class implements SerpProvider {
                public function search(string $query, array $opts = []): array
                {
                    return [['title' => 'Green Plate', 'link' => 'https://greenplate.example/list', 'description' => '', 'position' => 1]];
                }
            };
            $reader = new FakePageReader(fn(string $url) => ['entries' => [], 'notices' => ['Reading greenplate.example from the page HTML: its text view hides contact details.']]);
            return $this->orchestrator($config, $sink, $serp, $reader);
        });

        $this->assertNotEmpty($events);
        $this->assertSame('search', $events[0]->stage->value);
        $this->assertStringContainsString('Reading greenplate.example from the page HTML', $events[0]->message);
    }

    public function test_the_real_wiring_carries_a_transport_cooldown_notice_to_run_events(): void
    {
        // EngineRunExecutor builds the real orchestrator (HarvesterFactory discoverer, provider chain);
        // only the HTTP transport underneath is fake. The notice source it wires must reach the events.
        $inner = (new ArrayHttpTransport())->on(null, new HttpResponse(429, 'x', ['Retry-After' => '3600']));
        for ($i = 0; $i < 6; $i++) { $inner->on(null, new HttpResponse(200, '{"organic_results":[]}')); }
        $http = new RetryingTransport($inner, static function (float $s): void {}, 3, 0.0, static fn(): float => 1000.0);
        $exec = new class($http) extends EngineRunExecutor {
            public function __construct(private RetryingTransport $http) { parent::__construct(); }
            protected function passTransport(\App\Lib\Harvester\HarvesterConfig $global): RetryingTransport { return $this->http; }
        };
        putenv('UJEEBU_PROD_KEY=test-key');
        $logged = ini_set('error_log', '/dev/null');
        try {
            $events = $this->eventsOf($exec);
        } finally {
            putenv('UJEEBU_PROD_KEY');
            ini_set('error_log', (string) $logged);
        }

        $messages = array_map(static fn($e) => $e->message, $events);
        $this->assertContains('Ujeebu rate limit: waiting 300s', $messages);
    }

    public function test_notices_said_after_the_last_call_still_reach_the_run(): void
    {
        $events = $this->events(function (JobConfig $config, RowSink $sink): OrchestratorRunner {
            $serp = new class implements SerpProvider {
                public function search(string $query, array $opts = []): array { return []; }
            };
            $o = $this->orchestrator($config, $sink, $serp, new FakePageReader(fn(string $url) => []));
            // Nothing is said during the pass's calls; the last thing is said only after them.
            $calls = 0;
            $o->useNoticeSource(function () use (&$calls): array { return ++$calls >= 2 ? ['Ujeebu rate limit: waiting 60s'] : []; });
            return $o;
        });

        $this->assertContains('Ujeebu rate limit: waiting 60s', array_map(static fn($e) => $e->message, $events));
    }
}
