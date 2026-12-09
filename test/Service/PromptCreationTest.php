<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunStage, SearchState, Template, WorkspaceContext};
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{DatasetSynthesizer, InlineSearchStarter, PlanDrafter, RunExecutor, RunService, RunServiceFactory, SearchStarter, TemplateStore};
use PHPUnit\Framework\TestCase;

final class PromptCreationTest extends TestCase
{
    private string $dir;
    /** @var ?\Closure(string $what, string $datasetId):void */
    private ?\Closure $observe = null;
    /** The service's search starter; a test swaps what it does through ->inner. */
    private ?SearchStarter $starter = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_prompt_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private const SCHEMA = [
        ['name' => 'company', 'type' => 'string', 'required' => true],
        ['name' => 'website', 'type' => 'url', 'required' => false],
    ];

    /** Fake synthesizer: records each call; throws $fail (once per entry) before answering. */
    private function synth(array $fail = []): DatasetSynthesizer
    {
        $probe = fn(string $w) => $this->observe !== null && ($this->observe)($w);
        return new class($fail, $probe) implements DatasetSynthesizer {
            /** @var list<array{prompt:string, hint:?Template, required:list<string>}> */
            public array $calls = [];
            public function __construct(private array $fail, private \Closure $probe) {}
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                $this->calls[] = ['prompt' => $prompt, 'hint' => $hint, 'required' => $requiredColumns];
                ($this->probe)('synthesize');
                if ($this->fail !== []) {
                    throw array_shift($this->fail);
                }
                return [
                    'name' => 'Synth name', 'objective' => 'Synth objective: ' . $prompt,
                    'schema' => [
                        ['name' => 'company', 'type' => 'string', 'required' => true],
                        ['name' => 'website', 'type' => 'url', 'required' => false],
                    ],
                    'sources' => ['mode' => 'search', 'search_terms' => ['saas companies']],
                    'providers' => [], 'dedupKey' => ['company'],
                    'budget' => ['plateau_patience' => 3, 'max_credits' => 99999, 'max_cycles' => 7],
                ];
            }
        };
    }

    /** One pass: two rows, then the engine plateaus (search finishes after pass 1). */
    private function executor(): RunExecutor
    {
        return new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                $onRow(['company' => 'Acme', 'website' => 'https://acme.example'], ['url' => 'https://acme.example']);
                $onRow(['company' => 'Beta', 'website' => 'https://beta.example'], ['url' => 'https://beta.example']);
                return ['credits' => 0.0, 'stopReason' => 'unproductive_sources'];
            }
        };
    }

    private function service(DatasetSynthesizer $synth): RunService
    {
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'phone']])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };
        $probe = fn(string $w) => $this->observe !== null && ($this->observe)($w);
        $drafter = new class($probe) implements PlanDrafter {
            public function __construct(private \Closure $probe) {}
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array {
                ($this->probe)('draft');
                return ['queries' => ['saas companies'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        $svc = RunServiceFactory::compose(
            templates: $templates,
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new class(new FilePlanVersionRepository($this->dir . '/pv'), $probe) implements \App\Lib\Harvester\Repository\PlanVersionRepository {
                public function __construct(private FilePlanVersionRepository $inner, private \Closure $probe) {}
                public function save(PlanVersion $p): void { if ($p->status === \App\Lib\Harvester\Domain\PlanStatus::Approved) { ($this->probe)('approve'); } $this->inner->save($p); }
                public function find(string $id): ?PlanVersion { return $this->inner->find($id); }
                public function forDataset(string $datasetId): array { return $this->inner->forDataset($datasetId); }
            },
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $this->executor(),
            synthesizer: $synth,
            lockDir: $this->dir . '/locks',
            searchStarter: $this->starter = new class implements SearchStarter {
                public ?SearchStarter $inner = null;
                public function dispatch(string $datasetId): void { $this->inner?->dispatch($datasetId); }
            },
        );
        $this->starter->inner = new InlineSearchStarter(static fn() => $svc);
        return $svc;
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    /**
     * Planning ends at the plan-ready card: the search waits on Proceed and no pass has run; then
     * Proceed starts pass 1. @return SearchState after Proceed
     */
    private function proceed(RunService $svc, string $id): SearchState
    {
        $ready = $this->state($svc, $id);
        $this->assertSame('waiting', $ready->status, 'a new search waits on its plan-ready card');
        $this->assertTrue((bool) ($ready->pending['review'] ?? false));
        $this->assertSame('Pass 1', $ready->pending['step'] ?? null);
        $this->assertCount(0, $svc->runs($id), 'no pass runs before Proceed');
        $svc->searchLoop()->approve($id);
        $after = $this->state($svc, $id);
        $this->assertContains($after->status, ['running', 'done']);
        return $after;
    }

    public function test_blank_prompt_is_rejected(): void
    {
        $svc = $this->service($this->synth());
        $this->expectException(\InvalidArgumentException::class);
        $svc->createFromPrompt(WorkspaceContext::default(), '   ');
    }

    public function test_prompt_creates_planning_search_then_runs_first_pass(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);
        $prompt = 'SaaS companies in Lisbon with their websites and the year they were founded, please';

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), $prompt);

        $fresh = $svc->getDataset($ds->id);
        $this->assertSame('prompt', $fresh->templateKey);
        $this->proceed($svc, $ds->id);
        $this->assertSame(self::SCHEMA, $fresh->schema);
        $this->assertSame('Synth name', $fresh->name);
        $this->assertSame(['company'], $fresh->dedupKey);
        $this->assertSame($prompt, $synth->calls[0]['prompt']);
        $this->assertNull($synth->calls[0]['hint']);
        $this->assertNotNull($svc->approvedPlan($ds->id));

        $searchId = $this->state($svc, $ds->id)->id;
        $tagged = array_filter($svc->runs($ds->id), fn($r) => ($r->summary['search_id'] ?? null) === $searchId);
        $this->assertCount(1, $tagged);
    }

    public function test_the_request_is_kept_as_written_after_the_drafter_rewrites_the_objective(): void
    {
        $svc = $this->service($this->synth());
        $prompt = "Leads (emails preferably) of companies that would buy a web data API, not the ones selling one";
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), $prompt);
        $this->assertSame($prompt, $svc->getDataset($ds->id)->request);
        $this->proceed($svc, $ds->id);
        $fresh = $svc->getDataset($ds->id);
        $this->assertSame('Synth objective: ' . $prompt, $fresh->objective);
        $this->assertSame($prompt, $fresh->request);
        // Stored only when there is one: a search made before it was kept reads back as before.
        $this->assertSame($prompt, $fresh->toArray()['request']);
        $old = Dataset::fromArray(array_diff_key($fresh->toArray(), ['request' => true]));
        $this->assertSame('', $old->request);
        $this->assertArrayNotHasKey('request', $old->toArray());
    }

    public function test_columns_defined_up_front_are_required_columns_for_the_synthesizer(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'SaaS companies in Lisbon', 'leads', [], ['Company', ' Founded ', 'company', '']);

        $this->assertSame(['Company', 'Founded'], $synth->calls[0]['required'], 'trimmed, blanks and repeats dropped, order kept');
        $this->assertNull($synth->calls[0]['hint'], 'the user columns replace the example template columns');
        $this->assertNotNull($svc->approvedPlan($ds->id));
    }

    public function test_user_columns_are_visible_as_the_provisional_schema_while_planning(): void
    {
        $svc = $this->service($this->synth());
        $this->starter->inner = new class implements \App\Lib\Harvester\Service\SearchStarter {
            public function dispatch(string $datasetId): void {}
        };

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'SaaS companies in Lisbon', null, [], ['Company', 'Founded']);

        $this->assertSame(['Company', 'Founded'], array_column($svc->getDataset($ds->id)->schema, 'name'));
    }

    public function test_when_the_synthesizer_fails_the_schema_is_the_users_columns_as_strings_and_planning_continues(): void
    {
        $svc = $this->service($this->synth([new \RuntimeException('LLM down')]));

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'SaaS companies in Lisbon', null, [], ['Company', 'Founded']);

        $fresh = $svc->getDataset($ds->id);
        $this->assertSame([
            ['name' => 'Company', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'Founded', 'type' => 'string', 'required' => false],
        ], $fresh->schema);
        $this->assertSame(['Company'], $fresh->dedupKey);
        $this->proceed($svc, $ds->id);
        $this->assertNotNull($svc->approvedPlan($ds->id));
    }

    public function test_planning_state_is_saved_before_the_starter_runs(): void
    {
        $svc = $this->service($this->synth());
        $box = new \ArrayObject();
        $this->starter->inner = new class($svc, $box) implements \App\Lib\Harvester\Service\SearchStarter {
            public function __construct(private RunService $svc, private \ArrayObject $box) {}
            public function dispatch(string $datasetId): void { $this->box['seen'] = $this->svc->getDataset($datasetId); }
        };
        $prompt = str_repeat('abcdefghij', 8);   // 80 chars

        $svc->createFromPrompt(WorkspaceContext::default(), $prompt, 'leads');

        $seen = $box['seen'] ?? null;
        $this->assertInstanceOf(Dataset::class, $seen);
        $this->assertSame('prompt', $seen->templateKey);
        $this->assertSame($prompt, $seen->objective);
        $this->assertSame(substr($prompt, 0, 59) . '…', $seen->name, 'a long request names the search shortened, with an ellipsis');
        $this->assertSame([['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'phone']], $seen->schema);
        $this->assertSame('planning', SearchState::fromArray($seen->search)->status);
    }

    public function test_planner_stage_advances_through_planning_and_is_cleared_on_begin(): void
    {
        $box = new \ArrayObject();
        $seen = new \ArrayObject();
        $this->observe = function (string $what) use ($box, $seen): bool {
            $p = SearchState::fromArray($box['svc']->getDataset($box['id'])->search)->planner;
            $seen[$what] = ($p['stage'] ?? null) . '@' . (isset($p['stage_at']) && $p['stage_at'] >= time() - 60 ? 'now' : 'unset');
            return true;
        };
        $svc = $this->service($this->synth());
        $this->starter->inner = new class implements \App\Lib\Harvester\Service\SearchStarter {
            public function dispatch(string $datasetId): void {}
        };
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Vegan restaurants in Berlin');
        $box['svc'] = $svc; $box['id'] = $ds->id;
        $this->assertNull($this->state($svc, $ds->id)->planner['stage'] ?? null);   // dispatched, not claimed

        $svc->planAndBegin($ds->id);

        $this->assertSame(
            ['synthesize' => 'choosing_sources@now', 'draft' => 'drafting_plan@now', 'approve' => 'starting@now'],
            $seen->getArrayCopy(),
        );
        $after = $this->state($svc, $ds->id);
        $this->assertNull($after->planner);   // begin() replaced the planning state
        $this->assertNotSame('planning', $after->status);
    }

    public function test_template_hint_reaches_synthesizer(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);

        $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat', 'leads');

        $hint = $synth->calls[0]['hint'];
        $this->assertInstanceOf(Template::class, $hint);
        $this->assertSame([['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'phone']], $hint->schema);
    }

    public function test_synthesizer_failure_stops_search_with_retryable_error(): void
    {
        $svc = $this->service($this->synth([new \RuntimeException('bad config')]));

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');

        $s = $this->state($svc, $ds->id);
        $this->assertSame('stopped', $s->status);
        $this->assertSame('planning_failed', $s->error);
        $this->assertSame('planning_failed', $s->stopReason);
        $this->assertSame([], $svc->runs($ds->id));
    }

    public function test_llm_layer_failure_is_reported_as_llm_unavailable(): void
    {
        $svc = $this->service($this->synth([new \Taphra\Ai\AiException('AI provider error: overloaded')]));

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');

        $s = $this->state($svc, $ds->id);
        $this->assertSame('stopped', $s->status);
        $this->assertSame('planning_failed', $s->error);
        $this->assertSame('llm_unavailable', $s->stopReason);
    }

    public function test_retry_planning_recovers(): void
    {
        $synth = $this->synth([new \RuntimeException('transient')]);
        $svc = $this->service($synth);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat', null, ['max_rows' => 42]);
        $this->assertSame('stopped', $this->state($svc, $ds->id)->status);

        $svc->retryPlanning($ds->id);

        $s = $this->state($svc, $ds->id);
        $s = $this->proceed($svc, $ds->id);
        $this->assertNull($s->error);
        $this->assertSame(42, $s->limits['max_rows']);
        $this->assertCount(2, $synth->calls);
        $this->assertCount(1, $svc->runs($ds->id));
    }

    public function test_retry_planning_ignores_a_search_that_did_not_fail_planning(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $before = $this->state($svc, $ds->id);

        $svc->retryPlanning($ds->id);

        $this->assertSame($before->toArray(), $this->state($svc, $ds->id)->toArray());
        $this->assertCount(1, $synth->calls);
    }

    public function test_user_limits_override_defaults(): void
    {
        $svc = $this->service($this->synth());

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat', null, ['max_rows' => 25, 'max_credits' => 100]);

        $l = $this->state($svc, $ds->id)->limits;
        $this->assertSame(25, $l['max_rows']);
        $this->assertSame(100, $l['max_credits']);
        $this->assertSame(SearchState::defaultLimits()['max_passes'], $l['max_passes']);
    }

    public function test_the_credits_given_on_the_home_form_are_the_search_s_budget(): void
    {
        // Seen live: "Ask me past 20,000" typed on the home form, the hidden cap left at 3,000 ended the search there unasked.
        $svc = $this->service($this->synth());
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat', null, ['max_rows' => 10000, 'ask_credits' => 20000]);
        $l = $this->state($svc, $ds->id)->limits;
        $this->assertSame([20000, 20000], [$l['max_credits'], $l['ask_credits']]);
        $this->assertSame([20000, 20000], [$svc->getDataset($ds->id)->budget['max_credits'], $svc->getDataset($ds->id)->budget['ask_credits']]);
        // A cap given alone, under the default "Ask me past": the search asks at that cap.
        $capped = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Fes', null, ['max_credits' => 100]);
        $this->assertSame([100, 100], [$this->state($svc, $capped->id)->limits['max_credits'], $this->state($svc, $capped->id)->limits['ask_credits']]);
    }

    public function test_without_an_llm_the_factory_service_stops_with_llm_unavailable(): void
    {
        // RunServiceProvider with no ANTHROPIC_API_KEY builds exactly this: no LLM, default dispatcher.
        $svc = RunServiceFactory::fileBacked($this->dir);

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');

        $s = $this->state($svc, $ds->id);
        $this->assertSame('stopped', $s->status);
        $this->assertSame('planning_failed', $s->error);
        $this->assertSame('llm_unavailable', $s->stopReason);
    }

    public function test_factory_spawns_planning_when_runs_are_spawned_and_plans_inline_otherwise(): void
    {
        $starter = static fn(RunService $svc): ?object => $svc->searchStarter();
        $llm = new \App\Lib\Harvester\Llm\FakeLlm();

        $this->assertInstanceOf(\App\Lib\Harvester\Service\SpawnSearchStarter::class, $starter(RunServiceFactory::fileBacked($this->dir, $llm)));
        $this->assertInstanceOf(InlineSearchStarter::class, $starter(RunServiceFactory::fileBacked($this->dir, $llm, null, false)));
        $this->assertInstanceOf(InlineSearchStarter::class, $starter(RunServiceFactory::fileBacked($this->dir)));
    }

    public function test_config_synthesizer_maps_job_config_and_passes_the_hint_in_the_prompt(): void
    {
        $llm = (new \App\Lib\Harvester\Llm\FakeLlm())->pushExtract([
            'objective' => 'Dentists in Rabat with phone numbers',
            'schema'    => [['name' => 'name', 'type' => 'string', 'required' => true, 'priority' => 'high'], ['name' => 'phone', 'type' => 'phone', 'validator' => 'phone:MA']],
            'sources'   => ['search_terms' => ['dentiste rabat']],
            'dedup_key' => ['name+phone'],
            'providers' => ['serp' => ['ujeebu-prod']],
        ]);
        $synth = new \App\Lib\Harvester\Service\ConfigDatasetSynthesizer(new \App\Lib\Harvester\ConfigSynthesizer($llm, 'test-model'));

        $out = $synth->synthesize('dentists in Rabat', new Template('leads', 'Leads', [['name' => 'clinic_name', 'type' => 'string']]));

        $this->assertStringContainsString('clinic_name', $llm->lastUserMessage());
        $this->assertStringContainsString('dentists in Rabat', $llm->lastUserMessage());
        $this->assertSame('dentists in Rabat', $out['name']);
        $this->assertSame('Dentists in Rabat with phone numbers', $out['objective']);
        $this->assertSame([
            ['name' => 'name', 'type' => 'string', 'required' => true, 'priority' => 'high', 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'required' => false, 'priority' => 'med', 'role' => 'contact', 'validator' => 'phone:MA'],
        ], $out['schema']);
        // The request's language and the sources' languages are data on the search (an English request: English).
        // The draft says no entity_type and the repair call answers nothing: said (CS30), the planner's type is used.
        $this->assertSame(['mode' => 'search', 'search_terms' => ['dentiste rabat'], 'entity_type_repair' => 'missing', 'request_language' => 'en', 'languages' => ['en']], $out['sources']);
        $this->assertSame(['serp' => ['ujeebu-prod']], $out['providers']);
        $this->assertSame(['name+phone'], $out['dedupKey']);
        $this->assertSame([], $out['budget']);
    }

    /** A starter that only counts dispatches (the search stays in `planning`). */
    private function countingStarter(): \App\Lib\Harvester\Service\SearchStarter
    {
        return new class implements \App\Lib\Harvester\Service\SearchStarter {
            public array $dispatched = [];
            public function dispatch(string $datasetId): void { $this->dispatched[] = $datasetId; }
        };
    }

    /** Overwrite the planning claim on the stored search. */
    private function setPlanner(RunService $svc, string $id, ?string $token, int $at): void
    {
        $s = $this->state($svc, $id)->with(['planner' => ['token' => $token, 'pid' => 123, 'at' => $at]]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
    }

    public function test_synthesized_budget_only_tunes_plateau_keys(): void
    {
        $svc = $this->service($this->synth());

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');

        $b = $svc->getDataset($ds->id)->budget;
        $this->assertSame(3, $b['plateau_patience']);
        // Spend/size caps come from the SearchState defaults, never from the LLM (99999 / 7).
        $this->assertSame(3000, $b['max_credits']);
        $this->assertArrayNotHasKey('max_cycles', $b, 'no count of runs saved: the search\'s limits are rows, credits and time');
    }

    public function test_home_created_dataset_budget_seeds_search_defaults(): void
    {
        $svc = $this->service($this->synth());
        // The home form posts only max_rows + ask_credits.
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat', null, ['max_rows' => 200, 'ask_credits' => 400]);

        $b = $svc->getDataset($ds->id)->budget;
        $this->assertSame(200, $b['max_rows']);
        $this->assertSame(400, $b['ask_credits']);
        $this->assertSame(3000, $b['max_credits']);
        // The run's time limit is not saved: it sets none, so it runs the default (TimeLimit, 20 minutes), whatever that becomes.
        $this->assertArrayNotHasKey('max_seconds', $b);
        $this->assertSame(1200, \App\Lib\Harvester\Domain\TimeLimit::ofBudget($b));
        $this->assertArrayNotHasKey('max_cycles', $b);
        // The engine budget a pass actually runs with must allow spending.
        $engine = \App\Lib\Harvester\Service\EngineRunExecutor::engineBudget($b);
        $this->assertGreaterThan(0, $engine['max_credits']);
    }

    public function test_budget_edited_while_planning_survives_the_synthesized_write(): void
    {
        $svc = null;
        $inner = $this->synth();
        // A synthesizer during whose LLM call the user saves new limits in Setup.
        $synth = new class($inner, $svc) implements DatasetSynthesizer {
            public function __construct(private DatasetSynthesizer $inner, private ?RunService &$svc) {}
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                foreach ($this->svc->datasets(WorkspaceContext::default()) as $ds) {
                    $this->svc->updateDataset($ds->id, ['budget' => array_replace($ds->budget, ['max_rows' => 42, 'max_credits' => 777])]);
                }
                return $this->inner->synthesize($prompt, $hint, $requiredColumns);
            }
        };
        $svc = $this->service($synth);

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');

        $b = $svc->getDataset($ds->id)->budget;
        $this->assertSame(42, $b['max_rows'], 'the edit made during planning survives');
        $this->assertSame(777, $b['max_credits']);
        $this->assertSame(3, $b['plateau_patience'], 'synthesized plateau keys still merged');
        $this->assertSame(42, $this->state($svc, $ds->id)->limits['max_rows'], 'and the search begins with it');
    }

    public function test_retry_planning_twice_dispatches_once(): void
    {
        $svc = $this->service($this->synth([new \RuntimeException('transient')]));
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $this->assertSame('stopped', $this->state($svc, $ds->id)->status);
        $starter = $this->countingStarter();
        $this->starter->inner = $starter;

        $svc->retryPlanning($ds->id);
        $svc->retryPlanning($ds->id);

        $this->assertSame([$ds->id], $starter->dispatched);
        $this->assertSame('planning', $this->state($svc, $ds->id)->status);
    }

    public function test_second_plan_and_begin_on_a_claimed_search_does_nothing(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);
        $this->starter->inner = $this->countingStarter();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $this->setPlanner($svc, $ds->id, 'other-worker', time());
        $before = $this->state($svc, $ds->id)->toArray();

        $svc->planAndBegin($ds->id);

        $this->assertSame([], $synth->calls);
        $this->assertSame($before, $this->state($svc, $ds->id)->toArray());
        $this->assertSame([], $svc->runs($ds->id));
    }

    public function test_a_stale_claim_is_taken_over(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);
        $this->starter->inner = $this->countingStarter();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $this->setPlanner($svc, $ds->id, 'dead-worker', time() - RunService::PLANNING_STALE_SEC - 1);

        $svc->planAndBegin($ds->id);

        $this->assertCount(1, $synth->calls);
        $this->proceed($svc, $ds->id);
        $this->assertCount(1, $svc->runs($ds->id));
    }

    public function test_fail_planning_without_a_claim_leaves_a_live_worker_alone(): void
    {
        $svc = $this->service($this->synth());
        $this->starter->inner = $this->countingStarter();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $this->setPlanner($svc, $ds->id, 'live-worker', time());

        $svc->failPlanning($ds->id, 'llm_unavailable');
        $svc->failPlanning($ds->id, 'planning_failed', 'someone-else');

        $this->assertSame('planning', $this->state($svc, $ds->id)->status);
    }

    public function test_stale_planning_is_marked_stopped(): void
    {
        $synth = $this->synth();
        $svc = $this->service($synth);
        $this->starter->inner = $this->countingStarter();
        $fresh = $svc->createFromPrompt(WorkspaceContext::default(), 'fresh one');
        $stale = $svc->createFromPrompt(WorkspaceContext::default(), 'dentists in Rabat');
        $this->setPlanner($svc, $stale->id, 'dead-worker', time() - RunService::PLANNING_STALE_SEC - 1);

        $svc->reapStaleRuns($fresh->id);
        $svc->reapStaleRuns($stale->id);

        $this->assertSame('planning', $this->state($svc, $fresh->id)->status);
        $s = $this->state($svc, $stale->id);
        $this->assertSame('stopped', $s->status);
        $this->assertSame('worker_died', $s->error);
        $this->assertSame('planning_failed', $s->stopReason);
        $this->assertNull($s->planner);

        // …and it is retryable.
        $this->starter->inner = new InlineSearchStarter(static fn() => $svc);
        $svc->retryPlanning($stale->id);
        $this->proceed($svc, $stale->id);
        $this->assertCount(1, $synth->calls);
    }
}
