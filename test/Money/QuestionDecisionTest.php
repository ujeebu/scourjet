<?php
namespace App\Test\Money;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunStage, SearchState, Template, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Money\Decision;
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{InlineSearchStarter, PlanDrafter, RunExecutor, RunService, RunServiceFactory, SearchStarter, TemplateStore, UnderstoodSynthesizer};
use App\Lib\Harvester\Strictness;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, NameLookup, Understander};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * A search made over the API whose request the reading is unsure of (understand_first on) waits on
 * its question as a decision of its own: kind question, its own decision_id, its question and
 * options kept. A search the UI starts waits on its question exactly as before.
 */
final class QuestionDecisionTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private object $synth;
    private object $lookup;
    private FakeLlm $llm;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_question_');
        $this->clearSwitches();
        putenv(Strictness::FEATURES_ENV . '=understand_first');
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_question_');
    }

    private function service(): RunService
    {
        $this->synth = new class implements UnderstoodSynthesizer {
            public array $calls = [];
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                $this->calls[] = ['plain', $prompt];
                return self::draft($prompt, ['entity_type' => 'competitor', 'search_terms' => ['Ujeebu alternatives']]);
            }
            public function synthesizeUnderstood(string $prompt, ?Template $hint, array $requiredColumns, Assignment $assignment, ?string $location = null): array
            {
                $this->calls[] = ['understood', $prompt, $assignment];
                return self::draft($prompt, $assignment->applyToSources(['search_terms' => ['Ujeebu alternatives']]));
            }
            private static function draft(string $prompt, array $sources): array
            {
                return ['name' => 'Ujeebu competitors', 'objective' => $prompt,
                    'schema' => [['name' => 'company', 'type' => 'string', 'required' => true, 'role' => 'identity']],
                    'sources' => ['mode' => 'search'] + $sources, 'providers' => [], 'dedupKey' => ['company'], 'budget' => []];
            }
        };
        $this->lookup = new class implements NameLookup {
            public array $asked = [];
            public function lookup(string $name, array $opts = []): array
            {
                $this->asked[] = $name;
                return ['name' => $name, 'results' => [['title' => 'Ujeebu: Web Scraping API', 'url' => 'https://ujeebu.com/', 'description' => 'Web scraping API']],
                    'own_site' => 'https://ujeebu.com/', 'page' => '# Ujeebu web scraping API', 'credits' => 30.0, 'reads' => 1];
            }
        };
        $this->llm = new FakeLlm();
        $lookup = $this->lookup;
        $understander = new Understander(new AssignmentReader($this->llm, 'm'), static fn(string $ws): NameLookup => $lookup);
        $templates = new class implements TemplateStore {
            public function all(): array { return []; }
            public function get(string $k): ?Template { return null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
            {
                return ['queries' => (array) ($d->sources['search_terms'] ?? ['x']), 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => [],
                    'entity_type' => (string) ($d->sources['entity_type'] ?? '')] + (isset($d->sources['understanding']) ? ['understanding' => $d->sources['understanding']] : []);
            }
        };
        $executor = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                $onRow(['company' => 'Acme Scraper'], ['url' => 'https://acme.example']);
                return ['credits' => 12.0, 'stopReason' => 'unproductive_sources'];
            }
        };
        $starter = new class implements SearchStarter {
            public ?SearchStarter $inner = null;
            public int $dispatched = 0;
            public function dispatch(string $datasetId): void { $this->dispatched++; $this->inner?->dispatch($datasetId); }
        };
        $svc = RunServiceFactory::compose(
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
            executor: $executor,
            synthesizer: $this->synth,
            lockDir: $this->dir . '/locks',
            searchStarter: $starter,
            understander: $understander,
        );
        $starter->inner = new InlineSearchStarter(static fn() => $svc);
        return $svc;
    }

    private const CONFIDENT = [
        'named' => [['name' => 'Ujeebu', 'known' => true]], 'lookups' => [],
        'kind' => 'web scraping API', 'kind_plural' => 'web scraping APIs', 'criteria' => 'offers an API to fetch or extract web data, like Ujeebu',
        'relation' => 'competitors', 'subject' => 'Ujeebu',
        'facts' => [['name' => 'Ujeebu', 'fact' => 'a web scraping and data extraction API', 'url' => 'https://ujeebu.com/']],
        'confidence' => 'high', 'reason' => 'Its site says so.',
    ];


    /** An unsure reading: the search waits with its question. */
    private function unsure(): void
    {
        $unsure = self::CONFIDENT;
        $unsure['confidence'] = 'low';
        $unsure['readings'] = ['web scraping APIs only', 'also proxy providers'];
        $unsure['reading_kinds'] = ['web scraping API', 'proxy provider'];
        $unsure['question'] = ['text' => 'Which should count?', 'options' => ['Web scraping APIs only', 'Also proxy providers']];
        $this->llm->pushExtract(['lookups' => ['Ujeebu'], 'kind' => 'competitor', 'confidence' => 'low', 'reason' => 'unknown name', 'named' => [], 'criteria' => ''])
            ->pushExtract($unsure);
    }

    public function test_an_api_searchs_question_is_a_decision_of_its_own(): void
    {
        $svc = $this->service();
        $this->unsure();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors', null, ['hold_first_pass' => true]);
        $s = SearchState::fromArray($svc->getDataset($ds->id)->search);
        $this->assertSame('waiting', $s->status);
        $this->assertSame('question', $s->pending['kind']);
        $this->assertSame(Decision::id($s->id, 0, 'Understanding the request'), $s->pending['decision_id']);
        $this->assertSame(['Web scraping APIs only', 'Also proxy providers'], $s->pending['question']['options']);
    }

    public function test_a_ui_searchs_question_is_as_before(): void
    {
        $svc = $this->service();
        $this->unsure();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors');
        $s = SearchState::fromArray($svc->getDataset($ds->id)->search);
        $this->assertSame('waiting', $s->status);
        $this->assertSame(['step', 'question', 'review_plan'], array_keys($s->pending));
    }
}
