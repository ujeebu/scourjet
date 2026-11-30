<?php

namespace App\Test\Http;

use App\Controllers\PlanCardController;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, RunStage, SearchState, Template, WorkspaceContext};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{FirstLook, InlineSearchStarter, PlanDrafter, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter, TemplateStore, UnderstoodSynthesizer, Workbook};
use App\Lib\Harvester\Strictness;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Understander};
use App\Test\Support\CommittedSwitches;

/**
 * A first look, then the person changes what the plan assumed (Simo, 2026-11-29: "yes, fix it then turn it on"): before the run
 * the card plans again as before any run. The same session goes on, no run of its own is started: the look's rows stay, each
 * judged again under the new plan's checks (LookJudge): the ones it rejects cut, reversibly, saying the plan changed, the ones
 * that fit kept as the run's first, the person's own marks left alone. No new look is offered or taken (one look a session,
 * taken only when the person asks). Once a run has started (Proceed), the choices are locked as before. Fakes only: the reading,
 * the setup, the draft, the passes and the row-kind check are scripted; no AI, no network.
 */
final class LookReplanTest extends ScourjetHttpTestCase
{
    use CommittedSwitches;

    private const REQUEST = 'Find tools that collect data from the web (search, crawling, scraping) and return it as structured data';
    private const READING = ['named' => [], 'lookups' => [], 'kind' => 'web data tool', 'kind_plural' => 'web data tools',
        'criteria' => 'collects data from the web and returns it as structured data', 'confidence' => 'medium',
        'reason' => 'How far "structured data" goes is a guess', 'assumptions' => [['about' => 'scope', 'label' => 'Scope',
            'chose' => 'All web data collection tools', 'alternatives' => ['Only AI search APIs', 'Only tools that output tables'], 'question' => 'Which tools count?']]];

