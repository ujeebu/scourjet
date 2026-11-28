<?php
namespace App\Test\Service;

use App\Lib\Harvester\{JobConfig, Planner, PlanTooLong};
use App\Lib\Harvester\Domain\{SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\{ActiveLlmTape, AnswerCut, Llm, LlmRecorder, LlmReplay, LlmReplayedError, TaphraLlm};
use App\Lib\Harvester\Service\{PlanWorkflow, RunServiceFactory, SearchCopy};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * The planner's answer cut at its output limit (live: the startups request's seed queries ran on
 * past 1,000, "climate tech climate <word> Germany") used to stop the search with nothing. It is
 * now asked for once more as a compact plan, its lists bounded, which only happens where the user
 * got nothing before. Cut again, the search stops saying so in plain words, with a retry.
 */
final class PlanTooLongTest extends TestCase
{
    private string $dir;
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->errorLog = ini_set('error_log', '/dev/null');   // the planner's note that it asked again
        $this->dir = \App\Test\Production\TempDir::make('sj_plancut_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        putenv('SJ_PARKED_ON');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        ActiveLlmTape::swap(null);
        AI::reset();
        putenv('SCOURJET_STORAGE');
        putenv('SJ_PARKED_ON');
        \App\Test\Production\TempDir::remove($this->dir, 'sj_plancut_');
    }

