<?php
namespace App\Test\Llm;

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmCall, LlmLog, LlmRecorder, LlmReplay, LlmReplayMiss, TaphraLlm};
use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * Per-run recording of every LLM answer (LlmRecorder) and its offline replay (LlmReplay): the
 * recorded answers come back exactly, by key; an unrecorded call fails loudly; no key is stored;
 * the recordings are capped and expire.
 */
final class LlmRecordingTest extends TestCase
{
    private string $dir;
    private ?\Taphra\Ai\ProviderInterface $provider = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_llmrec_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        AI::reset();
        putenv('SJ_TEST_API_KEY');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Every AI provider name answers with $answer(messages, schema) (a scripted model). */
    private function model(\Closure $answer): \ArrayObject
    {
        $calls = new \ArrayObject();
        $p = new class($answer, $calls) implements ProviderInterface {
            private array $schema = [];
            public function __construct(private \Closure $answer, private \ArrayObject $calls) {}
            public function complete(array $messages, array $options = []): array
            {
                $this->calls->append($messages);
                $out = ($this->answer)($messages, $this->schema);
                return ['content' => is_string($out) ? $out : json_encode($out), 'usage' => ['input_tokens' => 120, 'output_tokens' => 30]];
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { $c = clone $this; $c->schema = $schema; return $c; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'anthropic', 'providers' => ['anthropic' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $p, 'openai' => $p, 'ollama' => $p]);
        return $calls;
    }

    /** No model can be reached: any call to it fails the test. */
    private function noModel(): \ArrayObject
    {
        return $this->model(function (): never { throw new \LogicException('the replay reached the model'); });
    }

    private const SCHEMA = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']], 'required' => ['rows']];

    private function msgs(string $page): array
    {
        return [['role' => 'system', 'content' => 'Read the entries.'], ['role' => 'user', 'content' => "PAGE TEXT:\n$page"]];
    }

    private function recorder(string $run = 'run1', int $maxBytes = 10 * 1048576): LlmRecorder
    {
        return LlmRecorder::open($this->dir, 'ds1', $run, $maxBytes, 90, 2048 * 1048576);
    }

    /** Records what $calls does with the scripted model; the recording's file. */
    private function record(\Closure $calls, string $run = 'run1', int $maxBytes = 10 * 1048576): string
    {
        $this->model(static fn(array $m, array $schema) => $schema === [] ? 'text: ' . strlen($m[1]['content'])
            : ['rows' => [['name' => 'Entry ' . strlen($m[1]['content'])]]]);
        $rec = $this->recorder($run, $maxBytes);
        $prev = ActiveLlmTape::swap($rec);
        try { $calls(); } finally { ActiveLlmTape::swap($prev); }
        return $rec->path();
    }

    public function test_a_recorded_run_replays_exactly_without_reaching_the_model(): void
    {
        $live = [];
        $meterLive = new LlmMeter();
        $file = $this->record(function () use (&$live, $meterLive): void {
            $llm = new TaphraLlm('model-a', $meterLive, 'extract');
            $live[] = $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal, +212 600 000 001'));
            $live[] = $llm->complete($this->msgs('one line'));
            $live[] = (new TaphraLlm('model-b', $meterLive, 'judge'))->extract(self::SCHEMA, $this->msgs('another page, longer'));
        });
        $this->assertFileExists($file);
        $this->assertSame($this->dir . '/ds1/run1.jsonl.gz', $file);

        $calls = $this->noModel();
        $replay = LlmReplay::fromFiles([$file]);
        ActiveLlmTape::swap($replay);
        $meter = new LlmMeter();
        $again = [];
        $llm = new TaphraLlm('model-a', $meter, 'extract');
        $again[] = $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal, +212 600 000 001'));
        $again[] = $llm->complete($this->msgs('one line'));
        $again[] = (new TaphraLlm('model-b', $meter, 'judge'))->extract(self::SCHEMA, $this->msgs('another page, longer'));

        $this->assertSame($live, $again);
        $this->assertCount(0, $calls, 'no call reached the model');
        $this->assertSame($meterLive->calls(), $meter->calls());
        $this->assertSame($meterLive->inputTokens(), $meter->inputTokens());
        $this->assertSame($meterLive->outputTokens(), $meter->outputTokens());
        $stats = $replay->stats();
        $this->assertSame(3, $stats['answered']);
        $this->assertSame(0, $stats['misses']);
    }

    public function test_a_record_keeps_the_raw_answer_the_parsed_result_usage_cost_and_time(): void
    {
        $file = $this->record(function (): void {
            (new TaphraLlm('model-a', new LlmMeter(), 'extract'))->extract(self::SCHEMA, $this->msgs('Dr. Amal'));
        });
        $entries = LlmReplay::read($file);
        $this->assertCount(1, $entries);
        $e = $entries[0];
        $this->assertSame(64, strlen($e['key']));
        $this->assertSame('extract', $e['purpose']);
        $this->assertSame('model-a', $e['model']);
        $this->assertSame('{"rows":[{"name":"Entry 19"}]}', $e['answer']['content']);
        $this->assertSame(['rows' => [['name' => 'Entry 19']]], $e['answer']['parsed']);
        // A structured extract's usage is the one the API reported for it (no longer an estimate from the text), priced at its model's rates.
        $this->assertSame(['in' => 120, 'out' => 30, 'approx' => false], $e['answer']['usage']);
        $this->assertEqualsWithDelta((120 * 1.0 + 30 * 5.0) / 1_000_000, $e['answer']['usd'], 1e-12);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $e['at']);
        $this->assertStringContainsString('Dr. Amal', json_encode($e['messages']), 'the page text is kept as it was');
    }

    public function test_a_call_not_in_the_recording_fails_loudly_and_is_counted_by_purpose(): void
    {
        $file = $this->record(function (): void {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('Dr. Amal'));
        });
        $this->noModel();
        $replay = LlmReplay::fromFiles([$file]);
        ActiveLlmTape::swap($replay);

        try {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('Dr. Amal, with a changed prompt'));
            $this->fail('a miss must throw');
        } catch (LlmReplayMiss $e) {
            $this->assertStringContainsString('extract', $e->getMessage());
        }
        try {
            (new TaphraLlm('model-a', null, 'judge'))->complete($this->msgs('Dr. Amal'));
            $this->fail('a miss must throw');
        } catch (LlmReplayMiss) {
        }
        $stats = $replay->stats();
        $this->assertSame(2, $stats['misses']);
        $this->assertSame(['extract' => 1, 'judge' => 1], $stats['missed_by_purpose']);
        $this->assertSame(['extract' => 1], $stats['unused_by_purpose'], 'the recorded answer the changed prompt no longer asks for');
    }

    public function test_the_same_model_purpose_and_prompt_but_another_schema_or_params_is_another_key(): void
    {
        $base = new LlmCall('extract', 'm', 'extract', $this->msgs('x'), self::SCHEMA, ['max_tokens' => 100]);
        $this->assertSame($base->key(), (new LlmCall('extract', 'm', 'extract', $this->msgs("x  \r\n"), self::SCHEMA, ['max_tokens' => 100]))->key(), 'line ends and trailing blanks are normalised');
        $this->assertSame($base->key(), (new LlmCall('extract', 'm', 'extract', $this->msgs('x'), ['required' => ['rows'], 'properties' => ['rows' => ['type' => 'array']], 'type' => 'object'], ['max_tokens' => 100]))->key(), 'key order does not matter');
        $this->assertNotSame($base->key(), (new LlmCall('judge', 'm', 'extract', $this->msgs('x'), self::SCHEMA, ['max_tokens' => 100]))->key());
        $this->assertNotSame($base->key(), (new LlmCall('extract', 'n', 'extract', $this->msgs('x'), self::SCHEMA, ['max_tokens' => 100]))->key());
        $this->assertNotSame($base->key(), (new LlmCall('extract', 'm', 'extract', $this->msgs('x'), ['type' => 'object'], ['max_tokens' => 100]))->key());
        $this->assertNotSame($base->key(), (new LlmCall('extract', 'm', 'extract', $this->msgs('x'), self::SCHEMA, ['max_tokens' => 200]))->key());
        $this->assertNotSame($base->key(), (new LlmCall('extract', 'm', 'extract', $this->msgs('y'), self::SCHEMA, ['max_tokens' => 100]))->key());
    }

    public function test_nearest_mode_answers_a_miss_with_the_closest_recorded_call_of_its_purpose_for_diagnosis(): void
    {
        $file = $this->record(function (): void {
            $llm = new TaphraLlm('model-a', null, 'extract');
            $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal Benali dental clinic Casablanca'));
            $llm->extract(self::SCHEMA, $this->msgs('Totally different page about Rabat orthodontists and more'));
        });
        $this->noModel();
        $replay = LlmReplay::fromFiles([$file], LlmReplay::NEAREST);
        ActiveLlmTape::swap($replay);
        $out = (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('Dr. Amal Benali dental clinic in Casablanca'));
        $this->assertSame(['rows' => [['name' => 'Entry 51']]], $out);
        $stats = $replay->stats();
        $this->assertSame(1, $stats['misses'], 'a nearest answer is still a miss');
        $this->assertSame(1, $stats['nearest']);
    }

    public function test_an_edited_prompt_is_answered_from_the_content_key_and_counted_apart(): void
    {
        $file = $this->record(function (): void {
            $llm = new TaphraLlm('model-a', null, 'extract');
            $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal, +212 600 000 001'));
            $llm->extract(self::SCHEMA, $this->msgs('Dr. Karim, +212 600 000 002'));
        });
        $this->noModel();
        $edited = static fn(string $page): array => [['role' => 'system', 'content' => 'Read the entries. An entry of another kind is no row.'], ['role' => 'user', 'content' => "PAGE TEXT:\n$page"]];
        // A description reworded and a marker added keep the schema's fingerprint.
        $schema = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array', 'description' => 'every entry']], 'required' => ['rows']];

        $strict = LlmReplay::fromFiles([$file], LlmReplay::EXACT);
        ActiveLlmTape::swap($strict);
        try {
            (new TaphraLlm('model-a', null, 'extract'))->extract($schema, $edited('Dr. Amal, +212 600 000 001'));
            $this->fail('exact mode never falls back');
        } catch (LlmReplayMiss) {
        }

        $replay = LlmReplay::fromFiles([$file], LlmReplay::CONTENT);
        ActiveLlmTape::swap($replay);
        $llm = new TaphraLlm('model-b', null, 'extract');
        $this->assertSame(['rows' => [['name' => 'Entry 38']]], $llm->extract($schema, $edited('Dr. Karim, +212 600 000 002')));
        $this->assertSame(['rows' => [['name' => 'Entry 37']]], $llm->extract($schema, $edited('Dr. Amal, +212 600 000 001')));
        try {
            $llm->extract($schema, $edited('A page the run never read'));
            $this->fail('another page is still a miss');
        } catch (LlmReplayMiss) {
        }
        $s = $replay->stats();
        $this->assertSame(['exact', 'content', 'similar'], $s['order']);
        $this->assertSame(0, $s['answered_exact']);
        $this->assertSame(2, $s['answered_content']);
        $this->assertSame(['extract' => 2], $s['content_by_purpose']);
        $this->assertSame(1, $s['misses']);
        $this->assertSame(0, $s['reused']);
        $this->assertSame([], $s['unused_by_purpose']);
        $this->assertCount(1, $s['content_prompts'], 'the one edited prompt the answers were served under');
        $this->assertStringStartsWith('extract:', $s['content_prompts'][0]);
        $this->assertEqualsWithDelta(2 / 3, $s['content_share'], 0.001);
    }

    public function test_a_prompt_whose_only_change_is_its_spend_or_time_is_still_the_recorded_prompt(): void
    {
        $summary = static fn(int $credits, int $seconds): array => [['role' => 'system', 'content' => 'Check the pass.'],
            ['role' => 'user', 'content' => "PASS 1:\n" . json_encode(['hosts' => [['host' => 'a.test', 'credits' => $credits, 'rows' => 4]], 'seconds' => $seconds, 'llm_usd' => 0.17], JSON_PRETTY_PRINT)]];
        $file = $this->record(function () use ($summary): void {
            (new TaphraLlm('model-a', null, 'planner'))->extract(self::SCHEMA, $summary(60, 402));
        });
        $this->noModel();
        $replay = LlmReplay::fromFiles([$file], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        // A replay pays nothing for its saved pages and runs in no time.
        (new TaphraLlm('model-a', null, 'planner'))->extract(self::SCHEMA, $summary(0, 3));
        $s = $replay->stats();
        $this->assertSame(1, $s['answered_exact']);
        $this->assertSame(1, $s['answered_volatile']);
        $this->assertSame(0, $s['answered_content']);
        try {
            (new TaphraLlm('model-a', null, 'planner'))->extract(self::SCHEMA, [['role' => 'system', 'content' => 'Check the pass.'],
                ['role' => 'user', 'content' => "PASS 1:\n" . json_encode(['hosts' => [['host' => 'a.test', 'credits' => 0, 'rows' => 5]]], JSON_PRETTY_PRINT)]]);
            $this->fail('a value that is data (rows) still makes another prompt');
        } catch (LlmReplayMiss) {
        }
    }

    public function test_past_a_run_stopped_on_its_limit_a_call_beyond_every_recorded_one_gets_an_empty_answer_counted_apart(): void
    {
        $file = $this->record(function (): void {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('the part the run read'));
        });
        $this->noModel();
        $replay = LlmReplay::fromFiles([$file], LlmReplay::EXACT);
        $replay->stoppedOnLimit();
        ActiveLlmTape::swap($replay);
        try {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('a part read before the recorded one'));
            $this->fail('while a recorded call of its purpose is left, a call is a miss');
        } catch (LlmReplayMiss) {
        }
        (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('the part the run read'));
        $this->assertSame(['rows' => []], (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('a part the run never reached')),
            'the run read nothing more: no entry, and no failure of the page');
        $s = $replay->stats();
        $this->assertSame(1, $s['misses']);
        $this->assertSame(1, $s['beyond_stop']);
        $this->assertSame(['extract' => 1], $s['beyond_stop_by_purpose']);
        $this->assertSame(['rows' => [], 'n' => 0, 'ok' => false, 'why' => ''], LlmReplay::emptyOf(['properties' => ['rows' => ['type' => 'array'], 'n' => ['type' => 'integer'], 'ok' => ['type' => 'boolean'], 'why' => []]]));
        $this->assertNull(LlmReplay::emptyOf(null));
    }

    public function test_a_replay_keeps_its_missed_unused_and_reused_calls_for_diagnosis(): void
    {
        $file = $this->record(function (): void {
            $llm = new TaphraLlm('model-a', null, 'extract');
            $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal Benali dental clinic Casablanca'));
            $llm->extract(self::SCHEMA, $this->msgs('A page the replay never reads'));
        });
        $this->noModel();
        $replay = LlmReplay::fromFiles([$file], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $llm = new TaphraLlm('model-a', null, 'extract');
        $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal Benali dental clinic Casablanca'));
        $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal Benali dental clinic Casablanca'));
        try { $llm->extract(self::SCHEMA, $this->msgs('Dr. Amal Benali dental clinic in Casablanca')); } catch (LlmReplayMiss) {}
        $missed = $replay->missedCalls();
        $this->assertCount(1, $missed);
        $this->assertStringContainsString('dental clinic in Casablanca', $missed[0]['messages'][1]['content']);
        $this->assertStringContainsString('dental clinic Casablanca', $missed[0]['closest']['messages'][1]['content'], 'next to the closest recorded call, to diff');
        $this->assertSame(['extract'], array_column($replay->unusedCalls(), 'purpose'));
        $this->assertStringContainsString('never reads', $replay->unusedCalls()[0]['content']);
        $this->assertCount(1, $replay->reusedCalls());
    }

    public function test_the_content_key_ignores_instructions_and_model_but_not_the_page_the_purpose_or_the_columns(): void
    {
        $base = new LlmCall('extract', 'm', 'extract', $this->msgs('page'), self::SCHEMA);
        $sys = [['role' => 'system', 'content' => 'New instructions.'], ['role' => 'user', 'content' => "PAGE TEXT:\npage"]];
        $this->assertSame($base->contentKey(), (new LlmCall('extract', 'other-model', 'extract', $sys, self::SCHEMA))->contentKey());
        $this->assertNotSame($base->promptKey(), (new LlmCall('extract', 'm', 'extract', $sys, self::SCHEMA))->promptKey());
        $this->assertSame($base->promptKey(), (new LlmCall('extract', 'm', 'extract', $this->msgs('another page'), self::SCHEMA))->promptKey(), 'the prompt key holds no content');
        $this->assertNotSame($base->contentKey(), (new LlmCall('extract', 'm', 'extract', $this->msgs('another page'), self::SCHEMA))->contentKey());
        $this->assertNotSame($base->contentKey(), (new LlmCall('judge', 'm', 'extract', $this->msgs('page'), self::SCHEMA))->contentKey());
        $withColumn = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => [], 'phone' => []]]]]];
        $withMarker = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => [], 'phone' => [], '_other_kind' => []]]]]];
        $this->assertSame('rows,rows.[].name,rows.[].phone', LlmCall::schemaFingerprint($withColumn));
        $this->assertSame(LlmCall::schemaFingerprint($withColumn), LlmCall::schemaFingerprint($withMarker), 'an engine marker is no column');
        $this->assertNotSame((new LlmCall('extract', 'm', 'extract', $this->msgs('page'), $withColumn))->contentKey(),
            (new LlmCall('extract', 'm', 'extract', $this->msgs('page'), self::SCHEMA))->contentKey(), 'a column added is another answer');
        $this->assertSame('', LlmCall::schemaFingerprint(null));
    }

    public function test_no_api_key_or_auth_header_is_stored(): void
    {
        putenv('SJ_TEST_API_KEY=sk-test-0123456789abcdef');
        $file = $this->record(function (): void {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('a page that quotes sk-test-0123456789abcdef by mistake'),
                ['api_key' => 'sk-test-0123456789abcdef', 'headers' => ['x-api-key' => 'other-secret-value-1', 'Authorization' => 'Bearer other-secret-value-2'], 'max_tokens' => 50]);
        });
        $raw = '';
        $h = gzopen($file, 'r');
        while (!gzeof($h)) { $raw .= gzread($h, 65536); }
        gzclose($h);
        $this->assertStringNotContainsString('sk-test-0123456789abcdef', $raw);
        $this->assertStringNotContainsString('other-secret-value', $raw);
        $this->assertStringNotContainsString('api_key', $raw);
        $this->assertStringNotContainsString('Authorization', $raw);
        $this->assertStringContainsString('max_tokens', $raw, 'other parameters are kept');
    }

    public function test_a_run_recording_stops_at_its_size_cap_and_says_so(): void
    {
        $file = $this->record(function (): void {
            $llm = new TaphraLlm('model-a', null, 'extract');
            for ($i = 0; $i < 20; $i++) { $llm->extract(self::SCHEMA, $this->msgs(str_repeat("page $i ", 400) . bin2hex(random_bytes(200)))); }
        }, 'run1', 4096);
        clearstatcache();
        $this->assertLessThan(4096 + 512, filesize($file), 'at most the cap and the closing note');
        $replay = LlmReplay::fromFiles([$file]);
        $this->assertTrue($replay->stats()['truncated']);
        $this->assertGreaterThan(0, $replay->stats()['recorded']);
        $this->assertLessThan(20, $replay->stats()['recorded']);
    }

    public function test_reaching_the_cap_is_said_once_and_leaves_the_recording_incomplete(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'sj_errlog');
        $logged = ini_set('error_log', $log);
        try {
            $rec = null;
            $this->model(static fn() => ['rows' => []]);
            $rec = $this->recorder('run1', 2048);
            ActiveLlmTape::swap($rec);
            $llm = new TaphraLlm('model-a', null, 'extract');
            for ($i = 0; $i < 10; $i++) { $llm->extract(self::SCHEMA, $this->msgs(bin2hex(random_bytes(400)))); }
        } finally {
            ini_set('error_log', (string) $logged);
        }
        $said = array_values(array_filter(file($log, FILE_IGNORE_NEW_LINES) ?: [], static fn(string $l): bool => str_contains($l, 'LLM recording')));
        @unlink($log);
        $this->assertCount(1, $said);
        $this->assertStringContainsString('size cap', $said[0]);
        $this->assertTrue($rec->incomplete());
    }

    public function test_a_corrupt_recording_is_reported_with_the_lines_read_before_it(): void
    {
        $file = $this->record(function (): void {
            $llm = new TaphraLlm('model-a', null, 'extract');
            foreach (['a', 'b', 'c'] as $p) { $llm->extract(self::SCHEMA, $this->msgs("page $p")); }
        });
        $bytes = (string) file_get_contents($file);
        file_put_contents($file, substr($bytes, 0, strlen($bytes) - 25));   // the last member cut short

        $stats = LlmReplay::fromFiles([$file])->stats();
        $this->assertSame(['run1.jsonl.gz' => 2], $stats['corrupt'], 'corrupt after 2 lines');
        $this->assertSame(2, $stats['recorded']);
    }

    public function test_each_writer_of_a_run_file_is_told_apart(): void
    {
        $this->model(static fn() => ['rows' => []]);
        foreach ([1, 2] as $_) {
            $rec = $this->recorder();
            ActiveLlmTape::swap($rec);
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('x'));
        }
        $entries = LlmReplay::read($rec->path());
        $this->assertCount(2, $entries);
        $this->assertSame([1, 1], array_column($entries, 'seq'));
        $this->assertNotSame($entries[0]['writer'], $entries[1]['writer']);
    }

    public function test_credentials_are_redacted_from_what_was_asked_never_from_what_was_answered(): void
    {
        putenv('SJ_TEST_PASSWD=hunter2-hunter2');
        putenv('SJ_TEST_CREDENTIALS=cred-0123456789');
        try {
            $this->model(static fn() => ['rows' => [['name' => 'hunter2-hunter2 is a name on the page']]]);
            $rec = $this->recorder();
            ActiveLlmTape::swap($rec);
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA,
                $this->msgs('see https://bob:s3cret@proxy.test/x and hunter2-hunter2 and cred-0123456789'), ['endpoint' => 'https://u:p4ss@llm.test/v1']);
        } finally {
            putenv('SJ_TEST_PASSWD');
            putenv('SJ_TEST_CREDENTIALS');
        }
        $e = LlmReplay::read($rec->path())[0];
        $asked = json_encode([$e['messages'], $e['params']], JSON_UNESCAPED_SLASHES);
        foreach (['hunter2-hunter2', 'cred-0123456789', 's3cret', 'p4ss'] as $secret) { $this->assertStringNotContainsString($secret, $asked); }
        $this->assertStringContainsString('https://[redacted]@proxy.test/x', $asked);
        $this->assertSame('hunter2-hunter2 is a name on the page', $e['answer']['parsed']['rows'][0]['name'], 'an answer is kept as the model gave it');
    }

    public function test_recordings_past_the_retention_or_the_total_cap_are_deleted_when_a_run_starts(): void
    {
        @mkdir("{$this->dir}/old", 0777, true);
        @mkdir("{$this->dir}/ds1", 0777, true);
        file_put_contents("{$this->dir}/old/r0.jsonl.gz", gzencode('{}'));
        touch("{$this->dir}/old/r0.jsonl.gz", time() - 91 * 86400);
        file_put_contents("{$this->dir}/ds1/r1.jsonl.gz", str_repeat('a', 3000));
        touch("{$this->dir}/ds1/r1.jsonl.gz", time() - 5 * 86400);
        file_put_contents("{$this->dir}/ds1/r2.jsonl.gz", str_repeat('b', 3000));
        touch("{$this->dir}/ds1/r2.jsonl.gz", time() - 4 * 86400);

        LlmRecorder::open($this->dir, 'ds1', 'r3', 1048576, 90, 4000);

        $this->assertFileDoesNotExist("{$this->dir}/old/r0.jsonl.gz", 'past the retention');
        $this->assertDirectoryDoesNotExist("{$this->dir}/old");
        $this->assertFileDoesNotExist("{$this->dir}/ds1/r1.jsonl.gz", 'the oldest goes first past the total cap');
        $this->assertFileExists("{$this->dir}/ds1/r2.jsonl.gz");
    }

    public function test_the_same_recording_and_code_give_the_same_answers_in_the_same_order(): void
    {
        // The same prompt asked twice in a run got two answers: a replay serves them in that order.
        $n = 0;
        $this->model(function () use (&$n) { return ['rows' => [['name' => 'answer ' . (++$n)]]]; });
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        $llm = new TaphraLlm('model-a', null, 'extract');
        $live = [$llm->extract(self::SCHEMA, $this->msgs('same')), $llm->extract(self::SCHEMA, $this->msgs('same')), $llm->extract(self::SCHEMA, $this->msgs('other'))];
        ActiveLlmTape::swap(null);
        $this->assertSame('answer 1', $live[0]['rows'][0]['name']);
        $this->assertSame('answer 2', $live[1]['rows'][0]['name']);

        $this->noModel();
        $outs = [];
        for ($i = 0; $i < 2; $i++) {
            ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
            $llm = new TaphraLlm('model-a', null, 'extract');
            $outs[] = [$llm->extract(self::SCHEMA, $this->msgs('same')), $llm->extract(self::SCHEMA, $this->msgs('same')), $llm->extract(self::SCHEMA, $this->msgs('other'))];
        }
        $this->assertSame($live, $outs[0]);
        $this->assertSame($outs[0], $outs[1]);
    }

    public function test_a_recorded_failure_fails_the_same_way_in_the_replay(): void
    {
        $this->model(static fn() => 'not json at all');
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        try {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('x'));
            $this->fail('invalid JSON must throw');
        } catch (\Throwable $live) {
        }
        ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
        $this->noModel();
        try {
            (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('x'));
            $this->fail('the replayed failure must throw');
        } catch (LlmReplayMiss $e) {
            $this->fail('a recorded failure is not a miss');
        } catch (\Throwable $e) {
            $this->assertSame($live->getMessage(), $e->getMessage());
        }
    }

    public function test_without_a_tape_nothing_is_recorded_and_the_model_answers(): void
    {
        $calls = $this->model(static fn() => ['rows' => []]);
        $this->assertSame(['rows' => []], (new TaphraLlm('model-a', null, 'extract'))->extract(self::SCHEMA, $this->msgs('x')));
        $this->assertCount(1, $calls);
        $this->assertSame([], glob($this->dir . '/*'));
    }

    public function test_the_harvester_config_switch_retention_and_caps(): void
    {
        $d = HarvesterConfig::fromArray([]);
        $this->assertTrue($d->llmRecord());
        $this->assertSame(90, $d->llmRecordRetentionDays());
        $this->assertGreaterThan(0, $d->llmRecordMaxMbPerRun());
        $this->assertGreaterThan(0, $d->llmRecordMaxTotalMb());
        $off = HarvesterConfig::fromArray(['llm' => ['record' => false]]);
        $this->assertFalse($off->llmRecord());
        $this->assertNull(LlmLog::fromConfig($off, $this->dir)->open('ds1', 'run1'), 'recording off: no recorder');
        $this->assertNotNull(LlmLog::fromConfig($d, $this->dir)->open('ds1', 'run1'));
        $file = HarvesterConfig::fromFile(__DIR__ . '/../../app/Config/harvester.yml');
        $this->assertTrue($file->llmRecord());
        $this->assertSame(90, $file->llmRecordRetentionDays());
    }
}
