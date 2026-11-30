<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\{AnswerCut, AnswerRefused, AnthropicClient, ModelRequest, TaphraLlm};
use App\Lib\Harvester\{LlmMeter, Planner};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * A request is shaped for the model it carries (ModelRequest, AnthropicClient). The current Claude models
 * (claude-haiku-5-5, claude-sonnet-5-5) refuse a sampling parameter, think before they answer (the thinking counts
 * toward max_tokens), count the same text as more tokens, may decline (stop reason refusal), and Claude Sonnet 5.5
 * refuses a forced tool_choice. A request to an older model (claude-haiku-4-5-20251001, claude-sonnet-4-6) is sent
 * exactly as Taphra's client built it before. Nothing leaves the process: the client's send() is the test's.
 */
final class ModelRequestTest extends TestCase
{
    private const SCHEMA = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']], 'required' => ['rows']];

    protected function tearDown(): void
    {
        AI::reset();
    }

    /**
     * ScourJet's Anthropic client configured with $model, its answers scripted ($answers, in order; the last one again),
     * every request it sent kept (payload and headers).
     * @param list<array<string,mixed>> $answers raw API answers
     */
    private function client(string $model, array $answers): \ArrayObject
    {
        $sent = new \ArrayObject();
        $c = new class(['api_key' => 'test', 'model' => $model], $answers, $sent) extends AnthropicClient {
            public function __construct(array $config, private array $answers, private \ArrayObject $sent) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array
            {
                $this->sent->append(['url' => $url, 'payload' => $payload, 'headers' => $headers]);
                return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
            }
        };
        AI::configure(['default_provider' => 'anthropic', 'logging' => ['enabled' => false], 'providers' => ['anthropic' => ['api_key' => 'test', 'model' => $model]]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $c]);
        return $sent;
    }

