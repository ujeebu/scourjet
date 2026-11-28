<?php
namespace App\Test\Llm;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{CallTimer, HttpResponse, HttpTransport, ParallelTransport, RetryingTransport};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmRecorder, LlmReplay, SearchCall};
use App\Lib\Harvester\Provider\UjeebuProvider;
use PHPUnit\Framework\TestCase;

/**
 * A run's recording keeps every call's timing (`t`: when it was asked, how long it took, how long it waited for its turn and
 * why, its sends, the size of its answer, its outcome), and a line of its own for each page read the saved pages hold
 * (`read`), so a pass's time can be told apart afterwards (bin/pass-timings.php). Observation only: the replay answers as
 * before, and the time marks count the same calls.
 */
final class CallTimingRecordingTest extends TestCase
{
    private string $dir;
    private \stdClass $c;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Production\TempDir::make('sj_calltimerec_');
        $this->c = new \stdClass();
        $this->c->now = 500.0;
        $c = $this->c;
        CallTimer::useClock(static fn(): float => $c->now);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        CallTimer::useClock(null);
        CallTimer::reset();
        \App\Test\Production\TempDir::remove($this->dir, 'sj_calltimerec_');
    }

    private function recorder(): LlmRecorder
    {
        return LlmRecorder::open($this->dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
    }

    /** @return list<array<string, mixed>> */
    private static function lines(LlmRecorder $rec, string $type): array
    {
        return array_values(array_filter(LlmReplay::read($rec->path()), static fn(array $e): bool => ($e['type'] ?? '') === $type));
    }

    public function test_a_search_its_waits_and_sends_are_kept_with_it(): void
    {
        $rec = $this->recorder();
        $rec->search(new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'tea shops']), function (): HttpResponse {
            CallTimer::waited('pace', 0.8);
            CallTimer::sent();
            $this->c->now += 3.25;
            return new HttpResponse(200, '{"organic_results":[]}', ['Ujb-credits' => '5']);
        });
        $t = self::lines($rec, 'search')[0]['t'];
        $this->assertEquals(3250.0, $t['ms']);
        $this->assertEquals(800.0, $t['wait_ms']);
        $this->assertEquals(['pace' => 800.0], $t['waits']);
        $this->assertSame(1, $t['sends']);
        $this->assertSame(22, $t['bytes']);
        $this->assertSame('200', $t['outcome']);
        $this->assertIsFloat($t['start']);
    }

    public function test_a_saved_page_read_gets_a_line_of_its_own_that_is_no_call_for_the_time_marks(): void
    {
        $rec = $this->recorder();
        $rec->state([]);
        $call = new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://site.test/a', 'js' => 0]);
        $rec->page($call, function (): HttpResponse {
            $this->c->now += 6.0;
            CallTimer::sent();
            return new HttpResponse(200, (string) json_encode(['markdown' => str_repeat('A real page with words. ', 40)]));
        });
        $rec->passed('discovery', true);
        $read = self::lines($rec, 'read');
        $this->assertCount(1, $read);
        $this->assertArrayNotHasKey('key', $read[0], 'no key: a replay never takes it for a call to answer');
        $this->assertSame($call->key(), $read[0]['call']);
        $this->assertSame('/markdown', $read[0]['path']);
        $this->assertSame('https://site.test/a', $read[0]['url']);
        $this->assertEquals(6000.0, $read[0]['t']['ms']);
        $this->assertSame('200', $read[0]['t']['outcome']);
        $this->assertSame([], self::lines($rec, 'page'), 'the saved pages hold it: no page line, as before');
        $this->assertSame(0, self::lines($rec, 'mark')[0]['calls'], 'a saved read is no call for the time marks');

        $replay = LlmReplay::fromFiles([$rec->path()]);
        $this->assertSame(0, $replay->stats()['calls'], 'the replay holds no call for it');
    }

    public function test_a_failed_page_read_keeps_its_timing_on_its_line(): void
    {
        $rec = $this->recorder();
        $call = new SearchCall('ujeebu-prod', 'GET', '/scrape', ['url' => 'https://jobs.test/x', 'js' => 1]);
        try {
            $rec->page($call, function (): HttpResponse {
                $this->c->now += 30.0;
                CallTimer::sent();
                throw new \RuntimeException('HTTP GET failed for https://api.test/scrape: Operation timed out');
            });
            $this->fail('the error reaches its caller');
        } catch (\RuntimeException) {}
        $rec->page($call, function (): HttpResponse {
            $this->c->now += 2.0;
            return new HttpResponse(403, '{"error":"blocked"}');
        });
        $pages = self::lines($rec, 'page');
        $this->assertEquals(30000.0, $pages[0]['t']['ms']);
        $this->assertSame('error:RuntimeException', $pages[0]['t']['outcome']);
        $this->assertEquals(2000.0, $pages[1]['t']['ms']);
        $this->assertSame('403', $pages[1]['t']['outcome']);
    }

    public function test_an_ai_call_keeps_how_long_it_took(): void
    {
        $rec = $this->recorder();
        $call = new LlmCall('extract', 'claude-haiku-4-5', 'json', [['role' => 'user', 'content' => 'PAGE TEXT:\nx']], ['type' => 'object'], [], 'Test');
        $rec->play($call, function (): LlmAnswer {
            $this->c->now += 4.5;
            return new LlmAnswer('{"rows":[]}', ['rows' => []], 900, 120, false);
        });
        $t = self::lines($rec, 'llm')[0]['t'];
        $this->assertEquals(4500.0, $t['ms']);
        $this->assertEquals(0.0, $t['wait_ms']);
        $this->assertArrayNotHasKey('sends', $t, 'the model client sends on its own');
        $this->assertSame(11, $t['bytes']);
        $this->assertSame('ok', $t['outcome']);
    }

    public function test_a_page_read_side_by_side_is_kept_with_the_timing_measured_where_it_was_sent(): void
    {
        $c = $this->c;
        $inner = new class($c) implements HttpTransport, ParallelTransport {
            public function __construct(private readonly \stdClass $c) {}
            public function get(string $url, array $headers = []): HttpResponse { throw new \LogicException('one at a time'); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
            public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
            {
                $sent = [];
                foreach (array_keys($requests) as $i) { while ($gate($i) > 0) { $this->c->now += 0.25; } $sent[$i] = $this->c->now; }
                foreach ($sent as $i => $at) {
                    $this->c->now = max($this->c->now, $at + 5.0);
                    $done($i, new HttpResponse(200, '<html><body>' . str_repeat('A real detail page. ', 30) . '</body></html>', ['Ujb-credits' => '10']));
                }
            }
        };
        $http = new RetryingTransport($inner, static function (float $s): void {}, 3, 0.25, static fn(): float => $c->now);
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        $p = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY-secret-0123456789', 1.0);
        $got = [];
        $this->assertTrue($p->fetchEach([['url' => 'https://site.test/1'], ['url' => 'https://site.test/2']], 4,
            static function (int $i, ?string $body, ?string $error) use (&$got): void { $got[$i] = $body !== null; }));
        ActiveLlmTape::swap(null);
        $this->assertSame([0 => true, 1 => true], $got);
        $reads = self::lines($rec, 'read');
        $this->assertCount(2, $reads);
        $this->assertEquals(5000.0, $reads[0]['t']['ms'], 'asked, sent at once, answered 5 s later');
        $this->assertEquals(5250.0, $reads[1]['t']['ms'], 'asked with the first, sent 0.25 s later (the site spacing), in flight beside it');
        $this->assertEquals(250.0, $reads[1]['t']['wait_ms']);
        $this->assertEquals(['target' => 250.0], $reads[1]['t']['waits']);
    }
}