    private RunService $svc;
    private object $synth;
    private FakeLlm $kinds;
    /** @var \ArrayObject<int, list<array{0: string, 1: string}>> the rows each pass writes, in order (none past the list) */
    private \ArrayObject $passes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        putenv(Strictness::FEATURES_ENV . '=understand_first');
        $this->passes = new \ArrayObject([[['Apify', 'Web scraping and automation platform'], ['Zyte', 'Web scraping API'],
            ['Exa', 'AI search API whose Websets build tables of companies'], ['Kadoa', 'Turns websites into structured tables'],
            ['Parseur', 'Extracts data from emails and PDFs']]]);
        $this->kinds = new FakeLlm();
        $this->svc = $this->service();
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    public function test_after_a_look_a_changed_choice_plans_again_in_the_same_session_and_judges_the_looks_rows_again(): void
    {
        $id = $this->looked();
        $look = $this->svc->runs($id)[0];
        $before = $this->state($id);
        $this->assertSame(['waiting', 1, [$look->id]], [$before->status, $before->passes, FirstLook::looks($before)]);
        $this->assertTrue($this->svc->canReplan($id), 'before the run: the plan changes and plans again');
        $card = PlanCardController::inline($this->svc, $id);
        $this->assertStringContainsString('<h3 id="pc-title">Before the run</h3>', $card);
        $this->assertStringContainsString('aria-label="Change scope"', $card, 'its choices change in place');
        $this->assertStringContainsString('Plan again', $card);
        // The person cut one row themselves before changing the plan: theirs, never judged again.
        $parseur = $this->row($id, 'Parseur');
        $this->svc->markRowsWithBefore($id, [$parseur->id], 'cut', [$parseur->id => 'Reads documents'], [$parseur->id => 'wrong_entity'], 'local');
        $plan = $this->svc->getPlan($id)->id;

        // The new plan's check of the look's rows: two of them are not what the plan now asks for.
        $this->kinds->pushExtract(['verdicts' => [
            ['index' => 0, 'row_kind' => 'web scraping platform', 'same_kind' => 'no', 'quote' => 'Web scraping and automation platform', 'confidence' => 0.95],
            ['index' => 1, 'row_kind' => 'web scraping API', 'same_kind' => 'no', 'quote' => 'Web scraping API', 'confidence' => 0.95],
            ['index' => 2, 'row_kind' => 'web data tool', 'same_kind' => 'yes', 'quote' => 'Websets build tables', 'confidence' => 0.9],
            ['index' => 3, 'row_kind' => 'web data tool', 'same_kind' => 'yes', 'quote' => 'structured tables', 'confidence' => 0.9],
        ]]);
        $out = $this->htmx('/datasets/' . $id . '/plan-card/assumed', ['id' => 'scope-1', 'choice' => 'Only tools that output tables']);
        $this->assertStringContainsString('Planning again with your choice.', $out);

        // A new plan, with the person's choice.
        $this->assertNotSame($plan, $this->svc->getPlan($id)->id);
        $this->assertCount(2, $this->synth->read);
        $this->assertSame('Only tools that output tables', $this->synth->read[1]->chosen()[0]['chose']);
        $this->assertStringContainsString('Only tools that output tables', (string) $this->kinds->promptText(1), 'the rows judged under the new plan\'s scope');
        $this->assertStringNotContainsString('Parseur', (string) $this->kinds->promptText(1), 'a row the person marked is never asked about');

        // The same session, no run of its own: only looks have run.
        $after = $this->state($id);
        $this->assertSame($before->id, $after->id, 'the session goes on');
        $this->assertTrue(FirstLook::onlyLooks($this->svc->runs($id)), 'no run 2 was started');
        $this->assertTrue(FirstLook::beforeTheRun($after));
        $this->assertSame('waiting', $after->status);
        $this->assertSame([$look->id], array_slice(FirstLook::looks($after), 0, 1), 'the first look is still the session\'s');
        $this->assertGreaterThanOrEqual($before->credits, $after->credits, 'what the look spent still counts');

        // The look's rows: judged again.
        $cut = 'Cut when the plan changed: another kind of thing: ';
        $this->assertSame(['cut', $cut . 'web scraping platform, not web data tool', null, true],
            [($r = $this->row($id, 'Apify'))->reviewState, $r->reviewReason, $r->reviewCode, $r->notes['relevance']['replanned'] ?? null]);
        $this->assertSame(['cut', $cut . 'web scraping API, not web data tool'], [($r = $this->row($id, 'Zyte'))->reviewState, $r->reviewReason]);
        $this->assertSame(['pending', 'pending'], [$this->row($id, 'Exa')->reviewState, $this->row($id, 'Kadoa')->reviewState], 'the rows that fit stay');
        $this->assertSame(['cut', 'Reads documents', 'wrong_entity'], [($r = $this->row($id, 'Parseur'))->reviewState, $r->reviewReason, $r->reviewCode], 'the person\'s cut is theirs');
        $this->assertSame(2, $after->kept, 'the run counts the rows that fit as its first');

        // The card shows the new plan, before the run.
        $card = PlanCardController::inline($this->svc, $id);
        $this->assertStringContainsString('<h3 id="pc-title">Before the run</h3>', $card);
        $this->assertStringContainsString('Planned again with your change.', $card);
        $this->assertMatchesRegularExpression('#id="pc-chosen"><dt>You chose<span class="pc-tag">Changed</span></dt>.*?Only tools that output tables#s', $card, 'the person\'s choice, marked as changed');
    }

