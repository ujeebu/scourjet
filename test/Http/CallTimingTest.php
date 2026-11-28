<?php
namespace App\Test\Http;

use App\Lib\Harvester\Http\{ArrayHttpTransport, CallTimer, HttpResponse, HttpTransport, ParallelTransport, RetryingTransport, SharedPacer};
use PHPUnit\Framework\TestCase;

/**
 * Every provider call's timing, observation only (no switch): how long it waited for its turn and why (the account's
 * pacing, the site's spacing, an in-flight slot, a back-off, a cooldown) and how many sends it took. The run's recording
 * keeps it with the call (LlmRecorder); a request sent side by side is timed where it is sent (RetryingTransport::getEach).
 */
final class CallTimingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Production\TempDir::make('sj_calltiming_');
    }

    protected function tearDown(): void
    {
        CallTimer::useClock(null);
        CallTimer::reset();
        \App\Test\Production\TempDir::remove($this->dir, 'sj_calltiming_');
    }

    public function test_a_call_collects_the_waits_and_sends_made_inside_it_and_nested_calls_count_in_both(): void
    {
        $outer = CallTimer::open();
        CallTimer::waited('pace', 0.5);
        CallTimer::sent();
        $inner = CallTimer::open();
        CallTimer::waited('retry', 2.0);
        CallTimer::waited('pace', 0.25);
        CallTimer::sent();
        CallTimer::waited('slot', 0.0);
        $in = CallTimer::close($inner);
        $out = CallTimer::close($outer);

        $this->assertSame(['retry' => 2.0, 'pace' => 0.25], $in['waits']);
        $this->assertSame(1, $in['sends']);
        $this->assertSame(['pace' => 0.75, 'retry' => 2.0], $out['waits'], 'an outer call waited what its inner call waited');
        $this->assertSame(2, $out['sends']);
        CallTimer::waited('pace', 1.0);   // no call open: nothing to count it in, nothing kept
        $this->assertSame([], CallTimer::close(CallTimer::open())['waits']);
    }

    public function test_closing_an_outer_call_closes_what_was_left_open_inside_it(): void
    {
        $outer = CallTimer::open();
        CallTimer::open();   // an inner call that threw before closing
        CallTimer::waited('pace', 1.0);
        $this->assertSame(['pace' => 1.0], CallTimer::close($outer)['waits']);
        $this->assertSame(0, CallTimer::depth());
    }

    public function test_the_monotonic_clock_can_be_set_for_tests(): void
    {
        $t = 100.0;
        CallTimer::useClock(static function () use (&$t): float { return $t; });
        $this->assertSame(100.0, CallTimer::mono());
        $t = 101.5;
        $this->assertSame(101.5, CallTimer::mono());
        CallTimer::useClock(null);
        $a = CallTimer::mono();
        $this->assertGreaterThanOrEqual($a, CallTimer::mono());
    }

    public function test_a_retried_request_reports_its_pacing_back_off_and_sends(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float { return $now; };
        $sleep = static function (float $s) use (&$now): void { $now += $s; };
        $pacer = new SharedPacer($this->dir, 1.0, $sleep, $clock);
        $http = (new ArrayHttpTransport())
            ->on('/scrape', new HttpResponse(429, '{"message":"API rate limit exceeded"}'))
            ->on('/scrape', new HttpResponse(200, 'ok'))
            ->on('/scrape', new HttpResponse(200, 'ok'));
        $t = new RetryingTransport($http, $sleep, 3, 0.0, $clock, $pacer);
        $f = CallTimer::open();
        $this->assertSame(200, $t->get('https://api.test/scrape?url=https%3A%2F%2Fsite.test%2Fa')->status);
        $timing = CallTimer::close($f);
        // First send at once; the 429 backs off 1 s; the second send's turn came 1 s after the first: already passed.
        $this->assertSame(2, $timing['sends']);
        $this->assertEqualsWithDelta(1.0, $timing['waits']['retry'] ?? 0.0, 1e-9);
        $this->assertArrayNotHasKey('pace', $timing['waits'], 'the back-off covered the account spacing');

        $f = CallTimer::open();
        $t->get('https://api.test/scrape?url=https%3A%2F%2Fother.test%2Fb');
        $this->assertEqualsWithDelta(1.0, CallTimer::close($f)['waits']['pace'] ?? 0.0, 1e-9, 'the next request waits its turn of the account');
    }

    public function test_the_shared_pacer_says_how_long_a_turn_and_a_slot_were_waited(): void
    {
        $now = 50.0;
        $clock = static function () use (&$now): float { return $now; };
        $sleep = static function (float $s) use (&$now): void { $now += $s; };
        $p = new SharedPacer($this->dir, 2.0, $sleep, $clock, ['pages' => 1], 0.2);
        $this->assertSame(0.0, $p->wait('api.test'));
        $this->assertEqualsWithDelta(2.0, $p->wait('api.test'), 1e-9);
        $held = $p->enter('api.test', 'pages');
        $other = new SharedPacer($this->dir, 2.0, $sleep, $clock, ['pages' => 1], 0.2);
        $waited = 0.0;
        $this->assertNull($other->enter('api.test', 'pages', $waited), 'no slot freed within its longest wait');
        $this->assertGreaterThanOrEqual(0.2, $waited);
        $p->leave($held);
    }

    public function test_a_request_sent_side_by_side_is_timed_where_it_is_sent_and_its_timing_given_to_its_answer(): void
    {
        $c = new \stdClass();
        $c->now = 10.0;
        $clock = static fn(): float => $c->now;
        CallTimer::useClock($clock);
        // Two requests to one target, 0.5 s apart by the target's spacing; each takes 3 s in flight.
        $inner = new class($c) implements HttpTransport, ParallelTransport {
            public function __construct(private readonly \stdClass $c) {}
            public function get(string $url, array $headers = []): HttpResponse { return new HttpResponse(200, 'x'); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
            public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
            {
                $sent = [];
                foreach (array_keys($requests) as $i) {
                    while (($w = $gate($i)) > 0) { $this->c->now += $w; }
                    $sent[$i] = $this->c->now;
                }
                foreach ($sent as $i => $at) {
                    $this->c->now = max($this->c->now, $at + 3.0);
                    $done($i, new HttpResponse(200, str_repeat('b', 10 + $i)));
                }
            }
        };
        $t = new RetryingTransport($inner, static function (float $s): void {}, 3, 0.5, $clock);
        $seen = [];
        $t->getEach([['url' => 'https://api.test/scrape?url=https%3A%2F%2Fsite.test%2Fa', 'headers' => []], ['url' => 'https://api.test/scrape?url=https%3A%2F%2Fsite.test%2Fb', 'headers' => []]], 4,
            static fn(int $i): float => 0.0,
            static function (int $i, $outcome) use (&$seen): void { $seen[$i] = CallTimer::takeMeasured(); });
        $this->assertNull(CallTimer::takeMeasured(), 'a timing not taken by its answer is not left for the next call');
        $this->assertEqualsWithDelta(3.0, $seen[0]['ms'] / 1000, 1e-6, 'asked at 10.0, sent at once, answered at 13.0');
        $this->assertSame(0.0, $seen[0]['wait_ms']);
        $this->assertEqualsWithDelta(3.5, $seen[1]['ms'] / 1000, 1e-6, 'asked at 10.0, sent at 10.5, answered at 13.5');
        $this->assertEqualsWithDelta(500.0, $seen[1]['wait_ms'], 1e-6);
        $this->assertSame(['target' => 500.0], $seen[1]['waits']);
        $this->assertSame(1, $seen[1]['sends']);
        $this->assertSame(11, $seen[1]['bytes']);
        $this->assertSame('200', $seen[1]['outcome']);
    }
}
