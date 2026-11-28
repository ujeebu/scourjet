<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\{ActiveLlmTape, AnswerCut, LlmRecorder, LlmReplay, SpendProbe, TaphraLlm};
use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, AiException, ProviderInterface};

/**
 * An AI call's recorded cost is the usage the API reported for it, priced at its model's rates:
 * a structured answer's too (it used to be estimated from its text, about 4 characters a token,
 * which counted about 1.2 times less than the API on a pass's calls and 1.9 times less on batched
 * answers), cache writes and reads included, and an answer that failed after the model gave it
 * (cut at the output limit, unreadable), which was billed. A call that reached no model costs nothing.
 */
final class ApiUsageTest extends TestCase
{
    private const SCHEMA = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']]];
    private const HAIKU = 'claude-haiku-4-5-20251001';

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        AI::reset();
    }

    /** Every provider name answers with the next of $replies (Anthropic's shape: content, stop_reason, usage, raw usage); a Throwable is thrown. */
    private function model(array $replies): \ArrayObject
    {
        $calls = new \ArrayObject();
        $p = new class($replies, $calls) implements ProviderInterface {
            public function __construct(private array $replies, private \ArrayObject $calls) {}
            public function complete(array $messages, array $options = []): array
            {
                $this->calls->append($options);
                $r = array_shift($this->replies);
                if ($r instanceof \Throwable) { throw $r; }
                return $r;
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { return $this; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'anthropic', 'providers' => ['anthropic' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $p, 'ollama' => $p]);
        return $calls;
    }

    /** An Anthropic reply: Taphra's normalised usage leaves the cache out; the raw answer's usage has it. */
    private static function reply(string $content, array $usage, string $stop = 'tool_use'): array
    {
        return ['content' => $content, 'stop_reason' => $stop,
            'usage' => ['input_tokens' => $usage['input_tokens'] ?? 0, 'output_tokens' => $usage['output_tokens'] ?? 0],
            'raw' => ['usage' => $usage]];
    }

    private static function msgs(): array
    {
        return [['role' => 'system', 'content' => str_repeat('Read the entries. ', 40)], ['role' => 'user', 'content' => 'PAGE TEXT: Dr. Amal, +212 600 000 001']];
    }

    public function test_a_structured_answer_is_metered_at_the_usage_the_api_reported_cache_included(): void
    {
        $this->model([self::reply('{"rows":[{"name":"Dr. Amal"}]}', ['input_tokens' => 2955, 'output_tokens' => 386,
            'cache_creation_input_tokens' => 1200, 'cache_read_input_tokens' => 4000, 'cache_creation' => ['ephemeral_5m_input_tokens' => 1200, 'ephemeral_1h_input_tokens' => 0]])]);
        $meter = new LlmMeter();

        $out = (new TaphraLlm(self::HAIKU, $meter, 'extract'))->extract(self::SCHEMA, self::msgs());

        $this->assertSame(['rows' => [['name' => 'Dr. Amal']]], $out);
        $by = $meter->byRole()['extract'];
        $this->assertSame([2955, 386, 1200, 4000, false], [$by['in'], $by['out'], $by['cache_write'], $by['cache_read'], $by['approx']]);
        $this->assertEqualsWithDelta((2955 * 1.00 + 386 * 5.00 + 1200 * 1.25 + 4000 * 0.10) / 1e6, $meter->usdSpent(), 1e-12);
        // What the estimate from the text would have said: far less than the API's count.
        $estimate = LlmMeter::usd(self::HAIKU, LlmMeter::estimate(implode("\n", array_column(self::msgs(), 'content')) . json_encode(self::SCHEMA)), LlmMeter::estimate('{"rows":[{"name":"Dr. Amal"}]}'));
        $this->assertLessThan($meter->usdSpent() / 5, $estimate);
    }

    public function test_an_answer_cut_at_the_output_limit_is_metered_in_full_and_recorded_with_its_usage(): void
    {
        $dir = \App\Test\Production\TempDir::make('sj_usage_');
        $this->model([self::reply('{"entity_type":"climate tech startup"}', ['input_tokens' => 3225, 'output_tokens' => 16000], 'max_tokens')]);
        $meter = new LlmMeter();
        $rec = LlmRecorder::open($dir, 'ds', 'run', 10 << 20, 90, 1 << 30);
        ActiveLlmTape::swap($rec);
        try {
            (new TaphraLlm(self::HAIKU, $meter, 'planner'))->extract(self::SCHEMA, self::msgs());
            $this->fail('a cut answer is an error');
        } catch (AnswerCut $e) {
            $this->assertSame(TaphraLlm::EXTRACT_MAX_TOKENS, $e->maxTokens);
        } finally {
            ActiveLlmTape::swap(null);
        }
        // Billed: 3,225 tokens in and 16,000 out, $0.083225. It used to count as nothing.
        $this->assertEqualsWithDelta(0.083225, $meter->usdSpent(), 1e-9);
        $this->assertSame(1, $meter->calls());
        $e = LlmReplay::read($rec->path())[0];
        $this->assertSame(['in' => 3225, 'out' => 16000, 'approx' => false], $e['answer']['usage']);
        $this->assertEqualsWithDelta(0.083225, $e['answer']['usd'], 1e-9);
        $this->assertSame(AnswerCut::class, $e['answer']['error']['class']);
        $this->assertStringStartsWith(AnswerCut::MESSAGE, $e['answer']['error']['message']);

        // Its replay fails the same way, is told apart as a cut answer, and spends what the run spent.
        $replayMeter = new LlmMeter();
        ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
        try {
            (new TaphraLlm(self::HAIKU, $replayMeter, 'planner'))->extract(self::SCHEMA, self::msgs());
            $this->fail('the replay fails as the run did');
        } catch (\Throwable $replayed) {
            $this->assertTrue(AnswerCut::is($replayed));
        }
        $this->assertEqualsWithDelta(0.083225, $replayMeter->usdSpent(), 1e-9);
        \App\Test\Production\TempDir::remove($dir, 'sj_usage_');
    }

    public function test_an_unreadable_answer_is_metered_and_a_call_that_reached_no_model_is_not(): void
    {
        $this->model([self::reply('not json', ['input_tokens' => 900, 'output_tokens' => 40]), new AiException('AI provider error: overloaded')]);
        $meter = new LlmMeter();
        $llm = new TaphraLlm(self::HAIKU, $meter, 'judge');
        foreach ([1, 2] as $n) {
            try { $llm->extract(self::SCHEMA, self::msgs()); $this->fail("call $n fails"); } catch (\Throwable) {}
        }
        $this->assertSame(1, $meter->calls(), 'the provider error reached no model');
        $this->assertEqualsWithDelta((900 * 1.00 + 40 * 5.00) / 1e6, $meter->usdSpent(), 1e-12);
    }

    public function test_a_completion_reads_the_raw_usage_and_a_local_model_without_usage_is_estimated(): void
    {
        $this->model([self::reply('one line', ['input_tokens' => 100, 'output_tokens' => 7, 'cache_read_input_tokens' => 500]), ['content' => 'local answer', 'stop_reason' => 'stop', 'usage' => []]]);
        $meter = new LlmMeter();
        (new TaphraLlm(self::HAIKU, $meter, 'llm'))->complete(self::msgs());
        $this->assertEqualsWithDelta((100 * 1.00 + 7 * 5.00 + 500 * 0.10) / 1e6, $meter->usdSpent(), 1e-12);
        $local = new LlmMeter();
        (new TaphraLlm('llama3.1', $local, 'llm', 'ollama'))->complete(self::msgs());
        $this->assertTrue($local->byRole()['llm']['approx'], 'no usage reported: estimated');
        $this->assertSame(0.0, $local->usdSpent(), 'a local model costs nothing');
    }

    public function test_a_spend_probe_counts_calls_made_with_no_meter(): void
    {
        $this->model([self::reply('{"rows":[]}', ['input_tokens' => 1000, 'output_tokens' => 200]), self::reply('{"rows":[]}', ['input_tokens' => 2000, 'output_tokens' => 100])]);
        $outer = SpendProbe::start();
        (new TaphraLlm(self::HAIKU))->extract(self::SCHEMA, self::msgs());
        $inner = SpendProbe::start();
        (new TaphraLlm('claude-sonnet-4-6'))->extract(self::SCHEMA, self::msgs());
        $this->assertEqualsWithDelta((2000 * 3.00 + 100 * 15.00) / 1e6, $inner->stop(), 1e-12);
        $this->assertEqualsWithDelta((1000 * 1.00 + 200 * 5.00 + 2000 * 3.00 + 100 * 15.00) / 1e6, $outer->stop(), 1e-12);
        $this->assertSame(2, $outer->calls());
    }

    public function test_a_pass_self_check_records_what_its_call_cost(): void
    {
        $this->model([self::reply('{"adjustments":[]}', ['input_tokens' => 1500, 'output_tokens' => 60])]);
        $check = new \App\Lib\Harvester\Steering\PassSelfCheck(new TaphraLlm(self::HAIKU), self::HAIKU);
        // A pass with a weakly filled field: the self-check asks its model which searches to add.
        $summary = ['weak_fields' => ['phone'], 'hosts' => [], 'plan_queries' => ['q'], 'location' => ''];
        $r = $check->propose('dentists in Rabat', $summary);
        $this->assertTrue($r['used_llm']);
        $this->assertEqualsWithDelta((1500 * 1.00 + 60 * 5.00) / 1e6, $r['llm_usd'], 1e-12);
    }
}
