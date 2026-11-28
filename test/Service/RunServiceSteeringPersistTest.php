<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, PlanVersion, RunStatus, RunStage, DatasetRow};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{TemplateStore, PlanDrafter, RunExecutor};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\{FeedbackInterpreter, SteeringProfile};
use PHPUnit\Framework\TestCase;

final class RunServiceSteeringPersistTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_stp_' . bin2hex(random_bytes(4));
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

    private function executor(): RunExecutor
    {
        return new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                return ['credits' => 0.0];
            }
        };
    }

    private function makeService(FakeLlm $llm): array
    {
        $steeringRepo = new FileSteeringProfileRepository($this->dir . '/steering');

        $svc = RunServiceFactory::compose(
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
            executor: $this->executor(),
            costRepo: null,
            feedbackProposer: null,
            feedbackInterpreter: new FeedbackInterpreter($llm, 'fake-model'),
            steering: $steeringRepo,
        );

        return [$svc, $steeringRepo];
    }

    // ── test: applyFeedback persists a SteeringProfile ───────────────────────

    public function test_apply_feedback_persists_steering_profile(): void
    {
        $llm = new FakeLlm();
        // FeedbackInterpreter calls llm->extract() once; push the response it should return
        $llm->pushExtract([
            'guidance'        => 'prefer direct practice sites',
            'exclude_rules'   => [],
            'positives'       => [],
            'negatives'       => [],
            'reextract_rules' => [],
        ]);

        [$svc, $steeringRepo] = $this->makeService($llm);

        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);

        $rows = $svc->rows($ds->id);
        $this->assertCount(2, $rows);

        $svc->applyFeedback(
            $ds->id,
            [$rows[0]->id => ['action' => 'cut', 'reason' => 'aggregator']],
            'prefer practice sites not aggregators'
        );

        $profile = $steeringRepo->find($ds->id);
        $this->assertNotNull($profile, 'SteeringProfile should be persisted after applyFeedback');
        $this->assertNotSame('', $profile->guidance, 'SteeringProfile guidance should be non-empty');
        $this->assertSame('prefer direct practice sites', $profile->guidance);
    }

    // ── test: second applyFeedback accumulates with the prior profile ─────────

    public function test_apply_feedback_accumulates_prior_profile(): void
    {
        $llm = new FakeLlm();
        // First call returns initial profile
        $llm->pushExtract([
            'guidance'        => 'prefer direct practice sites',
            'exclude_rules'   => [['field' => 'name', 'contains' => 'aggregator']],
            'positives'       => [],
            'negatives'       => [],
            'reextract_rules' => [],
        ]);
        // Second call returns accumulated profile
        $llm->pushExtract([
            'guidance'        => 'prefer direct practice sites; avoid chains',
            'exclude_rules'   => [['field' => 'name', 'contains' => 'aggregator'], ['field' => 'name', 'contains' => 'chain']],
            'positives'       => [],
            'negatives'       => [],
            'reextract_rules' => [],
        ]);

        [$svc, $steeringRepo] = $this->makeService($llm);

        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);

        $rows = $svc->rows($ds->id);

        // First feedback call
        $svc->applyFeedback(
            $ds->id,
            [$rows[0]->id => ['action' => 'cut', 'reason' => 'aggregator']],
            'prefer practice sites not aggregators'
        );

        $profile1 = $steeringRepo->find($ds->id);
        $this->assertNotNull($profile1);
        $this->assertCount(1, $profile1->excludeRules);

        // Second feedback call — the prior profile should be passed to interpret()
        $svc->applyFeedback(
            $ds->id,
            [$rows[1]->id => ['action' => 'cut', 'reason' => 'chain']],
            'also avoid chain clinics'
        );

        $profile2 = $steeringRepo->find($ds->id);
        $this->assertNotNull($profile2);
        $this->assertStringContainsString('avoid chains', $profile2->guidance);
        $this->assertCount(2, $profile2->excludeRules);

        // Verify the second LLM call received the prior profile in the user message
        $this->assertCount(2, $llm->calls);
        $secondCallUserMsg = '';
        $secondCallMsgs = $llm->calls[1]['messages'] ?? [];
        foreach ($secondCallMsgs as $msg) {
            if (($msg['role'] ?? '') === 'user') {
                $secondCallUserMsg = (string) ($msg['content'] ?? '');
            }
        }
        $this->assertStringContainsString('aggregator', $secondCallUserMsg, 'Second interpret() call should include the prior profile');
    }
}
