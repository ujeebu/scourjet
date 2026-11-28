<?php
namespace App\Test\Http;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse, HttpTransport, ParallelTransport, RetryingTransport, SharedPacer};
use App\Lib\Harvester\Money\{ActiveSpendGuard, CreditRate, SpendGuard};
use App\Lib\Harvester\Provider\UjeebuProvider;
use PHPUnit\Framework\TestCase;

/**
 * Requests sent side by side (the parked change parallel_reads) keep every rule of one at a time:
 * the account's pacing and the host's in-flight slots across workers, pauses and rate-limit
 * cooldowns, the spend guard's reservation before a request goes out and its settling with what
 * was billed, the meter, the network guard. Nothing is retried side by side: what failed is its
 * caller's to read again one at a time.
 */
final class ParallelReadsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Production\TempDir::make('sj_parallel_');
    }

    protected function tearDown(): void
    {
        ActiveSpendGuard::set(null);
        \App\Test\Production\TempDir::remove($this->dir, 'sj_parallel_');
    }

    /**
     * A transport that sends side by side in a scripted way: it launches while the gate says go and
     * fewer than $max are out, then completes the oldest one; it counts the most in flight at once.
     * Each request is answered by $answer(url).
     */
    private function fakeParallel(callable $answer): object
    {
        return new class($answer) implements HttpTransport, ParallelTransport {
            public int $most = 0;
            /** @var list<string> */
            public array $sent = [];
            /** @var callable(string): (HttpResponse|\Throwable) */
            private $answer;
            public function __construct(callable $answer) { $this->answer = $answer; }
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->sent[] = $url;
                $a = ($this->answer)($url);
                if ($a instanceof \Throwable) { throw $a; }
                return $a;
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
            public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
            {
                $next = 0;
                $out = [];
                $spins = 0;
                while ($next < count($requests) || $out !== []) {
                    while (!($stop !== null && $stop()) && $next < count($requests) && count($out) < $max) {
                        $w = $gate($next);
                        if ($w < 0) { $next++; continue; }
                        if ($w > 0) { break; }
                        $this->sent[] = $requests[$next]['url'];
                        $out[] = $next++;
                        $this->most = max($this->most, count($out));
                    }
                    if ($out === []) {
                        if (($stop !== null && $stop()) || $next >= count($requests) || ++$spins > 1000) { break; }
                        continue;
                    }
                    $i = array_shift($out);
                    $done($i, ($this->answer)($requests[$i]['url']));
                }
            }
        };
    }

    /** @return list<array{url: string, headers: array<string,string>}> */
    private static function requests(int $n, string $target = 'site.test'): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = ['url' => 'https://api.test/scrape?url=' . rawurlencode("https://$target/p$i"), 'headers' => []];
        }
        return $out;
    }

    private function retrying(HttpTransport $inner, ?SharedPacer $pacer = null): RetryingTransport
    {
        return new RetryingTransport($inner, static function (float $s): void {}, 3, 0.0, null, $pacer, 60.0);
    }

    public function test_a_pacer_gives_a_turn_without_waiting_and_a_slot_without_waiting(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float { return $now; };
        $a = new SharedPacer($this->dir, 1.0, null, $clock, ['pages' => 2]);
        $b = new SharedPacer($this->dir, 1.0, null, $clock, ['pages' => 2]);
        $this->assertSame(0.0, $a->tryWait('api.test'), 'its turn, taken');
        $this->assertEqualsWithDelta(1.0, $b->tryWait('api.test'), 1e-6, 'another worker waits the interval: nothing taken');
        $now += 1.0;
        $this->assertSame(0.0, $b->tryWait('api.test'));

        $one = $a->tryEnter('api.test', 'pages');
        $two = $b->tryEnter('api.test', 'pages');
        $this->assertIsResource($one);
        $this->assertIsResource($two);
        $this->assertFalse($a->tryEnter('api.test', 'pages'), 'both slots taken, across workers');
        $this->assertNull($a->tryEnter('api.test', 'search'), 'no cap for the kind: go without one');
        $a->leave($one);
        $this->assertIsResource($three = $b->tryEnter('api.test', 'pages'));
        $b->leave($two);
        $b->leave($three);
    }

    public function test_never_more_in_flight_than_asked_nor_than_the_hosts_free_slots(): void
    {
        $ok = static fn(string $u): HttpResponse => new HttpResponse(200, 'page');
        $inner = $this->fakeParallel($ok);
        $answers = [];
        $this->retrying($inner)->getEach(self::requests(9), 4, static fn(int $i): float => 0.0,
            function (int $i, $r) use (&$answers): void { $answers[$i] = $r->status; });
        $this->assertSame(4, $inner->most);
        $this->assertCount(9, $answers);

        // Another worker holds one of the host's two page slots: this one never has more than one out.
        $pacer = new SharedPacer($this->dir, 0.0, null, null, ['pages' => 2]);
        $other = (new SharedPacer($this->dir, 0.0, null, null, ['pages' => 2]))->tryEnter('api.test', 'pages');
        $inner = $this->fakeParallel($ok);
        $this->retrying($inner, $pacer)->getEach(self::requests(5), 4, static fn(int $i): float => 0.0, static function (int $i, $r): void {});
        $this->assertSame(1, $inner->most, 'the slots are counted across workers');
        $this->assertCount(5, $inner->sent);
        $pacer->leave($other);
        $this->assertIsResource($free = $pacer->tryEnter('api.test', 'pages'), 'every slot it took was given back');
        $pacer->leave($free);
    }

    public function test_a_rate_limit_cools_the_host_down_and_what_is_left_is_not_sent(): void
    {
        $n = 0;
        $inner = $this->fakeParallel(static function (string $u) use (&$n): HttpResponse {
            return ++$n === 2 ? new HttpResponse(429, '{"message":"API rate limit exceeded"}') : new HttpResponse(200, 'page');
        });
        $t = $this->retrying($inner);
        $answered = [];
        $t->getEach(self::requests(6), 1, static fn(int $i): float => 0.0, function (int $i, $r) use (&$answered): void { $answered[$i] = $r->status; });
        $this->assertSame([0 => 200, 1 => 429], $answered, 'nothing more is sent to a host cooling down: its reads go one at a time');
        $this->assertCount(2, $inner->sent);
        $this->assertNotSame([], $t->drainNotices(), 'said in the Log');
    }

    public function test_a_paused_target_is_not_sent_and_gets_no_answer(): void
    {
        $inner = $this->fakeParallel(static fn(string $u): HttpResponse => str_contains($u, 'slow.test')
            ? new HttpResponse(400, '{"error_code":429}') : new HttpResponse(200, 'page'));
        $t = $this->retrying($inner);
        $t->getEach(self::requests(1, 'slow.test'), 2, static fn(int $i): float => 0.0, static function (int $i, $r): void {});
        $this->assertTrue($t->isPaused('api.test', 'slow.test'), 'the target rate-limited the provider: paused as one at a time pauses it');

        $answered = [];
        $t->getEach([...self::requests(2, 'slow.test'), ...self::requests(1, 'fine.test')], 2, static fn(int $i): float => 0.0,
            function (int $i, $r) use (&$answered): void { $answered[$i] = $r->status; });
        $this->assertSame([2 => 200], $answered);
    }

    public function test_stop_sends_nothing_more_and_answers_what_is_out(): void
    {
        $inner = $this->fakeParallel(static fn(string $u): HttpResponse => new HttpResponse(200, 'page'));
        $answered = 0;
        $this->retrying($inner)->getEach(self::requests(10), 2, static fn(int $i): float => 0.0,
            function (int $i, $r) use (&$answered): void { $answered++; }, function () use (&$answered): bool { return $answered >= 3; });
        $this->assertLessThanOrEqual(4, count($inner->sent), 'the halt, deadline or credit cap stops the sending');
        $this->assertSame(count($inner->sent), $answered, 'every request sent is answered');
    }

    public function test_a_transport_that_cannot_send_side_by_side_reads_one_at_a_time(): void
    {
        $inner = (new ArrayHttpTransport())->on(null, new HttpResponse(200, 'a'))->on(null, new HttpResponse(200, 'b'));
        $t = $this->retrying($inner);
        $this->assertFalse($t->parallel());
        $got = [];
        $t->getEach(self::requests(2), 4, static fn(int $i): float => 0.0, function (int $i, $r) use (&$got): void { $got[$i] = $r->body; });
        $this->assertSame(['a', 'b'], $got);
    }

    /** A provider over $inner, under a spend guard granting $credits. @return array{0: UjeebuProvider, 1: SpendGuard, 2: CostMeter} */
    private function guarded(HttpTransport $inner, int $credits): array
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant($credits, new CreditRate(0.001, 0.5));
        ActiveSpendGuard::set($g, 'pass:1');
        $meter = new CostMeter();
        return [new UjeebuProvider($this->retrying($inner), $meter, 'ujeebu-test', 'https://api.test', 'ApiKey', 'k'), $g, $meter];
    }

    public function test_each_page_read_side_by_side_is_reserved_before_it_goes_and_settled_with_what_was_billed(): void
    {
        $inner = $this->fakeParallel(static fn(string $u): HttpResponse => str_contains($u, 'p2')
            ? new HttpResponse(500, 'error', ['Ujb-credits' => '0']) : new HttpResponse(200, '<html>page ' . $u . '</html>', ['Ujb-credits' => '5']));
        [$p, $g, $meter] = $this->guarded($inner, 1000);
        $bodies = [];
        $sent = $p->fetchEach([['url' => 'https://site.test/p0', 'opts' => []], ['url' => 'https://site.test/p1', 'opts' => []], ['url' => 'https://site.test/p2', 'opts' => []]],
            4, function (int $i, ?string $body) use (&$bodies): void { $bodies[$i] = $body; });

        $this->assertTrue($sent);
        $this->assertNotNull($bodies[0]);
        $this->assertNotNull($bodies[1]);
        $this->assertNull($bodies[2], 'a failed read is its caller\'s to read again');
        $this->assertSame(10, $g->spentIn('pass:1'), 'what was billed');
        $this->assertSame(0, $g->reserved(), 'no reservation left open');
        $this->assertSame(10, $meter->total());
        $this->assertStringContainsString('js=1', $inner->sent[0], 'the request fetch() would send');
    }

    public function test_a_page_read_whose_worst_does_not_fit_is_never_sent(): void
    {
        $inner = $this->fakeParallel(static fn(string $u): HttpResponse => new HttpResponse(200, 'page', ['Ujb-credits' => '5']));
        [$p, $g] = $this->guarded($inner, 3);
        $bodies = [];
        $p->fetchEach([['url' => 'https://site.test/p0', 'opts' => []], ['url' => 'https://site.test/p1', 'opts' => []]], 4,
            function (int $i, ?string $body) use (&$bodies): void { $bodies[$i] = $body; });
        $this->assertSame([], $inner->sent);
        $this->assertSame([], $bodies, 'never sent: no answer');
        $this->assertSame(0, $g->spent());
    }

    public function test_a_read_that_errs_counts_its_reservation_in_full(): void
    {
        $inner = $this->fakeParallel(static fn(string $u): \Throwable => new \RuntimeException('HTTP GET failed: timed out'));
        [$p, $g] = $this->guarded($inner, 1000);
        $bodies = [];
        $p->fetchEach([['url' => 'https://site.test/p0', 'opts' => []]], 4, function (int $i, ?string $body) use (&$bodies): void { $bodies[$i] = $body; });
        $this->assertSame([0 => null], $bodies);
        $this->assertSame(0, $g->reserved());
        $this->assertGreaterThan(0, $g->spent(), 'its outcome is unknown: it may have been billed');
    }

    public function test_a_provider_over_a_transport_that_cannot_send_side_by_side_sends_nothing(): void
    {
        $inner = new ArrayHttpTransport();
        $p = new UjeebuProvider($this->retrying($inner), new CostMeter(), 'ujeebu-test', 'https://api.test', 'ApiKey', 'k');
        $this->assertFalse($p->fetchEach([['url' => 'https://site.test/p0', 'opts' => []]], 4, static function (int $i, ?string $b): void {}));
        $this->assertSame([], $inner->requested);
    }
}
