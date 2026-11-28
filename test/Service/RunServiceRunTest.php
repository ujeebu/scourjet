<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, PlanVersion, RunStatus, RunStage};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter, RunExecutor};
use PHPUnit\Framework\TestCase;

final class RunServiceRunTest extends TestCase
{
    private string $dir;
    protected function setUp(): void { $this->dir = sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4)); mkdir($this->dir, 0777, true); }

    private function service(RunExecutor $exec): RunService
    {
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
        );
    }

    /** A pass needs an approved plan (what /v1's runs route answered 409 for; the UI's start reaches the same refusal). */
    public function test_a_pass_of_a_search_with_no_approved_plan_is_refused_and_nothing_runs(): void
    {
        $exec = new class implements RunExecutor {
            public int $calls = 0;
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { $this->calls++; return []; }
        };
        $svc = $this->service($exec);
        $ds = $svc->createDataset(new WorkspaceContext('w1'), 'leads', 'Dentists in Casablanca');
        $svc->draftPlan($ds->id);
        try {
            $svc->startRun($ds->id);
            $this->fail('a pass with no approved plan started');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No approved plan', $e->getMessage());
        }
        $this->assertSame(0, $exec->calls);
        $this->assertSame([], $svc->runs($ds->id));
    }

    public function test_start_run_persists_events_scored_deduped_rows_and_completes(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search, 'progress', '2 queries', 2.0, ['queries' => 2]);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']); // dup
                $onEvent(RunStage::Score, 'done', 'scored', 0.0, []);
                return ['credits' => 6.0];
            }
        };
        $svc = $this->service($exec);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);

        $run = $svc->startRun($ds->id);
        $this->assertSame(RunStatus::Complete, $run->status);
        $this->assertSame(2, $run->summary['newRows']); // dup dropped
        $this->assertGreaterThanOrEqual(2, count($svc->runEvents($run->id)));
        $this->assertCount(2, $svc->rows($ds->id));
        $this->assertCount(1, $svc->runs($ds->id));
    }

    /**
     * Phase 4's live iPhone pass (understand_policy, 2026-11-16): the drafter left the item to the plan only, the pass read by
     * it, and the pass end's cuts, which read the dataset's sources, kept refurbished, pre-owned and prepaid offers. The item
     * the pass took from the plan is now the dataset's.
     */
    public function test_an_item_only_the_plan_names_is_kept_on_the_dataset_and_the_pass_end_cuts_read_it(): void
    {
        $item = ['name' => 'Nova 7 Pro', 'qualifiers' => ['storage' => '256GB']];
        $exec = new class($item) implements RunExecutor {
            public function __construct(private array $item) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onRow(['name' => 'Shop A', 'phone' => 'Refurbished'], ['host' => 'a.test', 'url' => 'https://a.test/nova-7-pro']);
                $onRow(['name' => 'Shop B', 'phone' => 'New'], ['host' => 'b.test', 'url' => 'https://b.test/nova-7-pro']);
                return ['credits' => 1.0, 'planItem' => $this->item];
            }
        };
        $svc = $this->service($exec);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'Nova 7 Pro 256GB prices');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);
        $this->assertSame($item, $svc->getDataset($ds->id)->sources['item']);

        // Never over an item the dataset names itself.
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => ['item' => ['name' => 'Own item', 'qualifiers' => []]] + $d->sources]);
        $svc->startRun($ds->id);
        $this->assertSame('Own item', $svc->getDataset($ds->id)->sources['item']['name']);
    }

    public function test_a_pass_first_merges_stored_rows_that_turned_out_to_be_one_entity(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = $this->service($exec);
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        // Two rows with the same values, saved in a pass that never compared them (e.g. a rows import).
        $repo = new FileRowRepository($this->dir . '/rows');
        foreach ([['r1', 'Karim Benali', 'a.example'], ['r2', 'karim  BENALI', 'b.example']] as [$id, $name, $host]) {
            $repo->saveWithNextRev(new \App\Lib\Harvester\Domain\DatasetRow($id, $ds->id, 1, ['name' => $name, 'phone' => '+212522000009'],
                ['host' => $host, 'url' => "https://$host/list"], [], 50, 'pending', null, 'raw:' . $id));
        }

        $run = $svc->startRun($ds->id);
        $this->assertSame(RunStatus::Complete, $run->status);
        $this->assertSame(['r1'], array_map(static fn($r) => $r->id, $svc->rows($ds->id)));
        $this->assertSame(['r2'], array_keys($svc->tombstones($ds->id)));
        $this->assertContains('Merged 1 duplicate row found among the stored rows', array_map(static fn($e) => $e->message, $svc->runEvents($run->id)));
    }
}
