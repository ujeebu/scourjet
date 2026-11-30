<?php
namespace App\Test\Llm;

use App\Lib\Engine\DecidingModel;
use App\Lib\Engine\Plan\SourcePlanPrompt;
use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Llm\{AnthropicClient, Models, RoleModels, TaphraLlm};
use App\Lib\Harvester\Service\{RunExecutor, RunServiceFactory};
use App\Test\Support\{CommittedSwitches, ScriptedModel, TestDir};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * The dataset synthesizer asks the strong model it names, by name, while the parked change named_model is on (on an
 * Anthropic client only); off, the planning worker's client is the same object, so every prompt and model sent is as before.
 * A new search plans on engine v2 (harvester.yml engine.new_searches): its source plan always asks the deciding model by name.
 */
final class PlanningModelsTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->clearSwitches();
        // The planning path without the request's reading (understand_first, on as committed): these are the synthesizer's
        // and the source plan's calls; the reading asks its own model by name whatever named_model says (RoleModels::forReading).
        $this->features([], ['understand_first']);
        Models::use('claude-haiku-5-5', 'claude-sonnet-5-5');
        $this->dir = TestDir::make('sj_models_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
    }

    protected function tearDown(): void
    {
        Models::use(null);
        AI::reset();
        putenv('SCOURJET_STORAGE');
        $this->restoreSwitches();
        TestDir::remove($this->dir, 'sj_models_');
    }

    /** True for the source plan's system prompt (its first line, as SourcePlanPrompt writes it). */
    public static function sourcePlan(string $system): bool
    {
        return str_contains($system, strtok(SourcePlanPrompt::SYSTEM, "\n"));
    }

    /** ScourJet's Anthropic client, configured with claude-haiku-5-5, logging each request it sends. */
    private function client(): \ArrayObject
    {
        $log = new \ArrayObject();
        $c = new class(['api_key' => 'test', 'model' => 'claude-haiku-5-5'], $log) extends AnthropicClient {
            public function __construct(array $config, private \ArrayObject $log) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array
            {
                $system = is_array($payload['system'] ?? null) ? implode("\n", array_map(static fn($b) => (string) ($b['text'] ?? ''), $payload['system'])) : (string) ($payload['system'] ?? '');
                $this->log->append(['system' => $system, 'model' => (string) ($payload['model'] ?? ''), 'payload' => json_encode($payload)]);
                $out = match (true) {
                    str_contains($system, 'You design a data-harvesting job config') => [
                        'objective' => 'Bakeries in Porto', 'name' => 'Bakeries',
                        'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
                        'sources' => [['entity_type' => 'bakery', 'terms' => ['bakeries porto']]],
                        'dedup_key' => ['name'],
                    ],
                    str_contains($system, 'You state what ONE row') => ['entity_type' => 'bakery'],
                    // Engine v2's source plan (SourcePlanPrompt): a plan its check keeps, so v1's planner is never asked.
                    PlanningModelsTest::sourcePlan($system) => ['one_row' => 'a bakery in Porto', 'named' => [],
                        'actions' => [['tool' => 'web_search', 'query' => 'bakeries Porto', 'why' => 'pages that list them']]],
                    default => [],
                };
                return ['model' => (string) $payload['model'], 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => '__json_output__', 'input' => $out]],
                    'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100]];
            }
        };
        AI::configure(['default_provider' => 'anthropic', 'logging' => ['enabled' => false], 'providers' => ['anthropic' => ['api_key' => 'test', 'model' => 'claude-haiku-5-5']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $c]);
        return $log;
    }

    /** One request planned in process through the planning worker's wiring. @return array{synthesizer: list<array>, source_plan: list<array>, planner: list<array>, other: list<array>} */
    private function plan(bool $on): array
    {
        $log = $this->client();
        $exec = new class implements RunExecutor {
            public function execute(\App\Lib\Harvester\Domain\Dataset $d, \App\Lib\Harvester\Domain\PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                return ['credits' => 0.0, 'stopReason' => 'unproductive_sources', 'llmUsd' => 0.0, 'llmCredits' => 0.0];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, new TaphraLlm(Models::fast(), null, 'planner'), $exec, false);
        try { $svc->createFromPrompt(new WorkspaceContext('ws_models', 'local'), 'Bakeries in Porto with a website'); } catch (\Throwable) {}
        $by = ['synthesizer' => [], 'source_plan' => [], 'planner' => [], 'other' => []];
        foreach ($log as $c) {
            $role = str_contains($c['system'], 'You design a data-harvesting job config') || str_contains($c['system'], 'You state what ONE row') ? 'synthesizer'
                : (self::sourcePlan($c['system']) ? 'source_plan'
                : (str_contains($c['system'], 'data-harvest') || str_contains($c['system'], 'plan') ? 'planner' : 'other'));
            $by[$role][] = $c;
        }
        return $by;
    }

    /** Each role whose calls did not send the model it names: "<role>: <sent> sent, <named> named". @return list<string> */
    private static function mismatches(array $calls, array $named): array
    {
        $out = [];
        foreach ($named as $role => $model) {
            foreach (array_unique(array_column($calls[$role], 'model')) as $sent) {
                if ($sent !== $model) { $out[] = "$role: $sent sent, $model named"; }
            }
        }
        return $out;
    }

    public function test_with_named_model_on_the_synthesizer_asks_its_strong_model_by_name(): void
    {
        putenv('SJ_PARKED_ON=named_model');
        $calls = $this->plan(true);
        $this->assertNotEmpty($calls['synthesizer']);
        $this->assertCount(1, $calls['source_plan'], 'planning reached the source plan, which its check kept');
        $this->assertSame([], $calls['planner'], 'so v1\'s planner, its fallback, was never asked');
        $this->assertSame([], $calls['other'], 'every planning call is the synthesizer\'s or the source plan\'s');
        $this->assertSame([], self::mismatches($calls, ['synthesizer' => 'claude-sonnet-5-5', 'source_plan' => DecidingModel::name()]));
    }

    public function test_with_named_model_off_haiku_answers_the_synthesizer_as_today_and_the_check_says_so(): void
    {
        $calls = $this->plan(false);
        // The source plan asks the deciding model by name whatever the switch says (Engine\DecidingModel::client).
        $this->assertSame(['synthesizer: claude-haiku-5-5 sent, claude-sonnet-5-5 named'],
            self::mismatches($calls, ['synthesizer' => 'claude-sonnet-5-5', 'source_plan' => DecidingModel::name()]));
        $llm = new TaphraLlm(Models::fast(), null, 'planner');
        $this->assertSame($llm, RoleModels::forSynthesizer($llm), 'off: the same client, so every prompt and model sent is as before');
    }

    public function test_the_planners_requests_are_byte_for_byte_the_same_with_the_switch_on(): void
    {
        $off = array_column($this->plan(false)['source_plan'], 'payload');
        putenv('SJ_PARKED_ON=named_model');
        $on = array_column($this->plan(true)['source_plan'], 'payload');
        $this->assertNotEmpty($off);
        $this->assertSame($off, $on);
    }

    public function test_a_client_on_another_provider_sends_no_model_name(): void
    {
        putenv('SJ_PARKED_ON=named_model');
        $calls = ScriptedModel::install(static fn(string $s, string $u, array $schema): array => ['{"rows":[]}', ['input_tokens' => 10, 'output_tokens' => 5]]);
        $schema = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']], 'required' => ['rows']];
        RoleModels::forSynthesizer(new TaphraLlm('gpt-4o', null, 'planner'))
            ->extract($schema, [['role' => 'system', 'content' => 'Read.'], ['role' => 'user', 'content' => 'x']], ['model' => 'claude-sonnet-5-5']);
        $this->assertCount(1, $calls);
        $this->assertSame('', $calls[0]['model'], 'no model sent');
    }
    /** The named-model path is metered at the model that answered it: Sonnet's rates, not Haiku's. */
    public function test_the_named_model_call_is_metered_at_sonnets_usd(): void
    {
        $log = $this->client();
        putenv('SJ_PARKED_ON=named_model');
        $meter = new \App\Lib\Harvester\LlmMeter();
        $schema = ['type' => 'object', 'properties' => ['entity_type' => ['type' => 'string']], 'required' => ['entity_type']];
        RoleModels::forSynthesizer(new TaphraLlm('claude-haiku-5-5', $meter, 'synthesizer', 'anthropic'))
            ->extract($schema, [['role' => 'system', 'content' => 'You state what ONE row is.'], ['role' => 'user', 'content' => 'x']], ['model' => 'claude-sonnet-5-5']);
        $this->assertSame('claude-sonnet-5-5', $log[0]['model']);
        $sonnet = \App\Lib\Harvester\LlmMeter::usd('claude-sonnet-5-5', 1000, 100);
        $this->assertGreaterThan(\App\Lib\Harvester\LlmMeter::usd('claude-haiku-5-5', 1000, 100), $sonnet);
        $this->assertEqualsWithDelta($sonnet, $meter->usdSpent(), 1e-9);
        $this->assertSame('claude-sonnet-5-5', $meter->byRole()['synthesizer']['model']);
    }

    /** Hosted, a client with no provider of its own is Anthropic's (ScourJet's key), so it names its model there; self-hosted it follows the configured provider. */
    public function test_hosted_a_client_with_no_provider_names_its_model(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        ScriptedModel::install(static fn(string $s, string $u, array $schema): array => ['{"rows":[]}', []]);   // the configured provider: not Anthropic's
        $names = static function (): bool {
            $llm = (new TaphraLlm('claude-haiku-5-5', null, 'planner'))->namingModels();
            return (bool) (new \ReflectionMethod($llm, 'sendsNamed'))->invoke($llm);
        };
        $this->assertFalse($names(), 'self-hosted, on another provider');
        putenv('SCOURJET_EDITION=hosted');
        try {
            $this->assertTrue($names(), 'hosted');
        } finally {
            putenv('SCOURJET_EDITION');
        }
        $this->assertFalse((new \ReflectionMethod($c = new TaphraLlm('claude-haiku-5-5', null, 'planner'), 'sendsNamed'))->invoke($c), 'not asked to name models');
    }
}
