<?php
namespace Test\Understanding;

use App\Lib\Harvester\Llm\{AnthropicClient, Models, RoleModels, TaphraLlm};
use App\Lib\Harvester\Understanding\Wiring;
use App\Test\Support\{CommittedSwitches, ScriptedModel};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * The request's reading is answered by the model it names (the live clarity check, 2026-11-24: the reading named Claude
 * Sonnet 5.5 and Claude Haiku 5.5 answered it, the client's configured model, so the same request was asked different
 * questions run to run). The production wiring asks for it by name on an Anthropic client, whatever named_model says; on
 * another provider no model name is sent. No AI is called: the provider is a recording stand-in.
 */
final class ReadingModelTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
        Models::use('claude-haiku-5-5', 'claude-sonnet-5-5');
    }

    protected function tearDown(): void
    {
        Models::use(null);
        AI::reset();
        $this->restoreSwitches();
    }

    /** ScourJet's Anthropic client, configured with claude-haiku-5-5, keeping each request's model; it answers a plain reading. */
    private function client(): \ArrayObject
    {
        $log = new \ArrayObject();
        $c = new class(['api_key' => 'test', 'model' => 'claude-haiku-5-5'], $log) extends AnthropicClient {
            public function __construct(array $config, private \ArrayObject $log) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array
            {
                $system = is_array($payload['system'] ?? null) ? implode("\n", array_map(static fn($b) => (string) ($b['text'] ?? ''), $payload['system'])) : (string) ($payload['system'] ?? '');
                $this->log->append(['system' => $system, 'model' => (string) ($payload['model'] ?? '')]);
                $out = ['named' => [], 'lookups' => [], 'kind' => 'bakery', 'criteria' => 'in Porto', 'confidence' => 'high', 'reason' => 'Clear.'];
                return ['model' => (string) $payload['model'], 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => '__json_output__', 'input' => $out]],
                    'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100]];
            }
        };
        AI::configure(['default_provider' => 'anthropic', 'logging' => ['enabled' => false], 'providers' => ['anthropic' => ['api_key' => 'test', 'model' => 'claude-haiku-5-5']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $c]);
        return $log;
    }

    public function test_the_readings_request_carries_the_model_it_names(): void
    {
        $log = $this->client();
        // The planning worker's client (bin/scourjet-run.php), as RunServiceFactory hands it to the wiring.
        $a = Wiring::understander(new TaphraLlm(Models::fast(), null, 'planner'))->understand('Bakeries in Porto with a website');
        $this->assertSame('bakery', $a?->kind);
        $this->assertCount(1, $log);
        $this->assertStringContainsString('You read a data-harvesting request', $log[0]['system']);
        $this->assertSame('claude-sonnet-5-5', $log[0]['model'], 'the strong model it names, not the configured claude-haiku-5-5');
        $this->assertSame(Models::strong(), $log[0]['model']);
    }

    public function test_the_named_model_switch_off_changes_nothing_for_the_reading_and_the_synthesizer_keeps_its_switch(): void
    {
        putenv('SJ_PARKED_OFF=named_model');
        try {
            $llm = new TaphraLlm(Models::fast(), null, 'planner');
            $this->assertNotSame($llm, RoleModels::forReading($llm), 'the reading names its model with the switch off');
            $this->assertSame($llm, RoleModels::forSynthesizer($llm), 'the synthesizer still waits on named_model');
        } finally {
            putenv('SJ_PARKED_OFF');
        }
    }

    public function test_a_client_on_another_provider_sends_no_model_name(): void
    {
        $calls = ScriptedModel::install(static fn(string $s, string $u, array $schema): array => ['{"named":[],"lookups":[],"kind":"bakery","criteria":"","confidence":"high","reason":"x"}', ['input_tokens' => 10, 'output_tokens' => 5]]);
        Wiring::understander(new TaphraLlm('gpt-4o', null, 'planner', 'openai'))->understand('Bakeries in Porto');
        $this->assertCount(1, $calls);
        $this->assertSame('', $calls[0]['model'], 'no model sent: the provider answers on its own');
    }
}
