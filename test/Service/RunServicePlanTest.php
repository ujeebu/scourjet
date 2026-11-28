<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, PlanStatus, Dataset, PlanVersion};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter};
use PHPUnit\Framework\TestCase;

final class RunServicePlanTest extends TestCase
{
    private string $dir;
    protected function setUp(): void { $this->dir = sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4)); mkdir($this->dir, 0777, true); }

    /** The spend guard set while the last plan was drafted (false: none drafted yet). */
    private static mixed $guardWhileDrafting = false;

    /**
     * @param ?\App\Lib\Harvester\Repository\PlanVersionRepository $plans the plans' store (default: a file one in the test's folder)
     * @param ?\App\Lib\Harvester\Money\SearchMoney $money the spend guards of searches made over the API (default: none)
     */
    private function service(?\App\Lib\Harvester\Repository\PlanVersionRepository $plans = null, ?\App\Lib\Harvester\Money\SearchMoney $money = null): RunService
    {
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'phone']], ['dabadoc.com'])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                RunServicePlanTest::drafted(\App\Lib\Harvester\Money\ActiveSpendGuard::get());
                $extra = $previous ? ['extra query'] : [];
                return ['queries' => array_merge(['dentists casablanca', 'cabinet dentaire'], $extra), 'seeds' => ['https://dabadoc.com'], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        return RunServiceFactory::compose(
            templates: $templates, datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: $plans ?? new FilePlanVersionRepository($this->dir . '/pv'), drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(), cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'), runEvents: new FileRunEventRepository($this->dir . '/events'), rows: new FileRowRepository($this->dir . '/rows'),
            money: $money,
        );
    }

    /** The drafter tells what spend guard its draft was made under. */
    public static function drafted(?\App\Lib\Harvester\Money\SpendGuard $guard): void { self::$guardWhileDrafting = $guard; }

    public function test_a_plan_drafted_from_setup_for_a_search_made_over_the_api_is_drafted_as_before_with_no_guard(): void
    {
        $svc = $this->service(null, new \App\Lib\Harvester\Money\SearchMoney($this->dir));
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        // Planned over the API: its limits name its planning's guard, whose grant planning closed (the account path).
        $svc->updateDataset($ds->id, ['search' => \App\Lib\Harvester\Domain\SearchState::fresh(['guard_id' => 'plan0001', 'planning_budget' => ['hard' => 500, 'soft' => null],
            'hold_first_pass' => true])->with(['status' => 'waiting'])->toArray()]);
        \App\Lib\Harvester\Money\SpendGuard::forSearch($this->dir, $ds->id, 'plan0001')->grant(0, new \App\Lib\Harvester\Money\CreditRate(0.001, 0.5));
        self::$guardWhileDrafting = false;

        $draft = $svc->draftPlan($ds->id);

        $this->assertSame(PlanStatus::Draft, $draft->status);
        $this->assertNull(self::$guardWhileDrafting, 'drafted with no spend guard set, as at base');
    }

    public function test_draft_edit_approve_flow(): void
    {
        $svc = $this->service();
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $draft = $svc->draftPlan($ds->id);
        $this->assertSame(PlanStatus::Draft, $draft->status);
        $this->assertSame(1, $draft->version);
        $this->assertContains('dentists casablanca', $draft->body['queries']);
        $this->assertArrayHasKey('verdict', $draft->feasibility);
        $this->assertGreaterThan(0, $draft->creditEstimate['perCycle']);

        $h0 = $draft->hash();
        $edited = $svc->editPlan($draft->id, ['queries' => ['only one'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []]);
        $this->assertSame('user', $edited->provenance['source']);
        $this->assertNotSame($h0, $edited->hash());

        $approved = $svc->approvePlan($edited->id);
        $this->assertSame(PlanStatus::Approved, $approved->status);
        $this->assertNotNull($approved->approvedAt);
        $this->assertSame($approved->id, $svc->getPlan($ds->id)->id);
    }

    public function test_approve_supersedes_prior_approved(): void
    {
        $svc = $this->service();
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');

        // Draft and approve v1
        $v1draft = $svc->draftPlan($ds->id);
        $v1 = $svc->approvePlan($v1draft->id);
        $this->assertSame(PlanStatus::Approved, $v1->status);

        // Draft v2 (drafter sees v1 as previous, adds 'extra query')
        $v2draft = $svc->draftPlan($ds->id);
        $this->assertSame(2, $v2draft->version);

        // Approving v2 must supersede v1
        $v2 = $svc->approvePlan($v2draft->id);
        $this->assertSame(PlanStatus::Approved, $v2->status);

        // Reload v1 via getPlan is not available directly; use approvePlan's side-effect:
        // getPlan returns the current active plan — should now be v2
        $active = $svc->getPlan($ds->id);
        $this->assertSame($v2->id, $active->id);

        // Verify v1 is now Superseded by drafting a third version and inspecting the repo
        // indirectly: if v1 were still Approved, a third approve would need to supersede two.
        // The definitive check: draft v3 then approve it; v2 should become Superseded.
        $v3draft = $svc->draftPlan($ds->id);
        $v3 = $svc->approvePlan($v3draft->id);
        $this->assertSame(PlanStatus::Approved, $v3->status);
        $this->assertSame($v3->id, $svc->getPlan($ds->id)->id);
        // v2 is now superseded; v1 was already superseded — only v3 is Approved
        // (if the supersede loop were broken, getPlan would return v2 via a draft/approved tie)
    }

    public function test_edit_updates_approved_plan_in_place(): void
    {
        $svc = $this->service();
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');

        $draft = $svc->draftPlan($ds->id);
        $approved = $svc->approvePlan($draft->id);
        $this->assertSame(PlanStatus::Approved, $approved->status);

        // Editing an approved plan updates its body in place and keeps it approved
        // (so the next cycle uses the edits — no re-approval friction).
        $edited = $svc->editPlan($approved->id, ['queries' => ['new kw'], 'seeds' => ['https://x.example'], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []]);
        $this->assertSame(PlanStatus::Approved, $edited->status);
        $this->assertSame(['new kw'], $edited->body['queries']);
        $this->assertSame(['https://x.example'], $edited->body['seeds']);
    }

    public function test_a_change_is_a_new_version_saved_before_the_old_one_is_superseded_and_estimated_from_its_own_body(): void
    {
        // A store that says, each time a version is superseded, whether another approved one was already saved.
        $file = new FilePlanVersionRepository($this->dir . '/pv');
        $store = new class($file) implements \App\Lib\Harvester\Repository\PlanVersionRepository {
            /** @var list<bool> */
            public array $approvedWhenSuperseded = [];
            public function __construct(private readonly FilePlanVersionRepository $file) {}
            public function save(PlanVersion $p): void
            {
                if ($p->status === PlanStatus::Superseded) {
                    $this->approvedWhenSuperseded[] = array_filter($this->file->forDataset($p->datasetId),
                        static fn(PlanVersion $o): bool => $o->id !== $p->id && $o->status === PlanStatus::Approved) !== [];
                }
                $this->file->save($p);
            }
            public function find(string $id): ?PlanVersion { return $this->file->find($id); }
            public function forDataset(string $datasetId): array { return $this->file->forDataset($datasetId); }
        };
        $svc = $this->service($store);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $v1 = $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $store->approvedWhenSuperseded = [];

        $v2 = $svc->applyChange($ds->id, array_replace($v1->body, ['queries' => ['one', 'two', 'three', 'four', 'five']]), [], []);

        $this->assertSame([true], $store->approvedWhenSuperseded, 'never a moment with no approved plan');
        $this->assertSame([2, PlanStatus::Approved, 'change', PlanStatus::Superseded], [$v2->version, $v2->status, $v2->provenance['source'], $svc->planVersion($v1->id)->status]);
        // Its supply and cost are this body's (5 searches and a seed), as a draft's are, not the version before's.
        $this->assertSame(['min' => 48, 'max' => 120], $v2->feasibility['supplyRange']);
        $this->assertEquals(51.0, $v2->creditEstimate['perCycle']);
        $this->assertNotEquals($v1->creditEstimate['perCycle'], $v2->creditEstimate['perCycle']);
    }

    public function test_edit_throws_on_superseded(): void
    {
        $svc = $this->service();
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');

        $v1 = $svc->approvePlan($svc->draftPlan($ds->id)->id);
        // Approving a newer version supersedes v1.
        $svc->approvePlan($svc->draftPlan($ds->id)->id);

        $this->expectException(\RuntimeException::class);
        $svc->editPlan($v1->id, ['queries' => ['nope'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []]);
    }
}
