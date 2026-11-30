<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\{ActiveCallGate, ActiveLlmTape, AnswerCut, AnswerRefused, AnthropicClient, LlmRecorder, LlmReplay, ModelPrices, OllamaClient, OpenAiClient, ProviderClients, TaphraLlm, Usage};
use App\Lib\Harvester\LlmMeter;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AbstractProvider, AI, AiConfig, AiException, AnthropicProvider, OllamaProvider, OpenAiProvider, StructuredOutput};

/**
 * ScourJet's own OpenAI and Ollama clients, used self-hosted in place of Taphra's (ProviderClients). Ollama is sent the
 * answer's schema as its format, at temperature 0, and a prose answer is a plain failure. OpenAI is sent strict mode only
 * for a schema strict mode takes, and each request as its current models take it: max_completion_tokens, no sampling
 * setting, its reasoning effort the call's own (none for a small output room), and an answer cut at its output limit
 * says so. Its cache writes are priced at their own rate. A local model's call costs nothing whatever its name: it is
 * priced by its provider. Hosted keeps Taphra's OpenAI and Ollama clients (ProviderClients). Nothing leaves the process:
 * each client's send() is scripted here.
 */
final class SelfHostedClientsTest extends TestCase
{
    private const SCHEMA = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']];
    private const LOOSE = ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']], 'required' => ['a']];
    private const TIGHT = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a'], 'additionalProperties' => false];
    private const MESSAGES = [['role' => 'user', 'content' => 'x']];

    /** @var callable|null the AI layer's configuration before the test */
    private $resolver = null;
    private ?string $dir = null;

    protected function setUp(): void
    {
        $this->resolver = (new \ReflectionProperty(AiConfig::class, 'configResolver'))->getValue();
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_EDITION');
        ActiveCallGate::swap(null);
        ActiveLlmTape::swap(null);
        (new \ReflectionProperty(AiConfig::class, 'configResolver'))->setValue(null, $this->resolver);
        AiConfig::reset();
        AI::reset();
        if ($this->dir !== null) { TestDir::remove($this->dir, 'sj_clients_'); }
    }

    /** An Ollama client whose requests go to $sent (shared by the copies a schema makes) and are answered with $reply. */
    private static function ollama(\ArrayObject $sent, array $reply, array $config = ['base_url' => 'http://x:11434', 'model' => 'm']): OllamaClient
    {
        return new class($config, $sent, $reply) extends OllamaClient {
            public function __construct(array $config, private \ArrayObject $sent, private array $reply) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array { $this->sent[] = [$url, $payload]; return $this->reply; }
        };
    }

    /** An OpenAI client whose requests go to $sent and are answered with $reply. */
    private static function openai(\ArrayObject $sent, array $reply, array $config = ['api_key' => 'k', 'model' => 'oa-fast']): OpenAiClient
    {
        return new class($config, $sent, $reply) extends OpenAiClient {
            public function __construct(array $config, private \ArrayObject $sent, private array $reply) { parent::__construct($config); }
            protected function send(string $url, array $payload, array $headers): array { $this->sent[] = [$url, $payload]; return $this->reply; }
        };
    }

