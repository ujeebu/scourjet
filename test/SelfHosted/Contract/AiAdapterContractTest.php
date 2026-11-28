<?php
namespace App\Test\SelfHosted\Contract;

use App\Lib\Harvester\Llm\{ActiveHalt, AiTransport, AnswerRefused, Models, TaphraLlm};
use App\Lib\Harvester\LlmMeter;
use App\Lib\Settings\{Connection, Routing, SelfHostedBoot};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * The contract of each AI adapter ScourJet 1.0 ships (Anthropic, OpenAI, an OpenAI-compatible endpoint), in both AI roles,
 * against stand-ins of their APIs in their own wire formats (test/Support/ai-contract-router.php), the network blocked:
 * success, an empty answer, an answer that is no JSON, a refused key, a rate limit (waited out by its Retry-After, or past
 * the bounded retries), a server error, a time-out, an invalid request, a declined answer, cancellation, the usage of each
 * attempt and how it is priced, the fallback order (a refused key never asked again; an invalid request and a declined
 * answer never sent to another; a local endpoint never handing a call to a cloud one), and the planner and the reader
 * routed independently. The tapes verify the integration's logic, not whether a service is up today.
 */
final class AiAdapterContractTest extends TestCase
{
    private const PREFIX = 'sj_ai_contract_';
    private const SCHEMA = ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer']];
    private const MESSAGES = [['role' => 'system', 'content' => 'Answer.'], ['role' => 'user', 'content' => 'x']];

    private static ?TestServer $server = null;
    private static string $dir = '';
    /** @var list<float> */
    private array $waits = [];
    private string|false $loggedTo = false;

    public static function setUpBeforeClass(): void
    {
        self::$dir = TestDir::make(self::PREFIX);
        self::$server = new TestServer(dirname(__DIR__, 3), self::$dir . '/server.log', ['PATH' => (string) getenv('PATH'), 'SJ_CONTRACT_DIR' => self::$dir, 'PHP_CLI_SERVER_WORKERS' => '4'],
            dirname(__DIR__, 2) . '/Support/ai-contract-router.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        TestDir::remove(self::$dir, self::PREFIX);
    }

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');
        foreach (glob(self::$dir . '/hits-*') ?: [] as $f) { unlink($f); }
        @unlink(self::$dir . '/requests.jsonl');
        $this->waits = [];
        AiTransport::sleepWith(fn(float $s) => $this->waits[] = $s);
        // The refused connections a process remembers: none at a test's start.
        (new \ReflectionProperty(TaphraLlm::class, 'refusedConnections'))->setValue(null, []);
    }

    protected function tearDown(): void
    {
        AiTransport::sleepWith(null);
        ActiveHalt::swap(null);
        SelfHostedBoot::use(null);
        AI::reset();
        ini_set('error_log', (string) $this->loggedTo);
    }

    /** @return array<string, array{0: string}> */
    public static function adapters(): array
    {
        return ['Anthropic' => ['anthropic'], 'OpenAI' => ['openai'], 'an OpenAI-compatible endpoint' => ['compatible']];
    }

    /** A connection of $adapter at the stand-in's $scenario. @param array<string, mixed> $options */
    private static function conn(string $id, string $adapter, string $scenario, array $options = []): array
    {
        return [$id => ['adapter' => $adapter, 'key' => 'contract-key-0123', 'base_url' => self::$server->url('/' . $scenario . '/v1'), 'options' => $options
            + ($adapter === 'compatible' ? ['reader_model' => 'model-a', 'planner_model' => 'model-b'] : [])]];
    }

    /** The routing of $connections, the reader and the planner each tried on them in this order, in force with a 1-second time limit. */
    private static function route(array $connections, ?array $planner = null): Routing
    {
        $env = [];
        $conns = [];
        foreach ($connections as $id => $c) { $conns[$id] = Connection::fromArray($id, $c, $env); }
        $list = array_map(static fn(string $id): array => ['connection' => $id, 'model' => ''], array_keys($connections));
        $r = Routing::withRoles($conns, ['reader' => $list, 'planner' => $planner ?? $list, 'serp' => [], 'page' => [], 'js_page' => [], 'crawl' => []]);
        SelfHostedBoot::use($r);
        AI::configure(['default_provider' => TaphraLlm::ROUTED, 'providers' => [TaphraLlm::ROUTED => ['model' => $r->readerModel()]],
            'agent' => ['timeout_seconds' => 1], 'logging' => ['enabled' => false]]);
        return $r;
    }

    private static function hits(string $scenario): int
    {
        return (int) @file_get_contents(self::$dir . '/hits-' . $scenario);
    }