    /** An Llm answering each extract with the next of $answers (a Throwable is thrown); the calls are kept. */
    private static function llm(array $answers): Llm
    {
        return new class($answers) implements Llm {
            public array $calls = [];
            public function __construct(private array $answers) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->calls[] = compact('schema', 'messages', 'opts');
                $a = array_shift($this->answers);
                if ($a instanceof \Throwable) { throw $a; }
                return $a;
            }
        };
    }

    private static function config(): JobConfig
    {
        return JobConfig::fromArray(['objective' => 'Climate tech startups in Germany with name, city and website',
            'schema' => [['name' => 'startup_name', 'type' => 'string', 'required' => true]], 'sources' => ['mode' => 'search', 'languages' => ['en']]]);
    }

    /** A runaway list: $n different queries, each the last with one word swapped. */
    private static function runaway(int $n): array
    {
        return array_map(static fn(int $i): string => 'climate tech climate ' . ['hub', 'cluster', 'network', 'alliance'][$i % 4] . ' Germany ' . intdiv($i, 4), range(0, $n - 1));
    }

    public function test_an_answer_cut_at_the_output_limit_is_asked_again_as_a_compact_plan(): void
    {
        $compact = ['entity_type' => 'climate tech startup', 'seed_queries' => ['climate tech startups Berlin', 'Climate Tech  Startups Berlin ', ...self::runaway(60)],
            'serp_inputs' => array_fill(0, 30, ['query' => 'climate startups', 'search_type' => 'news']), 'steps' => array_fill(0, 9, ['tool' => 'read.page', 'purpose' => 'read'])];
        $llm = self::llm([new AnswerCut(16000), $compact]);

        $plan = (new Planner($llm, 'claude-haiku-4-5-20251001'))->plan(self::config());

        $this->assertCount(2, $llm->calls, 'asked once more');
        [$first, $again] = $llm->calls;
        $this->assertArrayNotHasKey('maxItems', $first['schema']['properties']['seed_queries'], 'the first answer is asked for as always');
        $this->assertStringNotContainsString('COMPACT PLAN', $first['messages'][0]['content']);
        $this->assertSame(40, $again['schema']['properties']['seed_queries']['maxItems']);
        $this->assertSame(20, $again['schema']['properties']['serp_inputs']['maxItems']);
        $this->assertStringContainsString('COMPACT PLAN', $again['messages'][0]['content']);
        $this->assertStringContainsString('at most 40 seed_queries, at most 20 serp_inputs', $again['messages'][0]['content']);
        $this->assertSame($first['messages'][1], $again['messages'][1], 'the same request');
        $this->assertSame(Planner::COMPACT_MAX_TOKENS, $again['opts']['max_tokens']);
        $this->assertSame(0.0, $again['opts']['temperature'], 'drafted as deterministically as before');
        // The compact answer is kept to its bounds: 40 different seed queries (a repeat dropped first), 20 typed searches.
        $seeds = array_values(array_filter($plan->seedQueries, 'is_string'));
        $this->assertSame(['climate tech startups Berlin', ...array_slice(self::runaway(60), 0, 39)], $seeds);
        $this->assertCount(20, array_filter($plan->seedQueries, 'is_array'));
        $this->assertCount(6, $plan->steps);
    }

    public function test_an_answer_cut_twice_stops_the_plan_and_any_other_failure_is_not_asked_again(): void
    {
        try {
            (new Planner(self::llm([new AnswerCut(16000), new AnswerCut(8000)]), 'm'))->plan(self::config());
            $this->fail('cut twice');
        } catch (PlanTooLong $e) {
            $this->assertTrue(AnswerCut::is($e->getPrevious()));
        }
        $llm = self::llm([new \Taphra\Ai\AiException('AI provider error: overloaded'), ['seed_queries' => ['q']]]);
        try {
            (new Planner($llm, 'm'))->plan(self::config());
            $this->fail('an unavailable model fails as before');
        } catch (\Taphra\Ai\AiException) {
            $this->assertCount(1, $llm->calls, 'only a cut answer is asked again');
        }
    }

    public function test_a_normal_plan_is_kept_whole_and_to_its_list_bounds_only_with_the_parked_change_on(): void
    {
        $answer = ['seed_queries' => self::runaway(164), 'serp_inputs' => array_fill(0, 56, ['query' => 'q', 'search_type' => 'maps'])];
        $off = (new Planner(self::llm([$answer]), 'm'))->plan(self::config());
        $this->assertCount(164 + 56, $off->seedQueries, 'off: every entry, as before');

        putenv('SJ_PARKED_ON=plan_list_bounds');
        $on = (new Planner(self::llm([$answer]), 'm'))->plan(self::config());
        $this->assertCount(Planner::LIST_BOUNDS['seed_queries'] + Planner::LIST_BOUNDS['serp_inputs'], $on->seedQueries);
        $this->assertSame(array_slice(self::runaway(164), 0, 80), array_slice($on->seedQueries, 0, 80), 'the first entries, in order');
    }

    /** A provider that answers a drafting call by its schema: the setup (synthesizer), else the planner's next reply. */
    private function model(array $planner): \ArrayObject
    {
        $seen = new \ArrayObject();
        $synth = null;
        foreach (LlmReplay::read(dirname(__DIR__) . '/fixtures/tool-choice/defaults/climate-startups.jsonl.gz') as $e) {
            if (($e['caller'] ?? '') === 'ConfigSynthesizer') { $synth = $e['answer']['parsed']; }
        }
        $p = new class(new \ArrayObject($planner), $synth, $seen) implements ProviderInterface {
            private array $schema = [];
            /** The replies are shared by the copies withOutputSchema() makes. */
            public function __construct(private \ArrayObject $planner, private array $synth, private \ArrayObject $seen) {}
            public function complete(array $messages, array $options = []): array
            {
                if (!isset($this->schema['properties']['seed_queries'])) {
                    return ['content' => json_encode($this->synth), 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 3000, 'output_tokens' => 500]];
                }
                $this->seen->append($options['max_tokens'] ?? null);
                $replies = $this->planner->getArrayCopy();
                $next = array_shift($replies);
                $this->planner->exchangeArray($replies);
                return $next;
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { $c = clone $this; $c->schema = $schema; return $c; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'anthropic', 'providers' => ['anthropic' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $p]);
        return $seen;
    }

    private static function cut(): array
    {
        return ['content' => '{"entity_type":"climate tech startup","discovery_mode":"hybrid"}', 'stop_reason' => 'max_tokens', 'usage' => ['input_tokens' => 3225, 'output_tokens' => 16000]];
    }

    private static function plan(): array
    {
        return ['content' => json_encode(['entity_type' => 'climate tech startup', 'seed_queries' => ['climate tech startups Germany', 'Klima-Tech Startups Deutschland']]),
            'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 3300, 'output_tokens' => 900]];
    }

    public function test_a_search_whose_plan_ran_past_the_limit_twice_says_so_and_its_retry_plans_it(): void
    {
        $limits = $this->model([self::cut(), self::cut(), self::plan()]);
        $svc = RunServiceFactory::fileBacked($this->dir, new TaphraLlm('claude-haiku-4-5-20251001'), null, false);

        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Climate tech startups in Germany with name, city, founding year, funding stage and website');

        $s = SearchState::fromArray($svc->getDataset($ds->id)->search);
        $this->assertSame('stopped', $s->status);
        $this->assertSame('plan_too_long', $s->stopReason);
        $this->assertSame('planning_failed', $s->error, 'a planning failure: Retry plans it again');
        $this->assertSame('The search plan came out too long, even when asked for a shorter one', SearchCopy::stopReason($s->stopReason));
        $this->assertSame([16000, Planner::COMPACT_MAX_TOKENS], $limits->getArrayCopy());

        $svc->retryPlanning($ds->id);

        $s = SearchState::fromArray($svc->getDataset($ds->id)->search);
        $this->assertSame('waiting', $s->status, 'planned: the plan-ready card');
        $this->assertNull($s->error);
    }

    public function test_a_search_whose_plan_was_asked_again_plans_it_and_its_recording_replays_offline(): void
    {
        $this->model([self::cut(), self::plan()]);
        $rec = LlmRecorder::open($this->dir . '/llm-log', 'ds', 'draft', 10 << 20, 90, 1 << 30);
        ActiveLlmTape::swap($rec);
        $live = (new Planner(new TaphraLlm('claude-haiku-4-5-20251001', null, 'planner'), 'claude-haiku-4-5-20251001'))->plan(self::config());
        ActiveLlmTape::swap(null);
        $this->assertSame(['climate tech startups Germany', 'Klima-Tech Startups Deutschland'], $live->seedQueries);

        $this->model([]);   // no model answers now
        $replay = LlmReplay::fromFiles([$rec->path()], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $again = (new Planner(new TaphraLlm('claude-haiku-4-5-20251001', null, 'planner'), 'claude-haiku-4-5-20251001'))->plan(self::config());
        $this->assertEquals($live, $again, 'the cut answer and the compact one are both replayed');
        $this->assertSame(0, $replay->stats()['misses']);
    }

    public function test_the_stop_reason_of_each_planning_failure(): void
    {
        $this->assertSame('plan_too_long', PlanWorkflow::failureReason(new PlanTooLong(new AnswerCut(8000))));
        $this->assertSame('planning_failed', PlanWorkflow::failureReason(new AnswerCut(16000)), 'another drafting call cut: as it always was');
        $this->assertSame('planning_failed', PlanWorkflow::failureReason(new LlmReplayedError('the answer was cut at the output limit (16000 tokens)', \RuntimeException::class)));
        $this->assertSame('llm_unavailable', PlanWorkflow::failureReason(new \Taphra\Ai\AiException('AI provider error: overloaded')));
        $this->assertSame('llm_unavailable', PlanWorkflow::failureReason(new \RuntimeException('x'), true), 'no LLM configured');
        $this->assertSame('planning_failed', PlanWorkflow::failureReason(new \RuntimeException('the draft made no plan')));
    }
}
