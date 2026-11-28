<?php
namespace App\Test\Extract;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Llm\{ActiveLlmTape, AnswerCut, Llm, LlmRecorder, LlmReplay, TaphraLlm};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * A listing page whose entries one answer cannot hold: live, a conference list read twice, both answers
 * cut at 16,000 tokens ($0.17 for no row). When both answers are cut, the page is asked once more for a
 * compact answer, its first 40 entries; this only runs where the read gives nothing today.
 */
final class CompactPageReadTest extends TestCase
{
    private const FIELDS = ['conference_name', 'start_date', 'city'];

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        AI::reset();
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

    /** $n rows, in page order. */
    private static function rows(int $n): array
    {
        return ['rows' => array_map(static fn(int $i): array => ['conference_name' => "Conf $i", 'start_date' => '2027-03-0' . (1 + $i % 9), 'city' => 'Berlin', '_detail_url' => "https://c.test/$i"], range(1, $n))];
    }

    public function test_a_page_cut_twice_is_asked_once_more_for_its_first_entries(): void
    {
        $llm = self::llm([new AnswerCut(16000), new AnswerCut(16000), self::rows(60)]);

        $rows = (new LlmExtractor($llm, 'claude-haiku-4-5-20251001'))->rows('PAGE OF 150 CONFERENCES', self::FIELDS, '', 'tech conference');

        $this->assertCount(3, $llm->calls);
        [$first, $second, $compact] = $llm->calls;
        $this->assertSame($first, $second, 'the retry is the same call, as before');
        $this->assertSame(LlmExtractor::COMPACT_ROWS, $compact['schema']['properties']['rows']['maxItems']);
        $this->assertStringContainsString('COMPACT ANSWER', $compact['messages'][0]['content']);
        $this->assertStringContainsString('first 40 entries, in the order the page shows them', $compact['messages'][0]['content']);
        $this->assertStringStartsWith($first['messages'][0]['content'], $compact['messages'][0]['content'], 'the same instructions, then the compact one');
        $this->assertSame($first['messages'][1], $compact['messages'][1], 'the same page');
        $this->assertSame(LlmExtractor::COMPACT_MAX_TOKENS, $compact['opts']['max_tokens']);
        $this->assertCount(40, $rows, 'kept to the first 40, in page order');
        $this->assertSame('Conf 1', $rows[0]['conference_name']);
        $this->assertSame('Conf 40', $rows[39]['conference_name']);
    }

    public function test_only_a_read_that_gives_nothing_today_is_asked_again(): void
    {
        // Cut once, then a whole answer: as before, no compact call.
        $llm = self::llm([new AnswerCut(16000), self::rows(55)]);
        $this->assertCount(55, (new LlmExtractor($llm, 'm'))->rows('page', self::FIELDS));
        $this->assertCount(2, $llm->calls);
        // Two other failures: as before, the read fails, no compact call.
        $llm = self::llm([new \RuntimeException('overloaded'), new \RuntimeException('overloaded'), self::rows(5)]);
        try { (new LlmExtractor($llm, 'm'))->rows('page', self::FIELDS); $this->fail('fails as before'); } catch (\RuntimeException) {}
        $this->assertCount(2, $llm->calls);
        // One record's page: never asked compact.
        $llm = self::llm([new AnswerCut(16000), new AnswerCut(16000), ['conference_name' => 'X']]);
        try { (new LlmExtractor($llm, 'm'))->record('page', self::FIELDS); $this->fail('fails as before'); } catch (\RuntimeException) {}
        $this->assertCount(2, $llm->calls);
        // Cut a third time: the read fails, as it did.
        $llm = self::llm([new AnswerCut(16000), new AnswerCut(16000), new AnswerCut(8000)]);
        try { (new LlmExtractor($llm, 'm'))->rows('page', self::FIELDS); $this->fail('fails'); } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cut at the output limit', $e->getMessage());
        }
    }

    public function test_a_recorded_compact_read_replays_exactly(): void
    {
        $dir = TempDir::make('sj_compact_');
        $replies = new \ArrayObject([
            ['content' => '{"rows":[]}', 'stop_reason' => 'max_tokens', 'usage' => ['input_tokens' => 12736, 'output_tokens' => 16000]],
            ['content' => '{"rows":[]}', 'stop_reason' => 'max_tokens', 'usage' => ['input_tokens' => 12736, 'output_tokens' => 16000]],
            ['content' => (string) json_encode(self::rows(40)), 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 12800, 'output_tokens' => 4100]],
        ]);
        $p = new class($replies) implements ProviderInterface {
            public function __construct(private \ArrayObject $replies) {}
            public function complete(array $messages, array $options = []): array
            {
                $all = $this->replies->getArrayCopy();
                if ($all === []) { throw new \LogicException('the replay reached the model'); }
                $next = array_shift($all);
                $this->replies->exchangeArray($all);
                return $next;
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { return $this; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'anthropic', 'providers' => ['anthropic' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $p]);
        $rec = LlmRecorder::open($dir, 'ds', 'run', 10 << 20, 90, 1 << 30);
        ActiveLlmTape::swap($rec);
        $live = (new LlmExtractor(new TaphraLlm('claude-haiku-4-5-20251001', null, 'extract'), 'claude-haiku-4-5-20251001'))->rows('PAGE', self::FIELDS);
        ActiveLlmTape::swap(null);
        $this->assertCount(40, $live);
        $this->assertCount(3, LlmReplay::read($rec->path()), 'both cuts and the compact answer are recorded');

        $replay = LlmReplay::fromFiles([$rec->path()], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $again = (new LlmExtractor(new TaphraLlm('claude-haiku-4-5-20251001', null, 'extract'), 'claude-haiku-4-5-20251001'))->rows('PAGE', self::FIELDS);
        $this->assertSame($live, $again);
        $this->assertSame(0, $replay->stats()['misses']);
        TempDir::remove($dir, 'sj_compact_');
    }
}
