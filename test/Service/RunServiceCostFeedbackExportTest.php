<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, PlanVersion, RunStatus, RunStage, DatasetRow};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository, FileCostRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter, RunExecutor};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\{FeedbackProposer, FeedbackInterpreter};
use PHPUnit\Framework\TestCase;

final class RunServiceCostFeedbackExportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_cfx_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    private function templates(): TemplateStore
    {
        return new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], ['dabadoc.com'])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };
    }

    private function drafter(): PlanDrafter
    {
        return new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['dentists casablanca'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
    }

    private function service(?RunExecutor $exec = null, bool $withFeedback = false): RunService
    {
        $llm = new FakeLlm();
        $llm->pushExtract([
            'summary'          => 'test summary',
            'blanket_guidance' => 'prefer direct sites',
            'pattern_rules'    => [],
            'row_marks'        => [],
        ]);

        $costRepo = new FileCostRepository($this->dir . '/cost');

        return RunServiceFactory::compose(
            templates: $this->templates(),
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $this->drafter(),
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: $costRepo,
            feedbackProposer: $withFeedback ? new FeedbackProposer($llm, 'fake-model') : null,
            feedbackInterpreter: $withFeedback ? new FeedbackInterpreter($llm, 'fake-model') : null,
        );
    }

    // ── helper to create + run a dataset with some events ────────────────────

    private function setupDatasetWithRun(RunService $svc): string
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', 'done', 3.0, ['provider' => 'serp']);
                $onEvent(RunStage::Extract, 'done', 'extracted', 2.0, ['provider' => 'ujeebu']);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                return ['credits' => 0.0];
            }
        };

        // We need to rebuild the service with this executor; use a fresh temp dir approach
        // by just returning after running via a separate service instance
        return ''; // placeholder — individual tests build their own service
    }

    // ── test: cost ledger aggregates recorded entries by provider ─────────────

    public function test_cost_ledger_aggregates_by_provider(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', 'done', 3.0, ['provider' => 'serp']);
                $onEvent(RunStage::Extract, 'done', 'extracted', 2.0, ['provider' => 'serp']);
                $onEvent(RunStage::Score, 'done', 'scored', 1.0, ['provider' => 'engine']);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                return ['credits' => 0.0];
            }
        };

        $svc = $this->service($exec);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);

        $ledger = $svc->cost('dataset', $ds->id);

        $this->assertGreaterThan(0, $ledger->used);
        $this->assertArrayHasKey('serp', $ledger->byProvider);
        $this->assertSame(5.0, $ledger->byProvider['serp']);
        $this->assertArrayHasKey('engine', $ledger->byProvider);
        $this->assertSame(1.0, $ledger->byProvider['engine']);
        $this->assertSame(6.0, $ledger->used);
    }

    private function serviceWith(RunExecutor $exec, ?\App\Lib\Harvester\Repository\CancellationStore $cancellation = null): RunService
    {
        return RunServiceFactory::compose(
            templates: $this->templates(),
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $this->drafter(),
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: new FileCostRepository($this->dir . '/cost'),
            cancellation: $cancellation,
        );
    }

    /** LLM spend is a cost whether the run finished, was cancelled or failed. */
    public function test_llm_spend_is_recorded_when_the_run_is_cancelled(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', 'q', 1.0, []);
                return ['credits' => 0.0, 'stopReason' => 'complete', 'llmCredits' => 1500.0];
            }
        };
        $cancelled = new class implements \App\Lib\Harvester\Repository\CancellationStore {
            public function isCancelled(string $runId): bool { return true; }
            public function cancel(string $runId): void {}
            public function clear(string $runId): void {}
        };
        $svc = $this->serviceWith($exec, $cancelled);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);

        $run = $svc->startRun($ds->id);

        $this->assertSame('cancelled', $run->haltReason);
        $this->assertSame(1500.0, $svc->cost('dataset', $ds->id)->byProvider['LLM'] ?? null);
    }

    public function test_llm_spend_is_recorded_when_the_run_fails(): void
    {
        $exec = new class implements RunExecutor, \App\Lib\Harvester\Service\ReportsLlmSpend {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                throw new \RuntimeException('engine crashed');
            }
            public function llmCreditsSoFar(): float { return 700.0; }
        };
        $svc = $this->serviceWith($exec);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);

        try {
            $svc->startRun($ds->id);
            $this->fail('the failure propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame('engine crashed', $e->getMessage());
        }
        $this->assertSame(700.0, $svc->cost('dataset', $ds->id)->byProvider['LLM'] ?? null);
    }

    // ── test: applyFeedback flips a row to cut ─────────────────────────────

    public function test_apply_feedback_cuts_row(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                return ['credits' => 0.0];
            }
        };

        $svc = $this->service($exec, true);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);

        $rows = $svc->rows($ds->id);
        $this->assertCount(2, $rows);
        $rowId = $rows[0]->id;

        $svc->applyFeedback($ds->id, [$rowId => ['action' => 'cut', 'reason' => 'aggregator']], 'prefer practice sites');

        $cutRows = $svc->rows($ds->id, ['reviewState' => 'cut']);
        $this->assertCount(1, $cutRows);
        $this->assertSame('cut', $cutRows[0]->reviewState);
        $this->assertSame($rowId, $cutRows[0]->id);
    }

    // ── test: export csv writes file ────────────────────────────────────────

    public function test_export_csv_writes_file(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                return ['credits' => 0.0];
            }
        };

        $svc = $this->service($exec);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);

        $outPath = $this->dir . '/out.csv';
        $res = $svc->export($ds->id, 'csv', ['path' => $outPath]);

        $this->assertTrue($res['ok']);
        $this->assertFileExists($outPath);
        $this->assertSame($outPath, $res['location']);
        $this->assertSame(2, $res['count']);
    }

    // ── test: proposeFeedback returns a FeedbackDraft (uses FakeLlm) ─────────

    public function test_propose_feedback_returns_draft(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                return ['credits' => 0.0];
            }
        };

        $svc = $this->service($exec, true);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);

        $draft = $svc->proposeFeedback($ds->id);

        $this->assertInstanceOf(\App\Lib\Harvester\Domain\FeedbackDraft::class, $draft);
        $this->assertSame('test summary', $draft->summary);
        $this->assertSame('prefer direct sites', $draft->blanketGuidance);
    }
}
