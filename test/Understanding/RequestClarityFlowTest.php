<?php
namespace Test\Understanding;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunStage, SearchState, Template, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Money\Decision;
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{InlineSearchStarter, PlanDrafter, RunExecutor, RunService, RunServiceFactory, SearchStarter, TemplateStore, UnderstoodSynthesizer};
use App\Lib\Harvester\Strictness;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Understander};
use App\Test\Production\TempDir;
use App\Test\Support\ClarityFixture;
use PHPUnit\Framework\TestCase;

/**
 * A search whose reading asks several questions (understand_first on): it waits with them together and spends nothing; the
 * answers plan it with no reading again, the person's choices on the plan; a choice changed on the plan card plans it again;
 * a search made over the API waits on them as one decision. Every AI answer is a fake (ClarityFixture::READING).
 */
final class RequestClarityFlowTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private object $synth;
    private object $starter;
    private FakeLlm $llm;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_clarity_');
        $this->clearSwitches();
        putenv(Strictness::FEATURES_ENV . '=understand_first');
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_clarity_');
    }

    private function service(): RunService
    {
        $this->synth = new class implements UnderstoodSynthesizer {
            /** @var list<Assignment> */
            public array $read = [];
            /** @var list<?Template> the columns suggested to each drafting */
            public array $hints = [];
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                return self::draft($prompt, ['entity_type' => 'price listing', 'search_terms' => ['iPhone 17 Pro 256GB price']]);
            }
            public function synthesizeUnderstood(string $prompt, ?Template $hint, array $requiredColumns, Assignment $assignment, ?string $location = null): array
            {
                $this->read[] = $assignment;
                $this->hints[] = $hint;
                return self::draft($prompt, $assignment->applyToSources(['search_terms' => ['iPhone 17 Pro 256GB price']]));
            }
            private static function draft(string $prompt, array $sources): array
            {
                return ['name' => 'iPhone prices', 'objective' => $prompt,
                    'schema' => [['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'price', 'type' => 'price']],
                    'sources' => ['mode' => 'search'] + $sources, 'providers' => [], 'dedupKey' => ['retailer'], 'budget' => []];
            }
        };
        $this->llm = new FakeLlm();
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
                return ['credits' => 1.0, 'stopReason' => 'unproductive_sources'];
            }
        };
        $this->starter = new class implements SearchStarter {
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
            searchStarter: $this->starter,
            understander: new Understander(new AssignmentReader($this->llm, 'm')),
        );
        $this->starter->inner = new InlineSearchStarter(static fn() => $svc);
        return $svc;
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    public function test_three_questions_wait_together_and_the_answers_plan_with_no_reading_again(): void
    {
        $svc = $this->service();
        $this->llm->pushExtract(ClarityFixture::READING);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), ClarityFixture::REQUEST);
        $s = $this->state($svc, $ds->id);
        $this->assertSame('waiting', $s->status);
        $this->assertSame(['step', 'question', 'review_plan', 'questions'], array_keys($s->pending));
        $this->assertSame('Which condition should count?', $s->pending['question']['text'], 'the first, where a search with one question kept it');
        $this->assertSame(['counts-1', 'counts-2', 'scope-1'], array_column($s->pending['questions'], 'id'));
        $this->assertSame([], $this->synth->read, 'nothing drafted, nothing spent on the search\'s runs');
        $this->assertCount(1, $this->llm->calls, 'one reading');

        $this->assertTrue($svc->answerQuestions($ds->id, ['counts-1' => 'New', 'counts-2' => 'Unlocked', 'scope-1' => 'Apple, Best Buy, Amazon, Currys, Argos']));
        $this->assertCount(1, $this->llm->calls, 'answers about its assumptions: no reading again');
        $this->assertSame('waiting', $this->state($svc, $ds->id)->status);
        $this->assertNotEmpty($this->state($svc, $ds->id)->pending['review'] ?? null, 'planned: on its plan-ready card');
        $a = $this->synth->read[0];
        $this->assertSame(['New', 'Unlocked', 'Apple, Best Buy, Amazon, Currys, Argos'], array_column($a->chosen(), 'chose'));
        $this->assertSame('the iPhone 17 Pro 256 GB offered by a major US or UK retailer; New, Unlocked, Outright price, Apple, Best Buy, Amazon, Currys, Argos', $a->criteria);
        $plan = $svc->getPlan($ds->id);
        $u = Assignment::fromArray($plan->body['understanding']);
        $this->assertFalse($u->settled, 'planned: no longer settled');
        $this->assertSame(['Price', 'Prices as of', 'Languages'], array_column($u->assumed(), 'label'), 'its guesses, for the plan card');
        $this->assertSame([], $u->questions());
        // A second answer (a double click) changes nothing.
        $this->assertFalse($svc->answerQuestions($ds->id, ['New']));
    }

    public function test_a_choice_changed_on_the_plan_plans_again_with_it(): void
    {
        $svc = $this->service();
        $this->llm->pushExtract(ClarityFixture::READING);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), ClarityFixture::REQUEST);
        $svc->answerQuestions($ds->id, ['New', 'Unlocked', 'Any retailer']);
        $first = $svc->getPlan($ds->id)->id;
        $this->assertTrue($svc->changeAssumption($ds->id, 'counts-3', 'Monthly plan price'));
        $this->assertCount(1, $this->llm->calls, 'no reading again: the plan plans with the person\'s choice');
        $this->assertCount(2, $this->synth->read, 'planned again: the setup and the plan drafted again (a change uses AI)');
        $a = $this->synth->read[1];
        $this->assertSame('Monthly plan price', $a->chosen()[2]['chose']);
        $this->assertStringEndsWith('; New, Unlocked, Monthly plan price, Any retailer', $a->criteria);
        $this->assertNotSame($first, $svc->getPlan($ds->id)->id);
        $this->assertNotEmpty($this->state($svc, $ds->id)->pending['review'] ?? null, 'back on its plan-ready card');
        $this->assertFalse($svc->changeAssumption($ds->id, 'counts-9', 'x'), 'no such choice: nothing changes');
    }

    public function test_a_choice_of_what_one_row_is_sets_the_kind_and_the_identity_is_drafted_for_it(): void
    {
        $svc = $this->service();
        $this->llm->pushExtract(['named' => [], 'lookups' => [], 'kind' => 'dentist practice', 'kind_plural' => 'dentist practices',
            'kind_synonyms' => ['dental clinic'], 'criteria' => 'a dentist practice located in Morocco, with a listed name, phone number and website',
            'confidence' => 'medium', 'reason' => 'x', 'assumptions' => [['about' => 'unit', 'label' => 'Row unit',
                'chose' => 'one row per dental practice, with the practice name', 'alternatives' => ['one row per individual dentist'],
                'question' => 'Should each row be a dental practice or an individual dentist?']]]);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Collect dentists operating in Morocco, including their name, phone number, and website');
        $this->assertSame(['unit-1'], array_column(Assignment::pendingQuestions($this->state($svc, $ds->id)->pending), 'id'), 'what one row is is asked first');
        // Answered with its best guess: planned on its plan-ready card.
        $this->assertTrue($svc->answerQuestions($ds->id, ['unit-1' => 'one row per dental practice, with the practice name']));
        $this->assertNotEmpty($this->state($svc, $ds->id)->pending['review'] ?? null, 'planned, on its plan-ready card');
        $this->assertSame('dental practice', $this->synth->read[0]->kind, 'the answer is what one row is');
        $this->assertSame(['Row unit'], array_column($this->synth->read[0]->chosen(), 'label'), 'the person\'s choice, shown on the plan card');
        $this->assertContains('retailer', array_column((array) $svc->getDataset($ds->id)->schema, 'name'), 'the identity drafted for it');

        $this->assertTrue($svc->changeAssumption($ds->id, 'unit-1', 'one row per individual dentist'));
        $a = $this->synth->read[1];
        $this->assertSame('individual dentist', $a->kind, 'the choice is what one row is');
        $this->assertSame('an individual dentist located in Morocco, with a listed name, phone number and website; one row per individual dentist', $a->criteria);
        $hint = array_column((array) ($this->synth->hints[1]?->schema ?? []), 'name');
        $this->assertNotContains('retailer', $hint, 'the identity drafted for the old kind is not suggested again: the drafter names one for the new kind');
        $this->assertContains('price', $hint, 'the other columns are');
    }

    public function test_an_api_search_waits_on_its_questions_as_one_decision(): void
    {
        $svc = $this->service();
        $this->llm->pushExtract(ClarityFixture::READING);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), ClarityFixture::REQUEST, null, ['hold_first_pass' => true]);
        $s = $this->state($svc, $ds->id);
        $this->assertSame('question', $s->pending['kind']);
        $this->assertSame(Decision::id($s->id, 0, 'Understanding the request'), $s->pending['decision_id']);
        $this->assertCount(3, $s->pending['questions']);
        // An old client's one answer: the first question's; the others are planned with their best guess, shown on the plan.
        $this->assertTrue($svc->answerQuestion($ds->id, 'Refurbished'));
        $u = Assignment::fromArray($svc->getDataset($ds->id)->sources['understanding']);
        $this->assertSame(['Condition'], array_column($u->chosen(), 'label'));
        $this->assertSame(['Lock', 'Price', 'Retailers', 'Prices as of', 'Languages'], array_column($u->assumed(), 'label'));
    }
}
