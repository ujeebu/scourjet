<?php
namespace App\Test\Llm;

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Llm\{AnthropicClient, Effort, ModelRequest, TaphraLlm};
use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * How much a call thinks (its effort) is a setting next to the model, per kind of call (its purpose): harvester.yml
 * ai.effort, SCOURJET_AI_EFFORT in the environment over it. A current model is sent it (output_config.effort); an older
 * one never is.
 */
final class EffortTest extends TestCase
{
    private const SCHEMA = ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]];

    protected function setUp(): void
    {
        putenv(Effort::ENV);
        Effort::use(null);
    }

    protected function tearDown(): void
    {
        putenv(Effort::ENV);
        Effort::use(null);
        AI::reset();
    }

    /** The payload of one structured call of $purpose to a client configured with $model. */
    private function sent(string $model, string $purpose): array
    {
        $sent = new \ArrayObject();
        $c = new class(['api_key' => 'test', 'model' => $model], $sent) extends AnthropicClient {
            public function __construct(array $config, private \ArrayObject $sent) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array
            {
                $this->sent->append($payload);
                return ['model' => (string) $payload['model'], 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => '__json_output__', 'input' => ['ok' => true]]],
                    'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]];
            }
        };
        AI::configure(['default_provider' => 'anthropic', 'logging' => ['enabled' => false], 'providers' => ['anthropic' => ['api_key' => 'test', 'model' => $model]]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $c]);
        (new TaphraLlm($model, new LlmMeter(), $purpose))->extract(self::SCHEMA, [['role' => 'user', 'content' => 'x']]);
        return $sent[0];
    }

    public function test_effort_is_read_from_the_config_by_the_calls_purpose(): void
    {
        Effort::use(HarvesterConfig::fromArray(['ai' => ['effort' => ['default' => 'low', 'judge' => 'high']]]));
        $this->assertSame(['effort' => 'high'], $this->sent('claude-haiku-5-5', 'judge')['output_config']);
        $this->assertSame(['effort' => 'low'], $this->sent('claude-haiku-5-5', 'interpreter')['output_config'], 'a purpose the config does not name: its default');
        $this->assertSame(['effort' => 'medium'], $this->sent('claude-haiku-5-5', 'planner')['output_config'], 'the built-in levels stay under the file\'s');
        $this->assertSame(['effort' => 'high'], $this->sent('claude-sonnet-5-5', 'judge')['output_config']);
    }

    public function test_the_committed_config_thinks_little_for_bulk_calls_and_more_for_planning(): void
    {
        foreach (['extract', 'single_record', 'judge', 'kind_check', 'policy', 'reveal', 'audit_precheck'] as $p) {
            $this->assertSame('low', Effort::of($p), $p);
        }
        foreach (['planner', 'llm', 'evaluator', 'analyst', 'a purpose of its own'] as $p) {
            $this->assertSame('medium', Effort::of($p), $p);
        }
        $this->assertSame(['effort' => 'low'], $this->sent('claude-haiku-5-5', 'extract')['output_config']);
    }

    public function test_the_environment_wins_one_level_for_every_call_or_one_per_purpose(): void
    {
        putenv(Effort::ENV . '=high');
        Effort::use(null);
        $this->assertSame('high', Effort::of('extract'));
        $this->assertSame('high', Effort::of('planner'));

        putenv(Effort::ENV . '=judge=medium, extract=xhigh ,planner=loud');
        Effort::use(null);
        $this->assertSame('medium', Effort::of('judge'));
        $this->assertSame('xhigh', Effort::of('extract'));
        $this->assertSame('medium', Effort::of('planner'), 'a level that is none is left out: the config\'s');
        $this->assertSame('low', Effort::of('kind_check'));
    }

    public function test_an_older_model_is_sent_no_effort_and_a_level_that_is_none_never_reaches_the_api(): void
    {
        $this->assertArrayNotHasKey('output_config', $this->sent('claude-haiku-4-5-20251001', 'judge'));
        $this->assertArrayNotHasKey('output_config', $this->sent('claude-sonnet-4-6', 'planner'));

        Effort::use(HarvesterConfig::fromArray(['ai' => ['effort' => ['default' => 'turbo', 'judge' => 'LOW']]]));
        $this->assertSame('medium', Effort::of('planner'), 'not a level: medium');
        $this->assertSame('low', Effort::of('judge'), 'a level in capitals is the level');
        $this->assertContains(Effort::of('planner'), ModelRequest::EFFORTS);
    }
}
