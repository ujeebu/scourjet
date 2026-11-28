<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, PlanVersion};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter, RunExecutor};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\FeedbackInterpreter;
use PHPUnit\Framework\TestCase;

/**
 * Cut rows and kept marks persist across cycles. Cut rows are hidden by default, excluded
 * from export, and still block re-discovery.
 */
final class CutRowPersistTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_cut_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    private function makeService(FakeLlm $llm, ?RunExecutor $override = null): RunService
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
        // Rows only on the FIRST cycle; later cycles add nothing, so we observe persistence cleanly.
        $executor = new class implements RunExecutor {
            public int $calls = 0;
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $this->calls++;
                if ($this->calls === 1) {
                    $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                    $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                }
                return ['credits' => $this->calls === 1 ? 12.0 : 0.0];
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
            executor: $override ?? $executor,
            costRepo: null,
            feedbackProposer: null,
            feedbackInterpreter: new FeedbackInterpreter($llm, 'fake-model'),
            steering: new FileSteeringProfileRepository($this->dir . '/steering'),
        );
    }

    public function test_empty_cycle_does_not_wipe_cumulative_quality_or_credits(): void
    {
        $svc = $this->makeService(new FakeLlm());
        $ds  = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);

        // Cycle 1 → 2 rows + 12 credits.
        $svc->startRun($ds->id);
        $s1 = $svc->getDataset($ds->id)->stats;
        $this->assertSame(2, $s1['rows']);
        $this->assertGreaterThan(0, $s1['avgQuality'], 'cycle 1 records a real average quality');
        $this->assertSame(12.0, (float) $s1['credits']);

        // Cycle 2 → executor adds nothing and spends nothing (a plateau). Cumulative stats
        // must survive — this is the bug the user hit (quality + credits dropped to 0).
        $svc->startRun($ds->id);
        $s2 = $svc->getDataset($ds->id)->stats;
        $this->assertSame(2, $s2['rows'], 'rows preserved across an empty cycle');
        $this->assertSame($s1['avgQuality'], $s2['avgQuality'], 'avg quality not wiped to 0');
        $this->assertSame(12.0, (float) $s2['credits'], 'credits stay cumulative, not reset');
    }

    /** @return array{0:RunService,1:string,2:array<string,string>} */
    private function twoRowsMarked(?RunExecutor $override = null): array
    {
        $llm = new FakeLlm();
        $llm->pushExtract(['guidance' => 'ok', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $svc = $this->makeService($llm, $override);
        $ds  = $svc->createDataset(WorkspaceContext::default(), 'leads', 'find dentists');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        $svc->startRun($ds->id);
        $byName = [];
        foreach ($svc->rows($ds->id) as $r) { $byName[$r->fields['name']] = $r->id; }
        $svc->applyFeedback($ds->id, [
            $byName['Dr A'] => ['action' => 'cut',  'reason' => 'wrong'],
            $byName['Dr B'] => ['action' => 'keep', 'reason' => ''],
        ], '');
        return [$svc, $ds->id, $byName];
    }

    public function test_cut_rows_survive_next_cycle(): void
    {
        [$svc, $id, $by] = $this->twoRowsMarked();
        $svc->startRun($id);
        $cut = $svc->rows($id, ['reviewState' => 'cut']);
        $this->assertCount(1, $cut);
        $this->assertSame($by['Dr A'], $cut[0]->id);
    }

    public function test_kept_mark_survives_next_cycle(): void
    {
        [$svc, $id] = $this->twoRowsMarked();
        $svc->startRun($id);
        $kept = $svc->rows($id, ['reviewState' => 'kept']);
        $this->assertCount(1, $kept);
        $this->assertSame('Dr B', $kept[0]->fields['name']);
    }

    public function test_default_rows_exclude_cut(): void
    {
        [$svc, $id] = $this->twoRowsMarked();
        $names = array_map(fn($r) => $r->fields['name'], $svc->rows($id));
        $this->assertSame(['Dr B'], $names);
        $this->assertCount(2, $svc->rows($id, ['includeCut' => true]));
    }

    public function test_export_excludes_cut_rows(): void
    {
        [$svc, $id] = $this->twoRowsMarked();
        $path = $this->dir . '/out.csv';
        $svc->export($id, 'csv', ['path' => $path]);
        $csv = (string) file_get_contents($path);
        $this->assertStringContainsString('Dr B', $csv);
        $this->assertStringNotContainsString('Dr A', $csv);
    }

    public function test_cut_row_blocks_rediscovery(): void
    {
        // Cycle 1 emits Dr A + Dr B; later cycles re-emit Dr A's fields.
        $exec = new class implements RunExecutor {
            public int $calls = 0;
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $this->calls++;
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                if ($this->calls === 1) {
                    $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                }
                return ['credits' => 0.0];
            }
        };
        [$svc, $id] = $this->twoRowsMarked($exec);
        $before = count($svc->rows($id, ['includeCut' => true]));
        $svc->startRun($id);
        $this->assertCount($before, $svc->rows($id, ['includeCut' => true]));
        $this->assertCount(1, $svc->rows($id, ['reviewState' => 'cut']));
    }
}
