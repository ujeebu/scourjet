<?php
namespace Test\Service;

use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunStage, Template, WorkspaceContext};
use App\Lib\Harvester\Knowledge\KnowledgeScope;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{ConfigDatasetSynthesizer, DatasetSynthesizer, InlineSearchStarter, PlanDrafter, RunExecutor, RunServiceFactory, ScopedSynthesizer, TemplateStore};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * Prompt-first creation's drafter (ConfigDatasetSynthesizer) is told what earlier searches learned (their search types,
 * the productive sources of the kinds of entity the request names) only from the store the new search may read: hosted,
 * its own workspace's; self-hosted, the install's. Planning asks for the synthesizer of the search's workspace.
 * Made-up hosts.
 */
final class ScopedSynthesizerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void { $this->dir = TempDir::make('sj_r63_synth_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_r63_synth_'); }

    private static function draft(): array
    {
        return ['name' => 'Dentists', 'objective' => 'Dentists in Rabat', 'schema' => [['name' => 'name', 'type' => 'string', 'role' => 'identity']],
            'sources' => ['entity_type' => 'dentist', 'entity_terms' => ['dentists'], 'search_terms' => ['dentists Rabat']]];
    }

    /** @return array{0: string, 1: array<string,mixed>} the drafter's prompt and the drafted sources */
    private function synthesize(KnowledgeScope $scope, ?string $workspace): array
    {
        $llm = (new FakeLlm())->pushExtract(self::draft());
        $synth = new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm'), dirname(__DIR__, 2) . '/app/Config', null, $scope);
        $out = ($workspace !== null ? $synth->forWorkspace($workspace) : $synth)->synthesize('Dentists in Rabat', null);
        return [$llm->promptText(0), $out['sources']];
    }

    private static function learn(KnowledgeScope $scope, string $workspace): void
    {
        $rules = $scope->rules($workspace);
        $rules->noteProductive('dentist', 's1', ['clinics-directory.example' => ['rows' => 5, 'confirmed' => 4]], ['dentists'], ['dental']);
        $rules->noteProductive('dentist', 's2', ['clinics-directory.example' => ['rows' => 6, 'confirmed' => 5]], ['dentists'], ['dental']);
        $rules->noteSearchType('maps', 'clinics-map.example', 'dentist', 'entity');
    }

    public function test_hosted_the_drafter_of_a_new_search_reads_only_its_own_workspace(): void
    {
        $scope = KnowledgeScope::inStorage($this->dir, true);
        self::learn($scope, 'ws_a');

        [$prompt, $sources] = $this->synthesize($scope, 'ws_a');
        $this->assertStringContainsString('KNOWN PRODUCTIVE SOURCES (earlier searches of this workspace;', $prompt);
        $this->assertStringContainsString('clinics-map.example', $prompt, 'its own search types');
        $this->assertContains('site:clinics-directory.example dentists Rabat', $sources['search_terms'], 'its own known source, searched first');

        foreach (['ws_b' => 'another workspace', '' => 'no workspace named'] as $ws => $who) {
            [$prompt, $sources] = $this->synthesize($scope, $ws !== '' ? $ws : null);
            $this->assertStringNotContainsString('clinics-directory.example', $prompt, $who);
            $this->assertStringNotContainsString('clinics-map.example', $prompt, $who);
            $this->assertSame(['dentists Rabat'], $sources['search_terms'], $who);
        }
    }

    public function test_self_hosted_every_new_search_of_the_install_reads_the_install_store(): void
    {
        $scope = KnowledgeScope::inStorage($this->dir, false);
        self::learn($scope, 'default');
        foreach (['other', null] as $ws) {
            [$prompt, $sources] = $this->synthesize($scope, $ws);
            $this->assertStringContainsString('KNOWN PRODUCTIVE SOURCES (earlier searches of this workspace;', $prompt);
            $this->assertContains('site:clinics-directory.example dentists Rabat', $sources['search_terms']);
        }
    }

    public function test_planning_asks_for_the_synthesizer_of_the_search_workspace(): void
    {
        $synth = new class implements ScopedSynthesizer {
            /** @var list<string> */
            public array $asked = [];
            public function forWorkspace(string $workspaceId): DatasetSynthesizer { $this->asked[] = $workspaceId; return $this; }
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                return ['name' => 'Dentists', 'objective' => $prompt, 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
                    'sources' => ['mode' => 'search', 'search_terms' => ['dentists']], 'providers' => [], 'dedupKey' => ['name'], 'budget' => []];
            }
        };
        $svc = null;
        $svc = RunServiceFactory::compose(
            templates: new class implements TemplateStore { public function all(): array { return []; } public function get(string $k): ?Template { return null; } },
            datasets: new FileDatasetRepository($this->dir . '/datasets'),
            plans: new FilePlanVersionRepository($this->dir . '/plans'),
            drafter: new class implements PlanDrafter {
                public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
                {
                    return ['queries' => ['dentists'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
                }
            },
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: new class implements RunExecutor {
                public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
                {
                    $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                    return ['credits' => 0.0, 'stopReason' => 'unproductive_sources'];
                }
            },
            synthesizer: $synth,
            lockDir: $this->dir . '/locks',
            searchStarter: new InlineSearchStarter(static function () use (&$svc) { return $svc; }),
        );
        $svc->createFromPrompt(new WorkspaceContext('ws_planning', 'community'), 'Dentists in Rabat');
        $this->assertSame(['ws_planning'], $synth->asked);
    }
}