    public function test_after_a_replan_no_new_look_is_taken_or_offered_and_the_card_shows_the_looks_rows(): void
    {
        $id = $this->looked();
        $this->kinds->pushExtract(['verdicts' => []]);
        $this->passes->append([['Browse AI', 'Robots that scrape sites into spreadsheets']]);
        $this->htmx('/datasets/' . $id . '/plan-card/assumed', ['id' => 'scope-1', 'choice' => 'Only tools that output tables']);
        $s = $this->state($id);
        $runs = $this->svc->runs($id);
        $this->assertCount(1, $runs, 'no second look by itself');
        $this->assertTrue(FirstLook::onlyLooks($runs));
        $this->assertSame([FirstLook::SHOWN, $runs[0]->id, [$runs[0]->id]], [$s->sample['state'], $s->sample['run'], FirstLook::looks($s)]);
        $this->assertFalse(FirstLook::offered($s), 'one look a session');
        $this->assertTrue($this->svc->canReplan($id), 'still before the run');
        // The card: the first look's rows, as the new plan judged them; no run number before the run.
        $wb = (new Workbook($this->svc))->snapshot($id)['state'];
        $this->assertSame(['Apify', 'Zyte', 'Exa', 'Kadoa', 'Parseur'], array_map(static fn(array $r): string => $r['cells'][0], $wb['look']['rows']));
        $this->assertNull($wb['run']);
        $this->assertSame(1, $wb['nextRun'], 'the run after the look is run 1');
        $this->assertTrue($wb['looked']);
        $card = PlanCardController::inline($this->svc, $id);
        $this->assertStringContainsString('<h3 id="pc-title">Before the run</h3>', $card);
        $this->assertStringNotContainsString('data-pc-look-first', $card);
        $page = (string) $this->get('/datasets/' . $id)->getBody();
        $this->assertStringContainsString('The plan for the run', $page);
        $this->assertStringNotContainsString('Run 2', $page);
    }

    public function test_a_replan_to_a_sure_reading_takes_no_new_look_and_shows_the_looks_rows_judged_again(): void
    {
        $id = $this->looked();
        // The person's words make the request clear: read again, sure.
        $this->readings->pushExtract(['confidence' => 'high', 'assumptions' => []] + self::READING);
        $this->kinds->pushExtract(['verdicts' => [['index' => 0, 'row_kind' => 'web scraping platform', 'same_kind' => 'no', 'quote' => 'Web scraping', 'confidence' => 0.95]]]);
        $this->assertTrue($this->svc->replanWith($id, 'only tools that build tables, like Exa Websets'));
        $s = $this->state($id);
        $this->assertCount(1, $this->svc->runs($id), 'no new look: the reading is sure');
        $this->assertSame(['waiting', FirstLook::SHOWN], [$s->status, $s->sample['state']]);
        $wb = (new Workbook($this->svc))->snapshot($id)['state'];
        $this->assertSame(FirstLook::SHOWN, $wb['look']['state'], 'the card shows the look\'s rows, judged again');
        $apify = array_values(array_filter($wb['look']['rows'], static fn(array $r): bool => $r['cells'][0] === 'Apify'))[0];
        $this->assertSame(['cut', 'Cut when the plan changed: another kind of thing: web scraping platform, not web data tool'], [$apify['state'], $apify['reason']]);
        $card = PlanCardController::inline($this->svc, $id);
        $this->assertStringContainsString('<h3 id="pc-title">Before the run</h3>', $card);
        $this->assertStringContainsString('<p class="hint">The run starts when you proceed and keeps these rows.</p>', $card);
    }