    /** @return list<array<string, mixed>> */
    private static function requests(): array
    {
        return array_map(static fn(string $l): array => (array) json_decode($l, true), file(self::$dir . '/requests.jsonl', FILE_IGNORE_NEW_LINES) ?: []);
    }

    private static function reader(?LlmMeter $meter = null): TaphraLlm
    {
        return new TaphraLlm(Models::fast(), $meter, 'extract');
    }

    #[DataProvider('adapters')]
    public function test_success_is_read_counted_and_priced(string $adapter): void
    {
        $r = self::route(self::conn('a', $adapter, 'ok'));
        $meter = new LlmMeter();
        $this->assertSame(['answer' => 'ok'], self::reader($meter)->extract(self::SCHEMA, self::MESSAGES));
        $req = self::requests()[0];
        $this->assertSame([$adapter === 'anthropic' ? '/v1/messages' : '/v1/chat/completions', $r->readerModel(), true], [$req['path'], $req['model'], $req['auth']]);
        $this->assertSame(1000, $meter->inputTokens());
        if ($adapter === 'compatible') {
            $this->assertSame([0.0, 1100], [$meter->usdSpent(), $meter->unpricedTokens()], 'no rates: its dollars stay unknown, its tokens are counted');
        } else {
            $this->assertGreaterThan(0.0, $meter->usdSpent(), 'priced from the table');
            $this->assertSame(0, $meter->unpricedTokens());
        }
    }

    public function test_an_endpoints_own_rates_price_it_and_a_local_one_sends_no_key(): void
    {
        $c = self::conn('a', 'compatible', 'ok', ['rates' => ['input' => 1.0, 'output' => 2.0]]);
        $c['a']['key'] = '';
        self::route($c);
        $meter = new LlmMeter();
        self::reader($meter)->extract(self::SCHEMA, self::MESSAGES);
        $this->assertEqualsWithDelta((1000 * 1.0 + 100 * 2.0) / 1e6, $meter->usdSpent(), 1e-12);
        $this->assertFalse(self::requests()[0]['auth'], 'no Authorization header without a key');
        $this->assertSame('json_schema', self::requests()[0]['format']);
    }

    /**
     * A server that refuses max_tokens for max_completion_tokens, and a temperature other than its default (OpenAI's API on its
     * current models, reached as an OpenAI-compatible endpoint): the endpoint client adapts once, when the server says so, and
     * the address's next calls go out adapted (no 400 again); a server that takes max_tokens keeps getting it.
     */
    public function test_an_endpoint_that_wants_max_completion_tokens_and_no_temperature_is_adapted_to_once(): void
    {
        $r = self::route(self::conn('a', 'compatible', 'newparams'));
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame(2, self::hits('newparams'), 'refused for max_tokens, then answered with max_completion_tokens');
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame(3, self::hits('newparams'), 'the next call goes out adapted: one request');
        // A call that sends a temperature the server refuses: asked again without it, and the address keeps that too.
        $client = \App\Lib\Harvester\Llm\ProviderClients::forConnection($r->connection('a'), 'model-a');
        $client->complete([['role' => 'user', 'content' => 'hi']], ['temperature' => 0.2, 'max_tokens' => 50]);
        $this->assertSame(5, self::hits('newparams'), 'refused for the temperature, then answered');
        $client->complete([['role' => 'user', 'content' => 'hi']], ['temperature' => 0.2, 'max_tokens' => 50]);
        $this->assertSame(6, self::hits('newparams'), 'adapted from then on');
    }

    public function test_json_mode_for_a_server_that_takes_no_schema(): void
    {
        self::route(self::conn('a', 'compatible', 'ok', ['json' => 'object']));
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame('json_object', self::requests()[0]['format']);
    }

    #[DataProvider('adapters')]
    public function test_the_role_falls_back_in_order_and_a_refused_key_is_not_asked_again(string $adapter): void
    {
        self::route(self::conn('a', $adapter, 'auth') + self::conn('b', $adapter, 'server') + self::conn('c', $adapter, 'ok'));
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame([1, 1, 1], [self::hits('auth'), self::hits('server'), self::hits('ok')], 'a refused key, a server error, then the next');
        self::reader()->extract(self::SCHEMA, self::MESSAGES);
        $this->assertSame([1, 2, 2], [self::hits('auth'), self::hits('server'), self::hits('ok')], 'the refused connection is not asked again');
    }

