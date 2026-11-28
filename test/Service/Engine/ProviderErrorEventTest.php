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
use PHPUnit\Framework\TestCase;

/** A provider exception during SERP search surfaces as an 'error' run event (Log/Activity). */
final class ProviderErrorEventTest extends TestCase
{
    public function test_serp_exception_reaches_run_events_as_an_error(): void
    {
        $dir = sys_get_temp_dir() . '/sj_perr_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);

        $exec = new class extends EngineRunExecutor {
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider {
                    public function search(string $query, array $opts = []): array
                    {
                        throw new \RuntimeException("HTTP 400 Invalid value for 'search_type'");
                    }
                };
                $extractor = new FakePageReader(fn(string $url) => []);
                $scrape = new class implements ScrapeProvider {
                    public function fetch(string $url, array $opts = []): string { return ''; }
                };
                return new CampaignOrchestrator(
                    new Discoverer($serp, $extractor),
                    new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'),
                    new RowEnricher($scrape),
                    new CampaignEvaluator(new FakeLlm(), 'm'),
                    $sink,
                    new ArrayRunRecorder(),
                    new CostMeter(),
                    $config,
                );
            }
        };

        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], [])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['dentists casablanca'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        $svc = RunServiceFactory::compose(
            templates: $templates,
            datasets: new FileDatasetRepository($dir . '/ds'),
            plans: new FilePlanVersionRepository($dir . '/pv'),
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($dir . '/runs'),
            runEvents: new FileRunEventRepository($dir . '/events'),
            rows: new FileRowRepository($dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: new FileCostRepository($dir . '/cost'),
        );

        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'dentists casablanca');
        $plan = $svc->draftPlan($ds->id);
        $svc->approvePlan($plan->id);
        $run = $svc->startRun($ds->id);

        $errors = array_values(array_filter($svc->runEvents($run->id), static fn($e) => $e->type === 'error'));
        $this->assertCount(1, $errors, 'one error event for the failed SERP call');
        $this->assertSame('search', $errors[0]->stage->value);
        $this->assertStringContainsString("search failed for dentists casablanca: HTTP 400 Invalid value for 'search_type'", $errors[0]->message);
        $this->assertSame(
            "HTTP 400 Invalid value for 'search_type'",
            $run->summary['retrospective']['source_diagnostics']['last_errors']['serp']['error'] ?? null,
            'source diagnostics carry the per-host last error',
        );
    }
}
