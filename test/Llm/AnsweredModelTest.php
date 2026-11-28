<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\{ActiveLlmTape, AnthropicClient, LlmRecorder, LlmReplay, ModelPrices, TaphraLlm, Usage};
use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * A call's cost follows the model that answered it (the API names it in its answer), not the one its caller named: an
 * extract asks the provider's configured model whatever its caller names. A recording keeps that model, so its replay
 * prices the call as the run did. And a replay asks the model its recording used for each kind of call, whatever the
 * engine's default model is now: its answers are found by their exact key, and the gate replays the same prompts and
 * answers as before a default changed.
 */
final class AnsweredModelTest extends TestCase
{
    private const SCHEMA = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']], 'required' => ['rows']];
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_answered_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        AI::reset();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** ScourJet's client configured with $model, answering every request as $model with $input input tokens. */
    private function client(string $model, int $input = 1000): \ArrayObject
    {
        $sent = new \ArrayObject();
        $c = new class(['api_key' => 'test', 'model' => $model], $input, $sent) extends AnthropicClient {
            public function __construct(array $config, private int $input, private \ArrayObject $sent) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array
            {
                $this->sent->append($payload);
                return ['model' => (string) $payload['model'], 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => '__json_output__', 'input' => ['rows' => [['name' => 'A']]]]],
                    'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => $this->input, 'output_tokens' => 100]];
            }
        };
        AI::configure(['default_provider' => 'anthropic', 'logging' => ['enabled' => false], 'providers' => ['anthropic' => ['api_key' => 'test', 'model' => $model]]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $c]);
        return $sent;
    }

    private static function msgs(string $page): array
    {
        return [['role' => 'system', 'content' => 'Read the entries.'], ['role' => 'user', 'content' => "PAGE TEXT:\n$page"]];
    }

    public function test_a_call_is_priced_at_the_model_that_answered_it(): void
    {
        // The drafter names claude-sonnet-5-5; its extract asks the provider's configured model, claude-haiku-5-5.
        $sent = $this->client('claude-haiku-5-5');
        $meter = new LlmMeter();
        (new TaphraLlm('claude-sonnet-5-5', $meter, 'llm'))->extract(self::SCHEMA, self::msgs('a request'), ['model' => 'claude-sonnet-5-5']);
        $this->assertSame('claude-haiku-5-5', $sent[0]['model'], 'the model asked');
        $this->assertEqualsWithDelta(ModelPrices::usd('claude-haiku-5-5', new Usage(1000, 100)), $meter->usdSpent(), 1e-12);
        $this->assertSame('claude-haiku-5-5', $meter->byRole()['llm']['model']);

        // Claude Haiku 5.5's dearer rate card for a prompt over 100,000 tokens.
        $this->client('claude-haiku-5-5', 150_000);
        $long = new LlmMeter();
        (new TaphraLlm('claude-haiku-5-5', $long, 'extract'))->extract(self::SCHEMA, self::msgs('a long page'));
        $this->assertEqualsWithDelta((150_000 * 0.50 + 100 * 2.50) / 1_000_000, $long->usdSpent(), 1e-12);
    }

    public function test_a_recording_keeps_the_model_that_answered_and_its_replay_prices_the_call_as_the_run_did(): void
    {
        $this->client('claude-haiku-5-5');
        $rec = LlmRecorder::open($this->dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
        $live = new LlmMeter();
        $prev = ActiveLlmTape::swap($rec);
        try {
            (new TaphraLlm('claude-sonnet-5-5', $live, 'llm'))->extract(self::SCHEMA, self::msgs('a request'), ['model' => 'claude-sonnet-5-5']);
        } finally {
            ActiveLlmTape::swap($prev);
        }
        $e = LlmReplay::read($rec->path())[0];
        $this->assertSame('claude-sonnet-5-5', $e['model'], 'the call as its caller named it: its key');
        $this->assertSame('claude-haiku-5-5', $e['answer']['model'], 'the model that answered');
        $this->assertEqualsWithDelta($live->usdSpent(), $e['answer']['usd'], 1e-12);

        AI::reset();
        ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
        $replayed = new LlmMeter();
        (new TaphraLlm('claude-sonnet-5-5', $replayed, 'llm'))->extract(self::SCHEMA, self::msgs('a request'), ['model' => 'claude-sonnet-5-5']);
        $this->assertEqualsWithDelta($live->usdSpent(), $replayed->usdSpent(), 1e-12, 'priced as the run priced it');
    }

    public function test_a_replay_asks_the_model_its_recording_used_whatever_the_default_is_now(): void
    {
        // Recorded with the models of release 59.
        $this->client('claude-haiku-4-5-20251001');
        $rec = LlmRecorder::open($this->dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
        $prev = ActiveLlmTape::swap($rec);
        $live = new LlmMeter();
        try {
            (new TaphraLlm('claude-haiku-4-5-20251001', $live, 'extract'))->extract(self::SCHEMA, self::msgs('Dr. Amal'));
            (new TaphraLlm('claude-sonnet-4-6', $live, 'llm'))->extract(self::SCHEMA, self::msgs('a request'), ['model' => 'claude-sonnet-4-6', 'temperature' => 0.0]);
        } finally {
            ActiveLlmTape::swap($prev);
        }

        // Replayed by an engine whose defaults are claude-haiku-5-5 and claude-sonnet-5-5: every call found by its exact key.
        AI::reset();
        $replay = LlmReplay::fromFiles([$rec->path()], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $meter = new LlmMeter();
        $this->assertSame(['rows' => [['name' => 'A']]], (new TaphraLlm('claude-haiku-5-5', $meter, 'extract'))->extract(self::SCHEMA, self::msgs('Dr. Amal')));
        $this->assertSame(['rows' => [['name' => 'A']]], (new TaphraLlm('claude-sonnet-5-5', $meter, 'llm'))->extract(self::SCHEMA, self::msgs('a request'), ['model' => 'claude-sonnet-5-5', 'temperature' => 0.0]));
        $s = $replay->stats();
        $this->assertSame(2, $s['answered_exact']);
        $this->assertSame(0, $s['misses']);
        $this->assertSame(2, $s['pinned_model'], 'both asked on the recorded model while the engine names another: counted');
        $this->assertSame(['extract' => 1, 'llm' => 1], $s['pinned_by_purpose']);
        $this->assertSame('replayed on the recorded models: 2 calls across 1 frozen searches (extract 1, llm 1)',
            \App\Test\Eval\Regression::pinnedCalls(['details' => ['frozen' => ['x' => ['llm' => $s]]]]), 'said in the gate\'s summary');
        $this->assertEqualsWithDelta($live->usdSpent(), $meter->usdSpent(), 1e-12, 'priced at the recorded models, as the run was');
        $this->assertSame(['claude-haiku-4-5-20251001', 'claude-haiku-4-5-20251001'], [$meter->byRole()['extract']['model'], $meter->byRole()['llm']['model']]);

        // A prompt that changed is still a miss: only the model is the recording's.
        try {
            (new TaphraLlm('claude-haiku-5-5', $meter, 'extract'))->extract(self::SCHEMA, self::msgs('Dr. Amal, another page'));
            $this->fail('another prompt is a miss');
        } catch (\App\Lib\Harvester\Llm\LlmReplayMiss) {
        }
        $this->assertSame(['model' => 'claude-haiku-4-5-20251001', 'answered' => 'claude-haiku-4-5-20251001'], $replay->recordedModel('extract', ''));
        $this->assertNull($replay->recordedModel('judge', ''), 'a kind of call the recording holds none of: the engine\'s model');
    }
}
