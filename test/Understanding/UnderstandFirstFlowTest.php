<?php
namespace Test\Understanding;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunStage, SearchState, Template, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{InlineSearchStarter, PlanDrafter, RunExecutor, RunService, RunServiceFactory, SearchStarter, TemplateStore, UnderstoodSynthesizer};
use App\Lib\Harvester\Strictness;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, NameLookup, Understander};
use PHPUnit\Framework\TestCase;

/**
 * A prompt-created search with understand_first: off, planning is what it always was (no reading,
 * no lookup, the plain synthesizer call); on, the request is read first, a confident reading is
 * drafted from, and an unsure one waits with its question, spending nothing, until the answer.
 * Every AI answer and lookup is stubbed. Searches that must run their pass are started without the
 * plan-ready card (review false, as the canary and the probe start theirs); a person's search waits
 * on it, before and after its question.
 */
final class UnderstandFirstFlowTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private object $synth;
    private object $lookup;
    private FakeLlm $llm;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_understand_flow_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        // The switch is off unless a test turns it on, whatever the suite's environment says.
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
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

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    private const CONFIDENT = [
        'named' => [['name' => 'Ujeebu', 'known' => true]], 'lookups' => [],
        'kind' => 'web scraping API', 'kind_plural' => 'web scraping APIs', 'criteria' => 'offers an API to fetch or extract web data, like Ujeebu',
        'relation' => 'competitors', 'subject' => 'Ujeebu',
        'facts' => [['name' => 'Ujeebu', 'fact' => 'a web scraping and data extraction API', 'url' => 'https://ujeebu.com/']],
        'confidence' => 'high', 'reason' => 'Its site says so.',
    ];

    public function test_with_the_switch_off_planning_reads_nothing_first_and_drafts_as_before(): void
    {
        $svc = $this->service();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors', null, [], [], false);
        $this->assertSame([], $this->llm->calls, 'no reading call');
        $this->assertSame([], $this->lookup->asked, 'no lookup');
        $this->assertSame([['plain', 'Ujeebu competitors']], $this->synth->calls);
        $fresh = $svc->getDataset($ds->id);
        $this->assertArrayNotHasKey('understanding', $fresh->sources);
        $this->assertSame('competitor', $fresh->sources['entity_type']);
        $this->assertNotSame('waiting', $this->state($svc, $ds->id)->status);
    }

    public function test_switched_on_the_ujeebu_search_is_drafted_from_web_scraping_apis_and_counts_its_lookup(): void
    {
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $svc = $this->service();
        $this->llm->pushExtract(['lookups' => ['Ujeebu'], 'kind' => 'competitor', 'confidence' => 'low', 'reason' => 'unknown name', 'named' => [], 'criteria' => ''])
            ->pushExtract(self::CONFIDENT);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors', null, [], [], false);

        $this->assertSame(['Ujeebu'], $this->lookup->asked);
        $this->assertCount(2, $this->llm->calls);
        $this->assertSame('understood', $this->synth->calls[0][0]);
        $fresh = $svc->getDataset($ds->id);
        $this->assertSame('web scraping API', $fresh->sources['entity_type']);
        $this->assertSame(['web scraping APIs', 'Ujeebu alternatives'], $fresh->sources['search_terms']);
        $this->assertSame('web scraping API', $fresh->sources['understanding']['kind']);
        $this->assertSame('web scraping API', $svc->getPlan($ds->id)->body['understanding']['kind']);
        $state = $this->state($svc, $ds->id);
        $this->assertSame('done', $state->status);
        $this->assertEqualsWithDelta(42.0, $state->credits, 0.001, 'the pass\'s 12 credits and the lookup\'s 30');
    }

    public function test_an_unsure_reading_waits_with_its_question_spends_nothing_and_plans_from_the_answer(): void
    {
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $svc = $this->service();
        $unsure = ['lookups' => ['Ujeebu'], 'kind' => 'competitor', 'confidence' => 'low', 'reason' => 'unknown name', 'named' => [['name' => 'Ujeebu', 'known' => false]],
            'criteria' => '', 'relation' => 'competitors', 'subject' => 'Ujeebu',
            'readings' => ['web scraping APIs only', 'also proxy providers', 'also no-code scraping tools'],
            'reading_kinds' => ['web scraping API', 'proxy provider', 'no-code scraping tool'],
            'question' => ['text' => 'Competitors of Ujeebu: which should count?', 'options' => ['Web scraping APIs only', 'Also proxy providers', 'Also no-code scraping tools']]];
        $this->llm->pushExtract($unsure);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors', null, [], [], false);

        $state = $this->state($svc, $ds->id);
        $this->assertSame('waiting', $state->status);
        $this->assertSame(['text' => 'Competitors of Ujeebu: which should count?',
            'options' => ['Web scraping APIs only', 'Also proxy providers', 'Also no-code scraping tools']], $state->pending['question']);
        $this->assertSame([], $this->synth->calls, 'nothing drafted');
        $this->assertNull($svc->getPlan($ds->id), 'no plan, no pass');
        $this->assertSame(0, $state->passes);
        $this->assertSame([], $this->lookup->asked, 'nothing looked up before the answer');
        $this->assertEqualsWithDelta(0.0, $state->credits, 0.001, 'no credit spent before the answer');
        $this->assertCount(1, $this->llm->calls, 'one AI reading, no web');

        // "Go ahead" is no answer: the question stays.
        $svc->searchLoop()->approve($ds->id);
        $this->assertSame('waiting', $this->state($svc, $ds->id)->status);
        $this->assertFalse($svc->answerQuestion($ds->id, '   '));

        $answered = self::CONFIDENT;
        $answered['kind'] = 'web scraping API or proxy provider';
        $answered['criteria'] = 'offers an API to fetch web data or proxies for it, like Ujeebu';
        $answered['confidence'] = 'low';
        $answered['question'] = ['text' => 'Again?', 'options' => ['A', 'B']];
        $this->llm->pushExtract($answered);
        $this->assertTrue($svc->answerQuestion($ds->id, 'Also proxy providers'));

        $this->assertCount(2, $this->llm->calls, 'read again once, with the answer and what was looked up');
        $this->assertSame(['Ujeebu'], $this->lookup->asked, 'the name the answer left unclear is looked up after it');
        $this->assertStringContainsString('THE USER ANSWERED: Also proxy providers', $this->llm->promptText(1));
        $this->assertStringContainsString('FACTS (looked up on the web', $this->llm->promptText(1));
        $fresh = $svc->getDataset($ds->id);
        $this->assertSame('web scraping API or proxy provider', $fresh->sources['entity_type']);
        $this->assertSame('Also proxy providers', $fresh->sources['understanding']['answer']);
        $this->assertNotSame('waiting', $this->state($svc, $ds->id)->status, 'never a second question');
        $this->assertSame('done', $this->state($svc, $ds->id)->status);
        $this->assertFalse($svc->answerQuestion($ds->id, 'Again'), 'a search not waiting on a question takes no answer');
    }

    public function test_a_persons_search_answered_after_its_question_waits_on_its_plan_ready_card(): void
    {
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $svc = $this->service();
        $unsure = self::CONFIDENT;
        $unsure['confidence'] = 'low';
        $unsure['question'] = ['text' => 'Competitors of Ujeebu (a web scraping API): which should count?',
            'options' => ['Web scraping APIs only', 'Also proxy providers']];
        $this->llm->pushExtract($unsure)->pushExtract(self::CONFIDENT);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors');   // review: the plan-ready card
        $this->assertSame('waiting', $this->state($svc, $ds->id)->status);
        $this->assertTrue($this->state($svc, $ds->id)->pending['review_plan']);

        $this->assertTrue($svc->answerQuestion($ds->id, 'Web scraping APIs only'));
        $state = $this->state($svc, $ds->id);
        $this->assertSame('waiting', $state->status, 'on its plan-ready card, as it was started');
        $this->assertArrayNotHasKey('question', (array) $state->pending, 'never a second question');
        $this->assertTrue((bool) ($state->pending['review'] ?? false));
        $this->assertSame(0, $state->passes, 'no pass before Proceed');
        $this->assertNotNull($svc->getPlan($ds->id));
    }

    public function test_a_plain_request_switched_on_takes_one_reading_and_no_lookup(): void
    {
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $svc = $this->service();
        $this->llm->pushExtract(['named' => [], 'lookups' => [], 'kind' => 'tech conference', 'kind_plural' => 'tech conferences',
            'criteria' => 'held in Europe in 2027', 'confidence' => 'high', 'reason' => 'One kind of row.']);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'tech conferences in Europe in 2027', null, [], [], false);
        $this->assertCount(1, $this->llm->calls);
        $this->assertSame([], $this->lookup->asked);
        $this->assertSame('tech conference', $svc->getDataset($ds->id)->sources['entity_type']);
        $this->assertSame('done', $this->state($svc, $ds->id)->status);
    }

    public function test_a_reading_that_fails_drafts_from_the_request_alone(): void
    {
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $svc = $this->service();
        $this->llm->pushExtract([]);   // no kind, no question: nothing to use
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors', null, [], [], false);
        $this->assertSame('plain', $this->synth->calls[0][0]);
        $this->assertSame('done', $this->state($svc, $ds->id)->status);
    }

    public function test_the_plan_reviews_correction_sets_what_one_row_is_on_the_plan_and_the_search(): void
    {
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $svc = $this->service();
        $this->llm->pushExtract(self::CONFIDENT);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Ujeebu competitors');
        $plan = $svc->getPlan($ds->id);

        $edited = $svc->editUnderstanding($plan->id, 'data extraction API', 'returns structured data from web pages');
        $this->assertSame('data extraction API', $edited->body['entity_type']);
        $this->assertSame('data extraction API', $edited->body['understanding']['kind']);
        $this->assertTrue($edited->body['understanding']['edited']);
        $sources = $svc->getDataset($ds->id)->sources;
        $this->assertSame('data extraction API', $sources['entity_type']);
        $this->assertArrayNotHasKey('entity_terms', $sources, 'the old kind\'s words go with it');
        $this->assertSame('returns structured data from web pages', $sources['understanding']['criteria']);

        $this->expectException(\InvalidArgumentException::class);
        $svc->editUnderstanding($svc->getPlan($ds->id)->id, 'competitors', 'x');
    }
}
