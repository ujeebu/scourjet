<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\FeedbackDraft;
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Domain\RunStage;
use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Service\RunExecutor;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\RunService;
use PHPUnit\Framework\TestCase;

final class RunServiceFactoryTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    /** A pass end reads the search's languages into ValueLocale (a process-wide setting): later tests read in English again. */
    protected function tearDown(): void
    {
        \App\Lib\Harvester\Language\ValueLocale::set([]);
    }

    public function test_fileBacked_returns_RunService(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmp);
        $this->assertInstanceOf(RunService::class, $svc);
    }

    public function test_templates_contains_dentists_lisbon(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmp);
        $keys = array_map(fn($t) => $t->key, $svc->templates());
        $this->assertContains('dentists-lisbon', $keys);
    }

    public function test_templates_does_not_include_underscore_prefixed_jobs(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmp);
        $keys = array_map(fn($t) => $t->key, $svc->templates());
        foreach ($keys as $k) {
            $this->assertStringStartsNotWith('_', $k, "Template key '{$k}' starts with underscore (probe file should be excluded)");
        }
    }

    public function test_create_dataset_and_draft_plan_with_fake_llm(): void
    {
        $llm = new FakeLlm();
        // Planner calls llm->extract() — push a minimal plan response
        $llm->pushExtract([
            'discovery_mode' => 'search',
            'steps' => [['tool' => 'serp.search', 'params' => [], 'purpose' => 'find dentists']],
            'seed_queries' => ['dentists Casablanca', 'cabinet dentaire Casablanca'],
            'escalation_ladder' => [],
            'stop_conditions' => [],
            'estimated_credits' => 100,
        ]);

        $svc = RunServiceFactory::fileBacked($this->tmp, $llm);

        // createDataset uses the 'dentists-lisbon' template
        $w = \App\Lib\Harvester\Domain\WorkspaceContext::default();
        $ds = $svc->createDataset($w, 'dentists-lisbon', 'Find dentists in Casablanca');
        $this->assertNotEmpty($ds->id);
        $this->assertSame('dentists-lisbon', $ds->templateKey);

        // draftPlan calls the Planner (backed by FakeLlm)
        $plan = $svc->draftPlan($ds->id);
        $this->assertNotEmpty($plan->id);
        $this->assertSame(1, $plan->version);
        $this->assertContains('dentists Casablanca', $plan->body['queries']);
        $this->assertArrayHasKey('verdict', $plan->feasibility);
    }

    /**
     * Verifies that fileBacked() wires a FeedbackProposer when an Llm is supplied.
     * Before the fix, proposeFeedback() threw "requires a FeedbackProposer" because the
     * factory hardcoded feedbackProposer: null.  After the fix it must return a FeedbackDraft.
     */
    public function test_fileBacked_with_llm_wires_feedback_proposer(): void
    {
        $llm = new FakeLlm();

        // Push the plan-drafter LLM call (Planner::__invoke inside draftPlan)
        $llm->pushExtract([
            'discovery_mode'    => 'search',
            'steps'             => [['tool' => 'serp.search', 'params' => [], 'purpose' => 'find dentists']],
            'seed_queries'      => ['dentists Casablanca'],
            'escalation_ladder' => [],
            'stop_conditions'   => [],
            'estimated_credits' => 50,
        ]);

        // Push the FeedbackProposer LLM call (second extract call)
        $llm->pushExtract([
            'summary'          => 'Good coverage overall',
            'blanket_guidance' => 'Prefer verified phone numbers',
            'pattern_rules'    => [['action' => 'exclude', 'reason' => 'off-target']],
            'row_marks'        => [],
        ]);

        // Inline executor that seeds one row so proposeFeedback has data to process
        $fakeExecutor = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', 'done', 1.0, []);
                $onRow(['name' => 'Dr Test', 'phone' => '+212600000001'], ['host' => 'test.ma', 'url' => 'https://test.ma/1']);
                return ['credits' => 0.0];
            }
        };

        // false dispatcher = inline mode; no spawned processes in tests
        $svc = RunServiceFactory::fileBacked($this->tmp, $llm, $fakeExecutor, false);

        $w  = WorkspaceContext::default();
        $ds = $svc->createDataset($w, 'dentists-lisbon', 'Find dentists in Casablanca');

        $plan = $svc->draftPlan($ds->id);
        $svc->approvePlan($plan->id);
        $svc->startRun($ds->id); // inline: runs synchronously, seeds one row

        // This must NOT throw "requires a FeedbackProposer" — and must return a FeedbackDraft
        $draft = $svc->proposeFeedback($ds->id);

        $this->assertInstanceOf(FeedbackDraft::class, $draft);
        $this->assertSame('Good coverage overall', $draft->summary);
        $this->assertSame('Prefer verified phone numbers', $draft->blanketGuidance);
        $this->assertCount(1, $draft->patternRules);
    }

    /**
     * compose() builds every service from the repositories alone: nothing is attached afterwards,
     * and the optional parts fall back to working defaults (in-memory frontier and host
     * knowledge, no saved pages, planning in this process).
     */
    public function test_compose_builds_a_complete_service_from_the_repositories(): void
    {
        $svc = RunServiceFactory::compose(
            templates: new \App\Lib\Harvester\Service\ConfigTemplateStore(),
            datasets: new \App\Lib\Harvester\Repository\File\FileDatasetRepository($this->tmp . '/datasets'),
            plans: new \App\Lib\Harvester\Repository\File\FilePlanVersionRepository($this->tmp . '/plans'),
            runs: new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmp . '/runs'),
            runEvents: new \App\Lib\Harvester\Repository\File\FileRunEventRepository($this->tmp . '/events'),
            rows: new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmp . '/rows'),
        );

        $this->assertNull($svc->searchLoop(), 'no lock directory: no search loop');
        $this->assertInstanceOf(\App\Lib\Harvester\Service\InlineSearchStarter::class, $svc->searchStarter());
        $this->assertNull($svc->llmBudget());
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string']]);
        $this->assertSame([], $svc->rows($ds->id));
        $this->assertSame([], $svc->frontier($ds->id));
        $this->assertNull($svc->pageCache($ds));
        $this->assertNull($svc->passEstimate($ds->id));

        // Prompt planning runs in this process; with no LLM it stops visibly instead of throwing.
        $p = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $this->assertSame(['stopped', 'llm_unavailable'], [$p->search['status'], $p->search['stopReason']]);
    }
}