    #[DataProvider('adapters')]
    public function test_an_invalid_request_and_a_declined_answer_are_never_sent_to_another(string $adapter): void
    {
        self::route(self::conn('a', $adapter, 'invalid') + self::conn('c', $adapter, 'ok'));
        try {
            self::reader()->extract(self::SCHEMA, self::MESSAGES);
            $this->fail('an invalid request is final');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('model not found', $e->getMessage());
        }
        $this->assertSame(0, self::hits('ok'));
        self::route(self::conn('a', $adapter, 'refusal') + self::conn('c', $adapter, 'ok'));
        try {
            self::reader()->extract(self::SCHEMA, self::MESSAGES);
            $this->fail('a declined answer is final');
        } catch (AnswerRefused) {
        }
        $this->assertSame(0, self::hits('ok'));
    }

    #[DataProvider('adapters')]
    public function test_a_rate_limit_is_waited_out_by_its_retry_after_and_past_its_retries_goes_to_the_next(string $adapter): void
    {
        self::route(self::conn('a', $adapter, 'throttle1'));
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame([[1.0], 2], [$this->waits, self::hits('throttle1')], 'waited its Retry-After, asked again once');
        // A Retry-After past the longest wait: not waited for; the next connection is asked.
        $this->waits = [];
        self::route(self::conn('a', $adapter, 'throttle') + self::conn('c', $adapter, 'ok'));
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame([[], 1], [$this->waits, self::hits('throttle')]);
    }

    #[DataProvider('adapters')]
    public function test_a_time_out_goes_to_the_next(string $adapter): void
    {
        self::route(self::conn('a', $adapter, 'slow') + self::conn('c', $adapter, 'ok'));
        $this->assertSame(['answer' => 'ok'], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame([1, 1], [self::hits('slow'), self::hits('ok')]);
    }

    #[DataProvider('adapters')]
    public function test_an_answer_that_is_no_json_fails_plainly_or_goes_to_the_next_its_usage_counted(string $adapter): void
    {
        foreach (['prose', 'empty'] as $bad) {
            self::route(self::conn('a', $adapter, $bad));
            try {
                self::reader()->extract(self::SCHEMA, self::MESSAGES);
                $this->fail("$bad: no rows from an answer that is no JSON");
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e, $e->getMessage());
            }
        }
        self::route(self::conn('a', $adapter, 'prose') + self::conn('c', $adapter, 'ok'));
        $meter = new LlmMeter();
        $this->assertSame(['answer' => 'ok'], self::reader($meter)->extract(self::SCHEMA, self::MESSAGES));
        $this->assertGreaterThanOrEqual(2000, $meter->inputTokens(), 'the billed attempt is counted too');
    }

    #[DataProvider('adapters')]
    public function test_a_stopped_pass_makes_no_call(string $adapter): void
    {
        self::route(self::conn('a', $adapter, 'ok'));
        ActiveHalt::swap(static fn(): bool => true);
        $this->assertSame([], self::reader()->extract(self::SCHEMA, self::MESSAGES));
        $this->assertSame(0, self::hits('ok'));
    }

    public function test_a_local_endpoint_never_hands_a_call_to_a_cloud_one(): void
    {
        // The local one fails; the cloud one is OpenAI's own address, which a call would reach (the network guard would refuse it).
        $c = self::conn('local', 'compatible', 'server') + ['cloud' => ['adapter' => 'openai', 'key' => 'contract-key-0123']];
        self::route($c);
        try {
            self::reader()->extract(self::SCHEMA, self::MESSAGES);
            $this->fail('the local endpoint failed, and nothing else was asked');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('internal error', $e->getMessage(), 'the local failure, not a refused network call');
        }
        $this->assertSame(1, self::hits('server'));
    }

    public function test_the_planner_and_the_reader_are_routed_independently(): void
    {
        $r = self::route(self::conn('reads', 'compatible', 'ok') + self::conn('plans', 'anthropic', 'ok'), [['connection' => 'plans', 'model' => '']]);
        $this->assertSame(['claude-sonnet-5-5', 'model-a'], [Models::strong(), Models::fast()]);
        (new TaphraLlm(Models::strong(), null, 'source_plan', null, true))->extract(self::SCHEMA, self::MESSAGES);   // the deciding model, sent by name
        self::reader()->extract(self::SCHEMA, self::MESSAGES);
        $seen = array_map(static fn(array $q): string => $q['path'] . ' ' . $q['model'], self::requests());
        $this->assertSame(['/v1/messages claude-sonnet-5-5', '/v1/chat/completions model-a'], $seen);
        $this->assertSame('planner', $r->roleOf('claude-opus-4-8'), 'a planning model the code names goes to the planner');
    }
}