    /** A Chat Completions answer with $content and $usage. */
    private static function completion(string $content, array $usage = ['prompt_tokens' => 10, 'completion_tokens' => 5], string $model = 'oa-fast'): array
    {
        return ['model' => $model, 'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']], 'usage' => $usage];
    }

    /** The AI layer configured with $providers, $default first, and the clients in $instances in place of the ones it would build. */
    private static function configure(string $default, array $providers, array $instances = []): void
    {
        AI::configure(['default_provider' => $default, 'logging' => ['enabled' => false], 'providers' => $providers]);
        if ($instances !== []) { (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, $instances); }
    }

    public function test_ollama_is_sent_the_schema_as_its_format(): void
    {
        $sent = new \ArrayObject();
        $c = self::ollama($sent, ['message' => ['content' => '{"a":1}'], 'done' => true]);
        $out = StructuredOutput::from($c)->schema(self::SCHEMA)->extract(self::MESSAGES);
        $this->assertSame(['a' => 1], $out);
        [$url, $payload] = $sent[0];
        $this->assertSame('http://x:11434/api/chat', $url);
        $this->assertSame(self::SCHEMA, $payload['format']);
        $this->assertSame(0, $payload['options']['temperature']);

        // A request without a schema is sent as Taphra sends it.
        $c->complete(self::MESSAGES, ['temperature' => 0.5]);
        $this->assertArrayNotHasKey('format', $sent[1][1]);
        $this->assertSame(0.5, $sent[1][1]['options']['temperature']);
    }

    public function test_a_prose_answer_is_a_plain_failure(): void
    {
        $c = self::ollama(new \ArrayObject(), ['message' => ['content' => 'Sure, here are the shops.'], 'done' => true]);
        $this->expectException(AiException::class);
        StructuredOutput::from($c)->schema(self::SCHEMA)->extract(self::MESSAGES);
    }

    public function test_an_ollama_answer_cut_at_its_output_limit_says_so(): void
    {
        // Not streamed, Ollama always sets done: how the answer ended is done_reason.
        $sent = new \ArrayObject();
        $c = self::ollama($sent, ['model' => 'm', 'message' => ['content' => '{"a":'], 'done' => true, 'done_reason' => 'length', 'prompt_eval_count' => 10, 'eval_count' => 20]);
        $this->assertSame('length', $c->complete(self::MESSAGES)['stop_reason']);
        $whole = self::ollama($sent, ['model' => 'm', 'message' => ['content' => '{"a":1}'], 'done' => true, 'done_reason' => 'stop']);
        $this->assertSame('stop', $whole->complete(self::MESSAGES)['stop_reason']);

        // Through the engine's client: the cut answer is an AnswerCut, which a caller can ask again for a shorter one.
        self::configure('ollama', ['ollama' => ['base_url' => 'http://x:11434', 'model' => 'm']], ['ollama' => $c]);
        $this->expectException(AnswerCut::class);
        (new TaphraLlm('m', new LlmMeter()))->extract(self::SCHEMA, self::MESSAGES);
    }

    public function test_openai_strict_only_when_the_schema_fits(): void
    {
        $this->assertSame([false, true], [OpenAiClient::strictFits(self::LOOSE), OpenAiClient::strictFits(self::TIGHT)]);

        $sent = new \ArrayObject();
        $c = self::openai($sent, self::completion('{"a":"x"}'));
        $this->assertSame(['a' => 'x'], StructuredOutput::from($c)->schema(self::LOOSE)->extract(self::MESSAGES, ['max_tokens' => 16000, 'temperature' => 0.0]));
        $this->assertSame('https://api.openai.com/v1/chat/completions', $sent[0][0]);
        $this->assertSame([
            'model' => 'oa-fast',
            'messages' => self::MESSAGES,
            'max_completion_tokens' => 16000,
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'structured_output', 'schema' => self::LOOSE, 'strict' => false]],
        ], $sent[0][1], 'the exact request: strict off, the output room as max_completion_tokens, no temperature');

        StructuredOutput::from($c)->schema(self::TIGHT)->extract(self::MESSAGES);
        $this->assertTrue($sent[1][1]['response_format']['json_schema']['strict']);
    }

    public function test_strict_fits_every_object_of_the_schema_or_none(): void
    {
        $tight = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
        $list = static fn(array $item): array => ['type' => 'array', 'items' => $item];
        $loose = ['type' => 'object', 'properties' => ['n' => ['type' => 'string']], 'required' => ['n']];   // may carry more keys

        $this->assertTrue(OpenAiClient::strictFits($tight(['rows' => $list($tight(['n' => ['type' => 'string']]))])), 'a list of tight objects');
        $this->assertTrue(OpenAiClient::strictFits($tight([])), 'an object without properties');
        $this->assertTrue(OpenAiClient::strictFits($tight(['v' => ['anyOf' => [['type' => 'string'], $tight(['n' => ['type' => 'string']])]]])));
        $this->assertFalse(OpenAiClient::strictFits($tight(['rows' => $list($loose)])), 'an object in a list');
        $this->assertFalse(OpenAiClient::strictFits($tight(['one' => $loose])), 'a nested object');
        $this->assertFalse(OpenAiClient::strictFits($tight(['v' => ['anyOf' => [['type' => 'string'], $loose]]])), 'an object among choices');
        $this->assertFalse(OpenAiClient::strictFits($tight(['r' => ['$ref' => '#/$defs/r']]) + ['$defs' => ['r' => $loose]]), 'a definition');
        $this->assertFalse(OpenAiClient::strictFits(['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => [], 'additionalProperties' => false]), 'a property not required');
        $this->assertFalse(OpenAiClient::strictFits($list($tight(['n' => ['type' => 'string']]))), 'strict mode takes an object at the root only');
    }

    public function test_openai_is_sent_each_request_as_its_current_models_take_it(): void
    {
        $sent = new \ArrayObject();
        $c = self::openai($sent, self::completion('one line'));
        $this->assertSame('one line', $c->complete(self::MESSAGES, ['max_tokens' => 4096, 'temperature' => 0.2])['content']);
        $this->assertSame(['model' => 'oa-fast', 'messages' => self::MESSAGES, 'max_completion_tokens' => 4096], $sent[0][1]);

        // An embedding goes to another API, as Taphra sends it.
        $c->embed('x');
        $this->assertSame(['https://api.openai.com/v1/embeddings', ['model' => 'text-embedding-3-small', 'input' => 'x']], $sent[1]);
    }

    public function test_the_engine_reaches_openai_through_scourjets_client_its_cache_writes_priced_at_their_rate(): void
    {
        $sent = new \ArrayObject();
        $usage = ['prompt_tokens' => 10000, 'completion_tokens' => 200, 'prompt_tokens_details' => ['cached_tokens' => 4000, 'cache_write_tokens' => 5000]];
        $c = self::openai($sent, self::completion('{"a":"x"}', $usage, 'gpt-6-luna-2026-11-01'), ['api_key' => 'k', 'model' => 'gpt-6-luna']);
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'gpt-6-luna']], ['openai' => $c]);
        $meter = new LlmMeter();
        // The drafting settings (Planner::DRAFTING) ask temperature 0, which the current models refuse: not sent.
        $out = (new TaphraLlm('gpt-6-luna', $meter, 'llm'))->extract(self::LOOSE, self::MESSAGES, ['temperature' => 0.0]);
        $this->assertSame(['a' => 'x'], $out);
        $this->assertSame([
            'model' => 'gpt-6-luna',
            'messages' => self::MESSAGES,
            'max_completion_tokens' => TaphraLlm::EXTRACT_MAX_TOKENS,
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'structured_output', 'schema' => self::LOOSE, 'strict' => false]],
            'reasoning_effort' => 'medium',   // the effort of its purpose (harvester.yml ai.effort: llm)
        ], $sent[0][1]);

        // 1000 plain input tokens, 5000 written to the cache (its default 30 minutes), 4000 read from it.
        $this->assertEquals(new Usage(1000, 200, 5000, 0, 4000), Usage::fromApi($usage));
        $this->assertEqualsWithDelta((1000 * 0.10 + 200 * 0.50 + 5000 * 0.125 + 4000 * 0.01) / 1e6, $meter->usdSpent(), 1e-12);
        $this->assertSame(10000, $meter->inputTokens());
    }

    public function test_scourjets_clients_are_built_with_the_ai_layers_configuration(): void
    {
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast'], 'ollama' => ['base_url' => 'http://x:11434', 'model' => 'm'],
            'anthropic' => ['api_key' => 'a', 'model' => 'claude-haiku-5-5']]);
        $clients = new ProviderClients(false);
        $config = new \ReflectionProperty(AbstractProvider::class, 'config');
        // The AI layer's configuration, and the API each client shapes its requests for where Taphra 1.0 would pick another
        // (Chat Completions; a structured answer through the forced tool).
        $this->assertSame(['api_key' => 'k', 'model' => 'oa-fast', 'api' => 'chat'], $config->getValue($clients->for(new OpenAiProvider([]))));
        $this->assertSame(['base_url' => 'http://x:11434', 'model' => 'm'], $config->getValue($clients->for(new OllamaProvider([]))));
        $this->assertSame(['api_key' => 'a', 'model' => 'claude-haiku-5-5', 'structured_output' => 'tool'], $config->getValue($clients->for(new AnthropicProvider([]))));
    }

    public function test_provider_clients_swap_taphras_exact_classes_by_edition(): void
    {
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast'], 'ollama' => ['base_url' => 'http://x:11434', 'model' => 'm']]);
        $selfHosted = new ProviderClients(false);
        $this->assertInstanceOf(OpenAiClient::class, $selfHosted->for(new OpenAiProvider([])));
        $this->assertInstanceOf(OllamaClient::class, $selfHosted->for(new OllamaProvider([])));
        $this->assertInstanceOf(AnthropicClient::class, $selfHosted->for(new AnthropicProvider([])));

        // Any other client is used as it is: ScourJet's own, a subclass, a test's.
        $own = new OpenAiClient([]);
        $sub = new class([]) extends OllamaProvider {};
        $this->assertSame([$own, $sub], [$selfHosted->for($own), $selfHosted->for($sub)]);

        // Hosted keeps Taphra's OpenAI and Ollama clients; its Anthropic swap is as it was.
        $hosted = new ProviderClients(true);
        $openai = new OpenAiProvider([]);
        $ollama = new OllamaProvider([]);
        $this->assertSame([$openai, $ollama, $own], [$hosted->for($openai), $hosted->for($ollama), $hosted->for($own)]);
        $this->assertInstanceOf(AnthropicClient::class, $hosted->for(new AnthropicProvider([])));
    }

    public function test_openai_is_asked_the_calls_own_reasoning_effort(): void
    {
        $sent = new \ArrayObject();
        $c = self::openai($sent, self::completion('one line'));
        $c->withEffort('low')->complete(self::MESSAGES, ['max_tokens' => 4096]);
        $c->withEffort('medium')->complete(self::MESSAGES, ['max_tokens' => 4096]);
        $c->complete(self::MESSAGES, ['max_tokens' => 4096]);
        $this->assertSame(['model' => 'oa-fast', 'messages' => self::MESSAGES, 'max_completion_tokens' => 4096, 'reasoning_effort' => 'low'], $sent[0][1]);
        $this->assertSame('medium', $sent[1][1]['reasoning_effort']);
        $this->assertArrayNotHasKey('reasoning_effort', $sent[2][1], 'no effort named: the model\'s own default');

        // Through the engine's client: the effort of the call's purpose (harvester.yml ai.effort: judge is low).
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast']], ['openai' => $c]);
        (new TaphraLlm('oa-fast', new LlmMeter(), 'judge'))->complete(self::MESSAGES);
        $this->assertSame('low', $sent[3][1]['reasoning_effort']);
    }

    public function test_a_small_output_room_asks_no_reasoning(): void
    {
        $sent = new \ArrayObject();
        $c = self::openai($sent, self::completion('allow'));
        $c->withEffort('medium')->complete(self::MESSAGES, ['max_tokens' => 120]);
        $c->complete(self::MESSAGES, ['max_tokens' => 512]);
        $c->withEffort('medium')->complete(self::MESSAGES, ['max_tokens' => 513]);
        $this->assertSame(['model' => 'oa-fast', 'messages' => self::MESSAGES, 'max_completion_tokens' => 120, 'reasoning_effort' => 'none'], $sent[0][1]);
        $this->assertSame(['none', 'medium'], [$sent[1][1]['reasoning_effort'], $sent[2][1]['reasoning_effort']]);

        // A model that refuses none is asked its lowest effort instead, a dated id too.
        foreach (['gpt-6.2-sol', 'gpt-6.2-astra-2026-11-17'] as $i => $model) {
            self::openai($sent, self::completion('allow'), ['api_key' => 'k', 'model' => $model])->complete(self::MESSAGES, ['max_tokens' => 120]);
            $this->assertSame('low', $sent[3 + $i][1]['reasoning_effort'], $model);
        }
    }

    public function test_an_older_openai_model_is_sent_its_sampling_and_no_effort(): void
    {
        // A model before the reasoning ones (an install that chose it before this release) takes a temperature and no effort.
        $sent = new \ArrayObject();
        self::openai($sent, self::completion('one line'), ['api_key' => 'k', 'model' => 'gpt-4o'])->withEffort('low')
            ->complete(self::MESSAGES, ['max_tokens' => 120, 'temperature' => 0.0]);
        $this->assertSame(['model' => 'gpt-4o', 'messages' => self::MESSAGES, 'max_completion_tokens' => 120, 'temperature' => 0.0], $sent[0][1]);
    }

    public function test_sampling_and_effort_follow_the_models_family_not_its_id(): void
    {
        // The families before the reasoning ones (a GPT generation under 5), each id of them: dated, fine-tuned, any case.
        $older = ['gpt-4o', 'gpt-4o-2024-08-06', 'gpt-4.1-mini', 'gpt-4.5-preview', 'gpt-3.5-turbo', 'chatgpt-4o-latest',
            'ft:gpt-4o-mini-2024-07-18:acme::x1', 'GPT-4o'];
        // The reasoning ones: the o-series, GPT-5 and every later generation, and an id of no known family (a neutral id).
        $reasoning = ['gpt-6-luna', 'gpt-6.2-sol-2026-11-17', 'gpt-5', 'gpt-5.1-mini', 'gpt-10-mini', 'o3-mini', 'o4-mini', 'ft:o4-mini:acme::x2', 'oa-fast'];
        foreach (array_merge($older, $reasoning) as $model) {
            $sent = new \ArrayObject();
            self::openai($sent, self::completion('one line'), ['api_key' => 'k', 'model' => $model])->withEffort('low')
                ->complete(self::MESSAGES, ['max_tokens' => 4096, 'temperature' => 0.0]);
            $before = in_array($model, $older, true);
            $this->assertSame($before ? 0.0 : null, $sent[0][1]['temperature'] ?? null, "$model: its sampling");
            $this->assertSame($before ? null : 'low', $sent[0][1]['reasoning_effort'] ?? null, "$model: its effort");
            $this->assertSame(4096, $sent[0][1]['max_completion_tokens'], "$model: every chat model's output room");
        }
    }

    public function test_an_openai_refusal_is_a_refused_answer(): void
    {
        // OpenAI says a declined answer in the message's refusal, with no content, on finish reason stop.
        $declined = ['model' => 'oa-fast', 'choices' => [['message' => ['role' => 'assistant', 'content' => null, 'refusal' => 'I cannot help with that.'],
            'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 12]];
        $c = self::openai(new \ArrayObject(), $declined);
        $this->assertSame(['', 'refusal'], [$c->complete(self::MESSAGES)['content'], $c->complete(self::MESSAGES)['stop_reason']]);

        // Through the engine's client: a structured answer and a completion it declined are each an AnswerRefused, billed.
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast']], ['openai' => $c]);
        foreach (['extract', 'complete'] as $kind) {
            $meter = new LlmMeter();
            $llm = new TaphraLlm('oa-fast', $meter, 'extract');
            try {
                $kind === 'extract' ? $llm->extract(self::SCHEMA, self::MESSAGES) : $llm->complete(self::MESSAGES);
                $this->fail("$kind: a declined answer is no answer");
            } catch (AnswerRefused $e) {
                $this->assertStringStartsWith(AnswerRefused::MESSAGE, $e->getMessage());
                $this->assertSame([100, 12], [$meter->inputTokens(), $meter->outputTokens()], "$kind: billed");
            }
        }

        // An answer with no refusal reads as before.
        $this->assertSame('stop', self::openai(new \ArrayObject(), self::completion('one line'))->complete(self::MESSAGES)['stop_reason']);
    }

    public function test_an_openai_answer_cut_at_its_output_limit_says_so(): void
    {
        // Its thinking took the whole room: no text, finish reason length.
        $cut = ['model' => 'oa-fast', 'choices' => [['message' => ['role' => 'assistant', 'content' => null], 'finish_reason' => 'length']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 4096, 'completion_tokens_details' => ['reasoning_tokens' => 4096]]];
        $c = self::openai(new \ArrayObject(), $cut);
        $this->assertSame(['', 'length'], [$c->complete(self::MESSAGES)['content'], $c->complete(self::MESSAGES)['stop_reason']]);

        // Through the engine's client: a cut structured answer is an AnswerCut, billed in full.
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast']], ['openai' => $c]);
        $meter = new LlmMeter();
        try {
            (new TaphraLlm('oa-fast', $meter, 'extract'))->extract(self::SCHEMA, self::MESSAGES);
            $this->fail('a cut answer is no answer');
        } catch (AnswerCut $e) {
            $this->assertSame([100, 4096], [$meter->inputTokens(), $meter->outputTokens()]);
        }
    }

    public function test_a_call_goes_to_scourjets_own_client_self_hosted_only(): void
    {
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast'], 'ollama' => ['base_url' => 'http://x:11434', 'model' => 'm']]);
        $provider = new \ReflectionMethod(TaphraLlm::class, 'provider');
        $this->assertInstanceOf(OpenAiClient::class, $provider->invoke(new TaphraLlm('oa-fast'), 'oa-fast'));
        $this->assertInstanceOf(OllamaClient::class, $provider->invoke(new TaphraLlm('m', null, 'llm', 'ollama'), 'm'));
    }

    /** Hosted (its overlay installed), Taphra's own providers, as before. */
    public function test_hosted_calls_go_to_taphras_own_providers(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        self::configure('openai', ['openai' => ['api_key' => 'k', 'model' => 'oa-fast'], 'ollama' => ['base_url' => 'http://x:11434', 'model' => 'm']]);
        $provider = new \ReflectionMethod(TaphraLlm::class, 'provider');
        putenv('SCOURJET_EDITION=hosted');
        AI::reset();
        $this->assertSame(OpenAiProvider::class, get_class($provider->invoke(new TaphraLlm('oa-fast', null, 'llm', 'openai'), 'oa-fast')));
        $this->assertSame(OllamaProvider::class, get_class($provider->invoke(new TaphraLlm('m', null, 'llm', 'ollama'), 'm')));
    }

    public function test_a_local_models_call_costs_nothing_whatever_its_name(): void
    {
        // A model the name rule does not read as local: priced by its name alone, it would cost something.
        $model = 'gpt-oss:20b';
        $this->assertGreaterThan(0.0, ModelPrices::usd($model, new Usage(1000, 100)));

        $sent = new \ArrayObject();
        $c = self::ollama($sent, ['model' => $model, 'message' => ['content' => '{"a":1}'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1000, 'eval_count' => 100],
            ['base_url' => 'http://x:11434', 'model' => $model]);
        self::configure('ollama', ['ollama' => ['base_url' => 'http://x:11434', 'model' => $model]], ['ollama' => $c]);
        // A call gate that refuses whatever it is asked: a call that costs nothing is not asked about.
        ActiveCallGate::swap(static function (float $usd): void { throw new \RuntimeException("asked about a call of $usd USD"); });
        $this->dir = TestDir::make('sj_clients_');
        $rec = LlmRecorder::open($this->dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
        $meter = new LlmMeter();
        ActiveLlmTape::swap($rec);
        $this->assertSame(['a' => 1], (new TaphraLlm($model, $meter, 'extract'))->extract(self::SCHEMA, self::MESSAGES));
        ActiveLlmTape::swap(null);
        $this->assertSame([1000, 100, 0.0], [$meter->inputTokens(), $meter->outputTokens(), $meter->usdSpent()], 'counted, at no cost');
        $this->assertSame(0.0, (float) LlmReplay::read($rec->path())[0]['answer']['usd'], 'recorded at no cost');

        // Its replay spends what the run spent.
        AI::reset();
        ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
        $replayed = new LlmMeter();
        (new TaphraLlm($model, $replayed, 'extract'))->extract(self::SCHEMA, self::MESSAGES);
        $this->assertSame([1000, 0.0], [$replayed->inputTokens(), $replayed->usdSpent()]);
    }
}