    public function test_once_the_run_started_the_choices_are_locked_as_before(): void
    {
        $id = $this->looked();
        $this->passes->append([['Browse AI', 'Robots that scrape sites into spreadsheets']]);
        $this->svc->searchLoop()->approve($id);   // Proceed: the run's own pass
        $this->assertFalse(FirstLook::onlyLooks($this->svc->runs($id)));
        $this->svc->updateDataset($id, ['search' => $this->state($id)->with(['status' => 'waiting', 'pending' => ['step' => 'Pass 3', 'review' => true]])->toArray()]);
        $this->assertFalse($this->svc->canReplan($id), 'a run has started: no re-plan');
        $this->assertFalse($this->svc->changeAssumption($id, 'scope-1', 'Only tools that output tables'));
        $card = PlanCardController::inline($this->svc, $id);
        $this->assertStringNotContainsString('aria-label="Change scope"', $card, 'its choices are shown, not changed');
        $this->assertStringNotContainsString('Before the run', $card);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private FakeLlm $readings;

    /**
     * The search asked its question, the person used the best guesses, and took the first look the card offered (5 rows, each
     * checked as one of its kind): its id.
     */
    private function looked(): string
    {
        $this->readings->pushExtract(self::READING);
        $this->kinds->pushExtract(['verdicts' => array_map(static fn(int $i): array => ['index' => $i, 'row_kind' => 'web data tool', 'same_kind' => 'yes',
            'quote' => 'x', 'confidence' => 0.9], range(0, 4))]);
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), self::REQUEST);
        $this->assertSame(['scope-1'], array_column(Assignment::pendingQuestions((array) $this->state($ds->id)->pending), 'id'), 'its question first');
        $this->assertTrue($this->svc->skipQuestions($ds->id));
        $this->assertTrue(FirstLook::offered($this->state($ds->id)), 'the card offers the look');
        $this->svc->searchLoop()->lookFirst($ds->id);
        $s = $this->state($ds->id);
        $this->assertSame([FirstLook::SHOWN, 'waiting'], [$s->sample['state'] ?? null, $s->status], 'the look ran, the card waits');
        $this->assertCount(5, $this->svc->rows($ds->id));
        return $ds->id;
    }

    private function service(): RunService
    {
        $this->synth = new class implements UnderstoodSynthesizer {
            /** @var list<Assignment> */
            public array $read = [];
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                return self::draft($prompt, []);
            }
            public function synthesizeUnderstood(string $prompt, ?Template $hint, array $requiredColumns, Assignment $assignment, ?string $location = null): array
            {
                $this->read[] = $assignment;
                return self::draft($prompt, $assignment->applyToSources(['search_terms' => ['web data to table tools']]));
            }
            private static function draft(string $prompt, array $sources): array
            {
                return ['name' => 'Web data tools', 'objective' => $prompt,
                    'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'what_it_does', 'type' => 'string']],
                    'sources' => ['mode' => 'search'] + $sources, 'providers' => [], 'dedupKey' => ['name'], 'budget' => []];
            }
        };
        $this->readings = new FakeLlm();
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
        $executor = new class($this->passes) implements RunExecutor {
            private int $n = 0;
            public function __construct(private \ArrayObject $passes) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $rows = $this->passes[$this->n++] ?? [];
                $onEvent(RunStage::Search, 'progress', 'searching', 4.0, []);
                foreach ($rows as [$name, $what]) { $onRow(['name' => $name, 'what_it_does' => $what], ['url' => 'https://' . strtolower(str_replace(' ', '', $name)) . '.example/']); }
                return ['credits' => 4.0, 'stopReason' => 'complete'];
            }
        };
        $starter = new class implements SearchStarter {
            public ?SearchStarter $inner = null;
            public function dispatch(string $datasetId): void { $this->inner?->dispatch($datasetId); }
        };
        $svc = RunServiceFactory::compose(
            templates: $templates,
            datasets: new FileDatasetRepository($this->tmpDir . '/datasets'),
            plans: new FilePlanVersionRepository($this->tmpDir . '/plans'),
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->tmpDir . '/runs'),
            runEvents: new FileRunEventRepository($this->tmpDir . '/events'),
            rows: new FileRowRepository($this->tmpDir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $executor,
            synthesizer: $this->synth,
            lockDir: $this->tmpDir . '/locks',
            searchStarter: $starter,
            understander: new Understander(new AssignmentReader($this->readings, 'm')),
            kindCheck: new KindCheck($this->kinds),
        );
        $starter->inner = new InlineSearchStarter(static fn() => $svc);
        return $svc;
    }

    private function htmx(string $path, array $body): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body)->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function state(string $id): SearchState
    {
        return SearchState::fromArray($this->svc->getDataset($id)->search);
    }

    private function row(string $id, string $name): DatasetRow
    {
        foreach ($this->svc->rows($id, ['includeCut' => true]) as $r) { if (($r->fields['name'] ?? '') === $name) { return $r; } }
        throw new \RuntimeException('no row ' . $name);
    }
}
