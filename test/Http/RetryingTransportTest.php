<?php
namespace App\Test\Http;

use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Http\RetryingTransport;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Provider\ProviderResolver;
use PHPUnit\Framework\TestCase;

class RetryingTransportTest extends TestCase
{
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');   // expected warnings (pauses, fallbacks) stay out of the output
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->loggedTo);
    }

    /** @var list<float> */
    private array $slept = [];
    private float $now = 1000.0;

    private function transport(ArrayHttpTransport $inner, float $minInterval = 0.0): RetryingTransport
    {
        $this->slept = [];
        return new RetryingTransport(
            $inner,
            function (float $s): void { $this->slept[] = $s; $this->now += $s; },
            3,
            $minInterval,
            fn(): float => $this->now,
        );
    }

    public function test_429_retries_then_cools_down(): void
    {
        $inner = new ArrayHttpTransport();
        for ($i = 0; $i < 4; $i++) {
            $inner->on('/scrape', new HttpResponse(429, '{"error":"API rate limit exceeded"}'));
        }
        $t = $this->transport($inner);

        $resp = $t->get('https://api.test/scrape?url=' . urlencode('https://site.test/list?page=2'));
        $this->assertSame(429, $resp->status);
        $this->assertCount(4, $inner->requested, 'one try plus 3 retries');
        $this->assertSame([1.0, 2.0, 4.0], $this->slept, 'exponential back-off 1s, 2s, 4s');
        // The API's own 429 is the account limit: a cooldown, not a pause for the pass.
        $this->assertFalse($t->isPaused('api.test'));
        $this->assertSame([], $t->pausedHosts());

        // The next request waits out the cooldown (60s, announced), then goes out normally.
        $inner->on('/scrape', new HttpResponse(200, 'fine'));
        $again = $t->get('https://api.test/scrape?url=' . urlencode('https://other.test/'));
        $this->assertSame(200, $again->status);
        $this->assertSame([1.0, 2.0, 4.0, 60.0], $this->slept, 'cooldown wait, no further back-off');
        $this->assertSame(['api.test rate limit: waiting 60s'], $t->drainNotices());
        $this->assertSame([], $t->drainNotices());

        // Another provider (another host) is still reachable, for the same target site.
        $inner->on('fallback.test', new HttpResponse(200, 'ok'));
        $this->assertSame('ok', $t->get('https://fallback.test/?url=' . urlencode('https://site.test/list?page=2'))->body);
        $this->assertFalse($t->isPaused('fallback.test', 'site.test'));
    }

    /** An optional call (e.g. a free resolve) that hits a 429 is "busy": no retry, and the host is never paused. */
    public function test_optional_call_429_never_pauses_the_host(): void
    {
        $inner = (new ArrayHttpTransport())
            ->on('/serp/resolve', new HttpResponse(429, '{"error":"API rate limit exceeded"}'))
            ->on('/serp?', new HttpResponse(200, '{}'));
        $t = $this->transport($inner);

        $resp = $t->withoutPausing()->post('https://api.test/serp/resolve', [], '{}');

        $this->assertSame(429, $resp->status);
        $this->assertCount(1, $inner->requested, 'no retry');
        $this->assertSame([], $this->slept, 'no back-off');
        $this->assertSame([], $t->pausedHosts(), 'the host is not paused');
        $this->assertSame(200, $t->get('https://api.test/serp?search=q')->status, 'later calls still go through');
    }

    public function test_account_429_falls_back_to_the_next_provider_and_fails_fast_after(): void
    {
        $inner = new ArrayHttpTransport();
        for ($i = 0; $i < 4; $i++) {
            $inner->on('api.ujeebu.com/scrape', new HttpResponse(429, '{"error":"API rate limit exceeded"}'));
        }
        $inner->on('api.scraperapi.com', new HttpResponse(200, '<html>A</html>'))
              ->on('api.ujeebu.com/scrape', new HttpResponse(200, '<html>B</html>'));
        $t = $this->transport($inner);
        $catalog = ProviderCatalog::fromArray([
            'instances' => [
                'ujeebu-prod' => ['type' => 'ujeebu', 'base_uri' => 'https://api.ujeebu.com', 'key_env' => 'UJEEBU_PROD_KEY', 'usd_per_1000_credits' => 1.0],
                'scraperapi' => ['type' => 'scraperapi', 'key_env' => 'SCRAPERAPI_KEY', 'usd_per_1000_calls' => 3.0],
            ],
            'endpoints' => ['scrape' => ['ujeebu-prod', 'scraperapi']],
        ]);
        $scrape = (new ProviderResolver($catalog, $t, new CostMeter(), ['UJEEBU_PROD_KEY' => 'P', 'SCRAPERAPI_KEY' => 'S']))->resolve([])->scrape;

        $this->assertSame('<html>A</html>', $scrape->fetch('https://site-a.test/list'));
        $this->assertCount(5, $inner->requested, '4 prod tries, then the fallback');
        $this->assertStringContainsString('api.scraperapi.com', $inner->requested[4]);
        $this->assertStringContainsString(urlencode('https://site-a.test/list'), $inner->requested[4]);

        // Site B: prod is cooling down (account limit): it waits the cooldown once, then asks prod again.
        $this->assertSame('<html>B</html>', $scrape->fetch('https://site-b.test/'));
        $this->assertCount(6, $inner->requested);
        $this->assertStringContainsString('api.ujeebu.com', $inner->requested[5]);
        $this->assertSame([1.0, 2.0, 4.0, 60.0], $this->slept);
    }

    public function test_target_site_rate_limit_pauses_that_site_for_that_provider_only(): void
    {
        $inner = (new ArrayHttpTransport())
            ->on('api.ujeebu.com', new HttpResponse(400, '{"error":"target returned 429","error_code":429}'))
            ->on('api.ujeebu.com', new HttpResponse(200, 'B via prod'))
            ->on('api.scraperapi.com', new HttpResponse(200, 'A via scraperapi'));
        $t = $this->transport($inner);
        $a = urlencode('https://site-a.test/list');

        $this->assertSame(400, $t->get("https://api.ujeebu.com/scrape?url={$a}")->status);
        $this->assertCount(1, $inner->requested, 'no retry on a target-site limit');
        $this->assertTrue($t->isPaused('api.ujeebu.com', 'site-a.test'));
        $this->assertFalse($t->isPaused('api.ujeebu.com'), 'the provider itself is not paused');

        $this->assertSame(429, $t->get("https://api.ujeebu.com/markdown?url={$a}")->status, 'site A via prod fails fast');
        $this->assertCount(1, $inner->requested);
        $this->assertSame('B via prod', $t->get('https://api.ujeebu.com/scrape?url=' . urlencode('https://site-b.test/'))->body);
        $this->assertSame('A via scraperapi', $t->get("https://api.scraperapi.com/?url={$a}")->body);
        $this->assertSame([], $this->slept);
    }

    public function test_other_400s_do_not_pause(): void
    {
        $inner = (new ArrayHttpTransport())
            ->on(null, new HttpResponse(400, '{"error":"forbidden","error_code":403}'))
            ->on(null, new HttpResponse(200, 'ok'));
        $t = $this->transport($inner);
        $u = 'https://api.ujeebu.com/scrape?url=' . urlencode('https://site-a.test/');
        $this->assertSame(400, $t->get($u)->status);
        $this->assertSame('ok', $t->get($u)->body);
        $this->assertSame([], $t->pausedHosts());
    }

    public function test_retry_after_header_is_respected(): void
    {
        $inner = (new ArrayHttpTransport())
            ->on('/serp', new HttpResponse(429, 'busy', ['Retry-After' => '7']))
            ->on('/serp', new HttpResponse(200, '{"organic_results":[]}'));
        $t = $this->transport($inner);

        $resp = $t->post('https://api.test/serp/resolve', [], '{}');
        $this->assertSame(200, $resp->status);
        $this->assertSame([7.0], $this->slept);
        $this->assertSame([], $t->pausedHosts());
    }

    public function test_retry_after_beyond_the_cap_cools_down_for_at_most_300s(): void
    {
        $inner = (new ArrayHttpTransport())->on('/serp', new HttpResponse(429, 'budget', ['Retry-After' => '3600']))
            ->on('/serp', new HttpResponse(200, 'ok'))
            ->on('/serp', new HttpResponse(429, 'busy', ['Retry-After' => '30']))
            ->on('/serp', new HttpResponse(200, 'ok'));
        $t = $this->transport($inner);

        $this->assertSame(429, $t->get('https://api.test/serp?search=q')->status);
        $this->assertSame([], $this->slept, 'no retry past the cap');
        $this->assertFalse($t->isPaused('api.test'));
        $this->assertSame(200, $t->get('https://api.test/serp?search=q')->status);
        $this->assertSame([300.0], $this->slept);
        $this->assertSame(['api.test rate limit: waiting 300s'], $t->drainNotices());

        // A Retry-After within the 60s cap is simply waited out and retried
        $this->slept = [];
        $this->assertSame(200, $t->get('https://api.test/serp?search=q')->status);   // 429 Retry-After 30 -> waits 30 and retries
        $this->assertSame([30.0], $this->slept);
    }

    public function test_optional_calls_do_not_wait_out_a_cooldown(): void
    {
        $inner = (new ArrayHttpTransport())->on('/serp?', new HttpResponse(429, 'x', ['Retry-After' => '3600']));
        $t = $this->transport($inner);
        $t->get('https://api.test/serp?search=q');
        $r = $t->withoutPausing()->post('https://api.test/serp/resolve', [], '{}');
        $this->assertSame(429, $r->status);
        $this->assertSame([], $this->slept);
        $this->assertCount(1, $inner->requested);
    }

    public function test_a_timeout_is_retried_once(): void
    {
        $inner = new class implements \App\Lib\Harvester\Http\HttpTransport {
            public int $calls = 0;
            public function get(string $url, array $headers = []): HttpResponse
            {
                if (++$this->calls === 1) { throw new \RuntimeException("HTTP GET failed for $url: Operation timed out after 120002 milliseconds"); }
                return new HttpResponse(200, 'ok');
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
        };
        $t = new RetryingTransport($inner, function (float $s): void { $this->slept[] = $s; }, 3, 0.0, fn(): float => $this->now);
        $this->slept = [];
        $this->assertSame('ok', $t->get('https://api.test/serp?search=q')->body);
        $this->assertSame(2, $inner->calls);
    }

    public function test_a_second_timeout_and_other_errors_are_thrown(): void
    {
        $mk = static fn(string $msg) => new class($msg) implements \App\Lib\Harvester\Http\HttpTransport {
            public int $calls = 0;
            public function __construct(private string $msg) {}
            public function get(string $url, array $headers = []): HttpResponse { $this->calls++; throw new \RuntimeException($this->msg); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
        };
        $timeout = $mk('Operation timed out after 120002 milliseconds');
        $t = new RetryingTransport($timeout, fn(float $s) => null, 3, 0.0, fn(): float => $this->now);
        try { $t->get('https://api.test/serp'); $this->fail('expected'); } catch (\RuntimeException $e) { $this->assertSame(2, $timeout->calls); }
        $refused = $mk('Connection refused');
        $t = new RetryingTransport($refused, fn(float $s) => null, 3, 0.0, fn(): float => $this->now);
        try { $t->get('https://api.test/serp'); $this->fail('expected'); } catch (\RuntimeException $e) { $this->assertSame(1, $refused->calls); }
    }

    public function test_a_search_waits_for_a_free_in_flight_slot_and_gives_it_back(): void
    {
        $dir = sys_get_temp_dir() . '/sj_slots_' . bin2hex(random_bytes(3));
        $waits = 0;
        $sleep = function (float $s) use (&$waits): void { $waits++; };
        $other = new \App\Lib\Harvester\Http\SharedPacer($dir, 0.0, $sleep, null, ['search' => 1]);   // another worker
        $pacer = new \App\Lib\Harvester\Http\SharedPacer($dir, 0.0, $sleep, null, ['search' => 1, 'pages' => 1], 0.1);
        $t = new RetryingTransport((new ArrayHttpTransport())->on(null, new HttpResponse(200, 'ok'))->on(null, new HttpResponse(200, 'ok'))->on(null, new HttpResponse(200, 'ok')), $sleep, 3, 0.0, null, $pacer);

        $held = $other->enter('api.test', 'search');
        $t->get('https://api.test/serp?search=1');
        $this->assertGreaterThan(0, $waits, 'the search waited for the other worker\'s slot');
        $waits = 0;
        $t->get('https://api.test/markdown?url=x');
        $this->assertSame(0, $waits, 'a page read has its own slots');
        $other->leave($held);

        $t->get('https://api.test/serp?search=2');
        $this->assertNotNull($again = $other->enter('api.test', 'search'), 'the slot was given back after the call');
        $other->leave($again);
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function test_shared_pacer_spaces_requests_to_a_host_across_instances(): void
    {
        $dir = sys_get_temp_dir() . '/sj_pace_' . bin2hex(random_bytes(3));
        $slept = [];
        $sleep = function (float $s) use (&$slept): void { $slept[] = $s; $this->now += $s; };
        $clock = fn(): float => $this->now;
        $mk = fn() => new RetryingTransport(
            (new ArrayHttpTransport())->on(null, new HttpResponse(200, 'a'))->on(null, new HttpResponse(200, 'b')),
            $sleep, 3, 0.0, $clock, new \App\Lib\Harvester\Http\SharedPacer($dir, 1.0, $sleep, $clock),
        );
        $a = $mk();
        $b = $mk();   // another process's transport
        $a->get('https://api.test/serp?search=1');
        $this->assertSame([], $slept, 'first request goes at once');
        $this->now += 0.4;
        $b->get('https://api.test/serp?search=2');
        $this->assertEqualsWithDelta([0.6], $slept, 0.0001, 'the other worker waits out the 1s interval');
        $slept = [];
        $this->now += 5;
        $a->get('https://api.test/serp?search=3');
        $this->assertSame([], $slept, 'no wait once the interval has passed');
        foreach (glob($dir . '/*') ?: [] as $f) { unlink($f); }
        @rmdir($dir);
    }

    public function test_cooldown_is_shared_through_the_pacer(): void
    {
        $dir = sys_get_temp_dir() . '/sj_pace_' . bin2hex(random_bytes(3));
        $slept = [];
        $sleep = function (float $s) use (&$slept): void { $slept[] = $s; $this->now += $s; };
        $clock = fn(): float => $this->now;
        $a = new RetryingTransport((new ArrayHttpTransport())->on(null, new HttpResponse(429, 'x', ['Retry-After' => '3600'])), $sleep, 3, 0.0, $clock, new \App\Lib\Harvester\Http\SharedPacer($dir, 1.0, $sleep, $clock));
        $b = new RetryingTransport((new ArrayHttpTransport())->on(null, new HttpResponse(200, 'ok')), $sleep, 3, 0.0, $clock, new \App\Lib\Harvester\Http\SharedPacer($dir, 1.0, $sleep, $clock));
        $a->get('https://api.test/serp?search=1');
        $b->get('https://api.test/serp?search=2');
        $this->assertSame([300.0], $slept, 'the second worker also waits out the account cooldown');
        foreach (glob($dir . '/*') ?: [] as $f) { unlink($f); }
        @rmdir($dir);
    }

    public function test_one_request_per_host_at_a_time(): void
    {
        $inner = (new ArrayHttpTransport())
            ->on(null, new HttpResponse(200, 'a'))
            ->on(null, new HttpResponse(200, 'b'))
            ->on(null, new HttpResponse(200, 'c'));
        $t = $this->transport($inner, 0.25);

        $t->get('https://api.test/scrape?url=' . urlencode('https://site.test/1'));
        $t->get('https://api.test/scrape?url=' . urlencode('https://other.test/1'));   // different host: no wait
        $this->assertSame([], $this->slept);
        $t->get('https://api.test/scrape?url=' . urlencode('https://site.test/2'));    // same host, back to back
        $this->assertCount(1, $this->slept);
        $this->assertEqualsWithDelta(0.25, $this->slept[0], 0.0001);
    }

    public function test_non_429_errors_pass_through_without_retry(): void
    {
        $inner = (new ArrayHttpTransport())->on(null, new HttpResponse(500, 'boom'));
        $t = $this->transport($inner);
        $this->assertSame(500, $t->get('https://api.test/markdown?url=x')->status);
        $this->assertCount(1, $inner->requested);
        $this->assertSame([], $this->slept);
    }

    public function test_the_ujeebu_cooldown_notice_names_ujeebu(): void
    {
        $inner = (new ArrayHttpTransport())->on(null, new HttpResponse(429, 'x', ['Retry-After' => '3600']))->on(null, new HttpResponse(200, 'ok'));
        $t = $this->transport($inner);
        $t->get('https://api.ujeebu.com/serp?search=q');
        $t->get('https://api.ujeebu.com/serp?search=q');
        $this->assertSame(['Ujeebu rate limit: waiting 300s'], $t->drainNotices());
    }
}