    /** An API answer: its content blocks, stop reason and usage, as the Messages API gives them. */
    private static function answer(array $content, string $stop = 'tool_use', string $model = 'claude-haiku-5-5', array $extra = []): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $model, 'content' => $content, 'stop_reason' => $stop,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]] + $extra;
    }

    private static function tool(array $input): array
    {
        return ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => '__json_output__', 'input' => $input];
    }

    private static function messages(): array
    {
        return [['role' => 'system', 'content' => 'Read the entries.'], ['role' => 'user', 'content' => 'PAGE TEXT: Dr. Amal']];
    }

    public function test_a_request_to_a_5_5_model_carries_no_temperature(): void
    {
        foreach (['claude-haiku-5-5', 'claude-sonnet-5-5'] as $model) {
            $sent = $this->client($model, [self::answer([self::tool(['rows' => [['name' => 'Dr. Amal']]])], 'tool_use', $model)]);
            $out = (new TaphraLlm('claude-haiku-5-5', new LlmMeter(), 'planner'))->extract(self::SCHEMA, self::messages(), ['model' => 'claude-haiku-5-5'] + Planner::DRAFTING);
            $this->assertSame(['rows' => [['name' => 'Dr. Amal']]], $out, $model);
            $p = $sent[0]['payload'];
            $this->assertSame($model, $p['model']);
            foreach (ModelRequest::SAMPLING as $k) { $this->assertArrayNotHasKey($k, $p, "$model: no $k"); }
            $this->assertArrayNotHasKey('anthropic-beta', $sent[0]['headers'], "$model: tools need no beta header");
        }
    }

    public function test_a_request_to_an_old_model_still_carries_its_temperature_exactly_as_before(): void
    {
        foreach (['claude-haiku-4-5-20251001', 'claude-sonnet-4-6'] as $model) {
            $sent = $this->client($model, [self::answer([self::tool(['rows' => []])], 'tool_use', $model)]);
            (new TaphraLlm('claude-haiku-4-5-20251001', new LlmMeter(), 'planner'))->extract(self::SCHEMA, self::messages(), ['model' => 'claude-haiku-4-5-20251001'] + Planner::DRAFTING);
            $p = $sent[0]['payload'];
            $this->assertSame(0.0, $p['temperature'], "$model keeps temperature 0");
            $this->assertSame(TaphraLlm::EXTRACT_MAX_TOKENS, $p['max_tokens'], "$model: the same output room");
            $this->assertSame(['type' => 'tool', 'name' => '__json_output__'], $p['tool_choice'], "$model: the forced structured answer");
            $this->assertSame('Read the entries.', $p['system']);
            $this->assertArrayNotHasKey('output_config', $p, "$model: no effort");
            $this->assertArrayNotHasKey('thinking', $p);
            $this->assertArrayNotHasKey('anthropic-beta', $sent[0]['headers'], "$model: Taphra 1.0 sends tools without the old beta header");
            $this->assertSame(['model', 'max_tokens', 'messages', 'system', 'temperature', 'tools', 'tool_choice'], array_keys($p), "$model: the payload as Taphra built it");
        }
    }

    public function test_a_response_that_starts_with_a_thinking_block_is_read_by_block_type(): void
    {
        // Claude Sonnet 5.5: the structured answer's tool offered, not forced; it thinks, writes a line, then calls it.
        $sent = $this->client('claude-sonnet-5-5', [self::answer([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => 'Here are the rows.'],
            self::tool(['rows' => [['name' => 'Dr. Amal']]]),
            ['type' => 'text', 'text' => 'Done.'],
        ], 'tool_use', 'claude-sonnet-5-5')]);
        $out = (new TaphraLlm('claude-sonnet-5-5', new LlmMeter(), 'extract'))->extract(self::SCHEMA, self::messages());
        $this->assertSame(['rows' => [['name' => 'Dr. Amal']]], $out, 'the tool\'s input, whatever blocks are around it');
        $p = $sent[0]['payload'];
        $this->assertSame(['type' => 'auto'], $p['tool_choice'], 'Claude Sonnet 5.5 refuses a forced tool_choice');
        $this->assertStringContainsString(ModelRequest::OUTPUT_TOOL_RULE, $p['system'], 'the instruction to call it');
        $this->assertStringStartsWith('Read the entries.', $p['system']);

        // Claude Haiku 5.5, a completion: a thinking block, then the text.
        $this->client('claude-haiku-5-5', [self::answer([['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], ['type' => 'text', 'text' => 'positive']], 'end_turn')]);
        $this->assertSame('positive', (new TaphraLlm('claude-haiku-5-5', new LlmMeter(), 'judge'))->complete([['role' => 'user', 'content' => 'One word: good or bad?']], ['model' => 'claude-haiku-5-5']));
    }

    public function test_a_structured_answer_the_model_gave_in_text_on_sonnet_5_5_is_read_or_asked_once_more(): void
    {
        // A JSON text is the answer, read as a tool answer would be.
        $this->client('claude-sonnet-5-5', [self::answer([['type' => 'text', 'text' => "```json\n{\"rows\":[{\"name\":\"A\"}]}\n```"]], 'end_turn', 'claude-sonnet-5-5')]);
        $this->assertSame(['rows' => [['name' => 'A']]], (new TaphraLlm('claude-sonnet-5-5', new LlmMeter(), 'extract'))->extract(self::SCHEMA, self::messages()));

        // Prose and no call: asked once more, and both answers' usage counted.
        $sent = $this->client('claude-sonnet-5-5', [
            self::answer([['type' => 'text', 'text' => 'I found one entry, Dr. Amal.']], 'end_turn', 'claude-sonnet-5-5'),
            self::answer([self::tool(['rows' => [['name' => 'Dr. Amal']]])], 'tool_use', 'claude-sonnet-5-5'),
        ]);
        $meter = new LlmMeter();
        $out = (new TaphraLlm('claude-sonnet-5-5', $meter, 'extract'))->extract(self::SCHEMA, self::messages());
        $this->assertSame(['rows' => [['name' => 'Dr. Amal']]], $out);
        $this->assertCount(2, $sent, 'asked once more');
        $this->assertSame(2000, $meter->inputTokens(), 'both answers were billed');
    }

    public function test_a_refusal_is_a_clear_error_billed_never_a_crash_nor_an_empty_answer(): void
    {
        $refusal = self::answer([], 'refusal', 'claude-haiku-5-5', ['stop_details' => ['type' => 'refusal', 'category' => 'cyber']]);
        foreach (['extract', 'complete'] as $kind) {
            $this->client('claude-haiku-5-5', [$refusal]);
            $meter = new LlmMeter();
            $llm = new TaphraLlm('claude-haiku-5-5', $meter, 'judge');
            try {
                $kind === 'extract' ? $llm->extract(self::SCHEMA, self::messages()) : $llm->complete(self::messages());
                $this->fail("$kind: a refusal is an error");
            } catch (AnswerRefused $e) {
                $this->assertSame('the model declined to answer (stop reason refusal, category cyber)', $e->getMessage(), $kind);
                $this->assertSame('cyber', $e->category);
                $this->assertTrue(AnswerRefused::is($e));
            }
            $this->assertSame(1000, $meter->inputTokens(), "$kind: the declined call was billed and is counted");
        }
    }

    public function test_the_output_room_leaves_room_for_thinking_and_the_new_tokenizer(): void
    {
        // Claude Haiku 5.5's structured answer is a forced tool call: it starts with the call and does not think.
        $sent = $this->client('claude-haiku-5-5', [self::answer([self::tool(['rows' => []])])]);
        (new TaphraLlm('claude-haiku-5-5', new LlmMeter(), 'extract'))->extract(self::SCHEMA, self::messages());
        $this->assertSame((int) ceil(TaphraLlm::EXTRACT_MAX_TOKENS * ModelRequest::TOKEN_RATIO), $sent[0]['payload']['max_tokens']);
        $this->assertSame(['type' => 'tool', 'name' => '__json_output__'], $sent[0]['payload']['tool_choice'], 'Claude Haiku 5.5 accepts a forced tool');

        // Claude Sonnet 5.5's is not forced: it may think first, so its room has the thinking's on top.
        $sent = $this->client('claude-sonnet-5-5', [self::answer([self::tool(['rows' => []])], 'tool_use', 'claude-sonnet-5-5')]);
        (new TaphraLlm('claude-sonnet-5-5', new LlmMeter(), 'extract'))->extract(self::SCHEMA, self::messages(), ['max_tokens' => 1000]);
        $this->assertSame(1300 + ModelRequest::THINKING_ROOM[\App\Lib\Harvester\Llm\Effort::of('extract')], $sent[0]['payload']['max_tokens'], 'at the effort of its kind of call');
        $this->assertSame(1300 + ModelRequest::THINKING_ROOM['high'], ModelRequest::outputRoom('claude-sonnet-5-5', 'extract', 1000, null), 'no effort named: Sonnet\'s default, high');

        // An answer the thinking used the room up for is a cut answer, as one the output limit cut is.
        $this->client('claude-sonnet-5-5', [self::answer([['type' => 'thinking', 'thinking' => '', 'signature' => 's']], 'max_tokens', 'claude-sonnet-5-5')]);
        try {
            (new TaphraLlm('claude-sonnet-5-5', new LlmMeter(), 'extract'))->extract(self::SCHEMA, self::messages());
            $this->fail('a cut answer is an error');
        } catch (\RuntimeException $e) {
            $this->assertTrue(AnswerCut::is($e), $e->getMessage());
        }
    }

    public function test_model_ids_are_read_in_their_provider_forms(): void
    {
        foreach (['claude-haiku-5-5', 'anthropic.claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-sonnet-5', 'claude-opus-4-8'] as $m) {
            $this->assertFalse(ModelRequest::takesSampling($m), $m);
        }
        foreach (['claude-haiku-4-5-20251001', 'claude-haiku-4-5', 'claude-sonnet-4-6', 'us.anthropic.claude-sonnet-4-6-v1:0', 'gpt-4o', 'llama3.1', 'x', ''] as $m) {
            $this->assertTrue(ModelRequest::takesSampling($m), $m);
            $this->assertFalse(ModelRequest::takesEffort($m), $m);
        }
        $this->assertFalse(ModelRequest::forcesTools('claude-sonnet-5-5'));
        $this->assertTrue(ModelRequest::forcesTools('claude-haiku-5-5'));
        $this->assertTrue(ModelRequest::forcesTools('claude-sonnet-4-6'));
        $this->assertSame(['temperature' => 0.0, 'max_tokens' => 5], ModelRequest::options('claude-sonnet-4-6', ['temperature' => 0.0, 'max_tokens' => 5]));
        $this->assertSame(['max_tokens' => 5], ModelRequest::options('claude-haiku-5-5', ['temperature' => 0.0, 'top_p' => 0.9, 'top_k' => 5, 'max_tokens' => 5]));
    }
}
