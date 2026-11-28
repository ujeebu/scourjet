<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, PlanVersion, RunStatus, RunStage, FeedbackDraft};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository, FileCostRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter, RunExecutor};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\{FeedbackProposer, FeedbackInterpreter};
use PHPUnit\Framework\TestCase;

/**
 * In-process E2E test:
 *   createDataset → draftPlan → approvePlan → startRun (fake executor)
 *   → rows()/cost()/export() all internally consistent
 */
final class RunServiceE2ETest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_e2e_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    private function buildService(): RunService
    {
        $llm = new FakeLlm();
        // Pre-seed the FakeLlm extract response for proposeFeedback
        $llm->pushExtract([
            'summary'          => 'e2e summary',
            'blanket_guidance' => 'target specialty pages',
            'pattern_rules'    => [['action' => 'boost', 'field' => 'phone', 'reason' => 'has phone']],
            'row_marks'        => [],
        ]);

        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', '3 queries', 4.0, ['provider' => 'serp']);
                $onEvent(RunStage::Extract, 'done', 'extracted', 2.5, ['provider' => 'ujeebu']);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                $onRow(['name' => 'Dr C', 'phone' => '+212522000003'], ['host' => 'c.ma', 'url' => 'https://c.ma']);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']); // dup
                return ['credits' => 1.5]; // final executor credits
            }
        };

        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], ['dabadoc.com'])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };

        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['dentists casablanca'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };

        return RunServiceFactory::compose(
            templates: $templates,
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: new FileCostRepository($this->dir . '/cost'),
            feedbackProposer: new FeedbackProposer($llm, 'fake-model'),
            feedbackInterpreter: new FeedbackInterpreter($llm, 'fake-model'),
        );
    }

    public function test_full_pipeline_is_internally_consistent(): void
    {
        $svc = $this->buildService();

        // Step 1: createDataset
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'dentists casablanca');
        $this->assertNotEmpty($ds->id);

        // Step 2: draftPlan
        $plan = $svc->draftPlan($ds->id);
        $this->assertNotEmpty($plan->id);

        // Step 3: approvePlan
        $approved = $svc->approvePlan($plan->id);
        $this->assertSame(\App\Lib\Harvester\Domain\PlanStatus::Approved, $approved->status);

        // Step 4: startRun
        $run = $svc->startRun($ds->id);
        $this->assertSame(RunStatus::Complete, $run->status);

        // Expected: 3 unique rows (dup dropped), executor adds 1.5 + onEvent 4.0 + 2.5 = 8.0 total credits
        $expectedNewRows = 3;
        $this->assertSame($expectedNewRows, $run->summary['newRows'],
            'newRows in summary should be 3 (dup was dropped)');

        // Step 5: rows() count == summary newRows
        $rows = $svc->rows($ds->id);
        $this->assertCount($expectedNewRows, $rows,
            'rows() count must equal summary[newRows]');

        // Step 6: cost() ledger
        $ledger = $svc->cost('dataset', $ds->id);
        $this->assertGreaterThan(0, $ledger->used,
            'ledger.used must be > 0');

        // The onEvent callbacks recorded 4.0 + 2.5 = 6.5 credits into CostRepository.
        // The executor's final 1.5 credits go into spentRun but are NOT recorded via onEvent,
        // so ledger.used = 6.5 and run.summary.credits = 8.0
        $this->assertSame(6.5, $ledger->used,
            'ledger.used should equal the sum of event credits recorded (6.5)');

        // The run summary credits include everything (events + executor result)
        $this->assertGreaterThanOrEqual($ledger->used, $run->summary['credits'],
            'run summary credits must be >= ledger.used (includes executor result credits)');

        // Step 7: export() row count == rows count
        $outPath = $this->dir . '/e2e-out.csv';
        $res = $svc->export($ds->id, 'csv', ['path' => $outPath]);
        $this->assertTrue($res['ok'], 'export should succeed');
        $this->assertFileExists($outPath);
        $this->assertSame($expectedNewRows, $res['count'],
            'exported row count must equal rows count');

        // Step 8: proposeFeedback returns a FeedbackDraft (FakeLlm, no network)
        $draft = $svc->proposeFeedback($ds->id);
        $this->assertInstanceOf(FeedbackDraft::class, $draft);
        $this->assertSame('e2e summary', $draft->summary);
        $this->assertSame('target specialty pages', $draft->blanketGuidance);
        $this->assertCount(1, $draft->patternRules);
    }

    public function test_carryforward_monthly_cap_halts_run(): void
    {
        // Seed a CostRepository with pre-existing spend that exceeds the monthly cap
        $costRepo = new FileCostRepository($this->dir . '/cost_cap');

        // Record a CostEntry totalling 90 credits (already over a 100-credit monthly cap)
        $preEntry = new \App\Lib\Harvester\Domain\CostEntry(
            id:        bin2hex(random_bytes(8)),
            datasetId: 'will-be-replaced', // placeholder — we'll use the real ds id below
            runId:     'prior-run',
            provider:  'serp',
            op:        'search:progress',
            credits:   90.0,
            ts:        date('Y-m-d\TH:i:s\Z'),
        );

        // We need the actual dataset id to record. Build service first to get ds id, then re-seed.
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                // The engine's meter stops at what the month leaves (here 5 credits) and reports
                // max_credits; the row it had already collected is still saved.
                $onEvent(RunStage::Search, 'progress', 'done', 5.0, ['provider' => 'serp']);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                return ['credits' => 12.0, 'stopReason' => 'max_credits'];   // the meter's tally: 7 more than the event carried
            }
        };

        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], ['dabadoc.com'])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };

        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['dentists casablanca'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };

        $dsRepo = new FileDatasetRepository($this->dir . '/ds_cap');
        $pvRepo = new FilePlanVersionRepository($this->dir . '/pv_cap');
        $runRepo = new FileRunRepository($this->dir . '/runs_cap');
        $evRepo  = new FileRunEventRepository($this->dir . '/ev_cap');
        $rowRepo = new FileRowRepository($this->dir . '/rows_cap');

        $svc = RunServiceFactory::compose(
            templates: $templates,
            datasets: $dsRepo,
            plans: $pvRepo,
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: $runRepo,
            runEvents: $evRepo,
            rows: $rowRepo,
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: $costRepo,
        );

        // Create a dataset with a monthly cap of 100 credits
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'dentists cap test');
        $svc->updateDataset($ds->id, ['budget' => [
            'max_credits' => 0,
            'max_credits_monthly' => 100,
            'max_cycles' => 0,
        ]]);
        $svc->approvePlan($svc->draftPlan($ds->id)->id);

        // Now seed the cost repo with 95 credits against this dataset.
        // The month leaves 5 credits: the pass may spend only that, and stopping there is the
        // monthly cap's halt.
        $costRepo->record(new \App\Lib\Harvester\Domain\CostEntry(
            id:        bin2hex(random_bytes(8)),
            datasetId: $ds->id,
            runId:     'prior-run',
            provider:  'serp',
            op:        'search:progress',
            credits:   95.0,
            ts:        gmdate('Y-m-d\TH:i:s\Z'),
        ));
        $run = $svc->startRun($ds->id);

        $this->assertSame(RunStatus::Halted, $run->status, 'a pass stopped at what the month leaves halts at the monthly cap');
        $this->assertSame('credit_cap', $run->haltReason);
        $this->assertCount(1, $svc->rows($ds->id), 'a row already collected is saved: saving costs nothing');

        // What it spent after its last event is recorded, once.
        $this->assertSame(12.0, (float) $runRepo->find($run->id)->summary['credits']);
        $finals = array_values(array_filter($costRepo->ledger('dataset', $ds->id)->entries,
            static fn($e) => $e->runId === $run->id && $e->op === 'discover:final'));
        $this->assertCount(1, $finals);
        $this->assertSame(7.0, $finals[0]->credits);
        $this->assertSame(12.0, (float) $svc->getDataset($ds->id)->stats['credits'], 'dataset stats count the halted run');
    }
}
