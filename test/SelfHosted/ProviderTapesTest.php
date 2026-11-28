<?php
namespace App\Test\SelfHosted;

use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay};
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A search's tape on each AI provider's shape: the planning and the pass recorded as they ran on the stand-in API (Anthropic,
 * OpenAI, Ollama, in their own wire formats), then replayed with the AI out of reach. The replay asks no model and no
 * search provider (their answers are the tape's), finds the same rows, and spends what the run spent (a local model's
 * calls are kept as local, at 0). The frozen replay works the same whichever provider recorded it.
 */
final class ProviderTapesTest extends TestCase
{
    private const PREFIX = 'sj_provider_tapes_';

    private string $dir = '';
    private ?FakeAi $ai = null;

    /** Where the error log went before the test: the providers a combination has no key for are said there, as expected. */
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');
        $this->dir = TestDir::make(self::PREFIX);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        $this->ai?->stop();
        SelfHostedSearch::tearDown();
        TestDir::remove($this->dir, self::PREFIX);
        ini_set('error_log', (string) $this->loggedTo);
    }

    /** @return array<string, array{0: string}> the configuration of each AI provider's shape (SelfHostedSearch::configurations) */
    public static function shapes(): array
    {
        return ['Anthropic' => ['recommended: Ujeebu and Anthropic'], 'OpenAI' => ['independent: Serper, the built-in fetcher, OpenAI'],
            'an OpenAI-compatible endpoint (local)' => ['independent: Serper, the built-in fetcher, a local endpoint'],
            'an OpenAI-compatible gateway (rates unknown)' => ['mixed: Serper then Ujeebu, the fetcher then Ujeebu, Anthropic plans, a gateway reads']];
    }

    #[DataProvider('shapes')]
    public function test_a_recorded_search_replays_offline_with_the_same_rows_and_spend(string $name): void
    {
        $this->ai = new FakeAi($this->dir, (array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/answers.json'), true));

        // Recorded: the run as it went, on the stand-in API.
        $live = $this->dir . '/live';
        mkdir($live);
        $config = SelfHostedSearch::configurations($this->ai)[$name];
        SelfHostedSearch::configure($live, $config);
        $rec = LlmRecorder::open($this->dir . '/tapes', 'ds', 'run', 10 * 1048576, 90, 100 * 1048576);
        ActiveLlmTape::swap($rec);
        $run = SelfHostedSearch::run(SelfHostedSearch::service($live, new FakeWeb()));
        ActiveLlmTape::swap(null);
        $calls = count($this->ai->calls());
        $this->assertGreaterThan(3, $calls, 'the planning and the pass asked the model');
        $tape = LlmReplay::read($rec->path());
        $answers = array_values(array_filter($tape, static fn(array $e): bool => isset($e['answer'])));
        $this->assertCount($calls, $answers, 'every AI call is on the tape');
        $usd = array_sum(array_map(static fn(array $e): float => (float) ($e['answer']['usd'] ?? 0.0), $answers));
        $free = str_contains($name, 'local endpoint');
        $free ? $this->assertSame(0.0, $usd, 'a local model\'s calls, at no cost') : $this->assertGreaterThan(0.0, $usd);

        // Replayed: the AI is out of reach, the answers are the tape's.
        $this->ai->stop();
        $this->ai = null;
        SelfHostedSearch::tearDown();
        $again = $this->dir . '/again';
        mkdir($again);
        mkdir($this->dir . '/offline');
        $offline = new FakeAi($this->dir . '/offline');
        $offline->stop();   // its address now answers nothing: a call that reached it would fail
        SelfHostedSearch::configure($again, SelfHostedSearch::configurations($offline)[$name]);
        $replay = LlmReplay::fromFiles([$rec->path()]);
        ActiveLlmTape::swap($replay);
        $web = new FakeWeb();
        $back = SelfHostedSearch::run(SelfHostedSearch::service($again, $web));
        ActiveLlmTape::swap(null);

        $names = static fn(array $rows): array => array_map(static fn(array $r): string => (string) ($r['name'] ?? ''), $rows);
        $this->assertNull($back['error'], (string) $back['error']);
        $this->assertEqualsCanonicalizing($names($run['rows']), $names($back['rows']), 'the same rows');
        $this->assertEqualsCanonicalizing(array_column($run['rows'], 'phone'), array_column($back['rows'], 'phone'));
        $stats = $replay->stats();
        $this->assertSame(0, (int) array_sum((array) ($stats['missed_by_purpose'] ?? [])), 'every call answered from the tape: ' . json_encode($stats));
        $this->assertNotContains('serper', $web->providersUsed(), 'the search provider\'s answers are the tape\'s too');
    }
}
