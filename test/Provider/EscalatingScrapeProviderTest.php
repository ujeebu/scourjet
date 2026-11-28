<?php
namespace App\Test\Provider;

use App\Lib\Harvester\Provider\EscalatingScrapeProvider;
use App\Lib\Harvester\Provider\ScrapeProvider;
use PHPUnit\Framework\TestCase;

class EscalatingScrapeProviderTest extends TestCase
{
    public function testNoEscalationWhenBaseSucceeds(): void
    {
        $calls = [];
        $inner = $this->makeStub(function (string $url, array $opts) use (&$calls): string {
            $calls[] = $opts;
            return 'OK';
        });

        $escalator = new EscalatingScrapeProvider($inner);
        $result = $escalator->fetch('https://x.test/');

        $this->assertSame('OK', $result);
        $this->assertCount(1, $calls, 'inner was called exactly once');
    }

    public function testEscalatesOnFirstFailure(): void
    {
        $calls = [];
        $inner = $this->makeStub(function (string $url, array $opts) use (&$calls): string {
            $calls[] = $opts;
            // Fail on base attempt (no auto_proxy), succeed when auto_proxy is present
            if (empty($opts['auto_proxy'])) {
                throw new \RuntimeException('blocked');
            }
            return 'OK';
        });

        $escalator = new EscalatingScrapeProvider($inner);
        $result = $escalator->fetch('https://x.test/');

        $this->assertSame('OK', $result);
        $this->assertCount(2, $calls, 'inner called once for base, once for first escalation');
        $this->assertArrayNotHasKey('auto_proxy', $calls[0], 'base attempt has no auto_proxy');
        $this->assertSame(1, $calls[1]['auto_proxy'], 'first escalation adds auto_proxy');
    }

    public function testRethrowsWhenAllFail(): void
    {
        $callCount = 0;
        $inner = $this->makeStub(function () use (&$callCount): string {
            $callCount++;
            throw new \RuntimeException("fail #{$callCount}");
        });

        $escalations = [['auto_proxy' => 1], ['auto_proxy' => 1, 'premium_proxy' => 1]];
        $escalator = new EscalatingScrapeProvider($inner, $escalations);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fail #3');

        try {
            $escalator->fetch('https://x.test/');
        } finally {
            // 1 base attempt + 2 escalations = 3 total
            $this->assertSame(3, $callCount, 'inner called 1 + count(escalations) times');
        }
    }

    public function testEmptyEscalationsIsOneAttempt(): void
    {
        $callCount = 0;
        $inner = $this->makeStub(function () use (&$callCount): string {
            $callCount++;
            return 'ok';
        });

        $escalator = new EscalatingScrapeProvider($inner, []);
        $escalator->fetch('https://x.test/');

        $this->assertSame(1, $callCount, 'exactly one attempt when escalations is empty');
    }

    /** @param callable(string,array):string $fn */
    public function testASitesMissingPageIsFinalAndABlockIsSteppedUpOnce(): void
    {
        // The site answered 404 through the provider: no proxy brings the page back.
        $calls = 0;
        $inner = $this->makeStub(function () use (&$calls): string {
            $calls++;
            throw new \RuntimeException('Ujeebu /scrape returned HTTP 400: {"error_code":404,"message":"Invalid status code from URL: 404"}');
        });
        try { (new EscalatingScrapeProvider($inner, [['auto_proxy' => 1], ['premium_proxy' => 1]]))->fetch('https://x.test/gone'); } catch (\RuntimeException) {}
        $this->assertSame(1, $calls, 'a 4xx is final');
        // A refusal (403): stepped up once, then final.
        $calls = 0;
        $inner = $this->makeStub(function () use (&$calls): string {
            $calls++;
            throw new \RuntimeException('Ujeebu /scrape returned HTTP 400: {"error_code":403,"message":"Invalid status code from URL: 403"}');
        });
        try { (new EscalatingScrapeProvider($inner, [['auto_proxy' => 1], ['premium_proxy' => 1]]))->fetch('https://x.test/refused'); } catch (\RuntimeException) {}
        $this->assertSame(2, $calls, 'a block is stepped up once');
    }

    public function testAnEscalationThatRepeatsTheProvidersOwnDefaultsIsNotSent(): void
    {
        $calls = [];
        $http = new class($calls) implements \App\Lib\Harvester\Http\HttpTransport {
            public function __construct(private array &$calls) {}
            public function get(string $url, array $headers = []): \App\Lib\Harvester\Http\HttpResponse
            {
                $this->calls[] = $url;
                return new \App\Lib\Harvester\Http\HttpResponse(400, '{"error_code":403,"errors":[],"message":"Invalid status code from URL: 403","url":"https://x.test/p"}');
            }
            public function post(string $url, array $headers = [], string $body = ''): \App\Lib\Harvester\Http\HttpResponse { return new \App\Lib\Harvester\Http\HttpResponse(500, ''); }
        };
        $ujeebu = new \App\Lib\Harvester\Provider\UjeebuProvider($http, new \App\Lib\Harvester\CostMeter(), 'ujeebu-test', 'https://api.ujeebu.test/v1');
        try { (new EscalatingScrapeProvider($ujeebu, [['auto_proxy' => 1]]))->fetch('https://x.test/p'); } catch (\Throwable) {}
        $this->assertCount(1, $calls, 'auto_proxy is what the provider already sends: no second request');
    }

    /** A scrape stub answering from a script (an Exception is thrown, a string returned); records the opts it was called with. */
    private function scripted(array $script, array &$calls): ScrapeProvider
    {
        return $this->makeStub(function (string $url, array $opts) use (&$script, &$calls): string {
            $calls[] = $url . ' ' . json_encode($opts);
            $r = array_shift($script) ?? 'OK';
            if ($r instanceof \Throwable) { throw $r; }
            return $r;
        });
    }

    public function test_router_mode_has_no_auto_proxy_escalation_only_one_plain_retry(): void
    {
        $calls = [];
        $inner = $this->scripted([new \RuntimeException('HTTP 503'), new \RuntimeException('HTTP 503'), 'never'], $calls);
        try { (new EscalatingScrapeProvider($inner, [['auto_proxy' => 1], ['auto_proxy' => 1, 'premium_proxy' => 1]], true))->fetch('https://x.test/a', ['js' => 1]); } catch (\RuntimeException) {}
        $this->assertCount(2, $calls, 'the base call and one plain retry, no ladder');
        foreach ($calls as $c) { $this->assertStringNotContainsString('auto_proxy', $c); $this->assertStringNotContainsString('premium_proxy', $c); }
        $this->assertSame($calls[0], $calls[1], 'the retry is the same request (same js choice)');
    }

    public function test_off_mode_still_climbs_its_ladder(): void
    {
        $calls = [];
        $inner = $this->scripted([new \RuntimeException('HTTP 503'), new \RuntimeException('HTTP 503'), 'OK'], $calls);
        $out = (new EscalatingScrapeProvider($inner, [['auto_proxy' => 1], ['premium_proxy' => 1]], false))->fetch('https://x.test/a');
        $this->assertSame('OK', $out);
        $this->assertStringContainsString('premium_proxy', $calls[2], 'off: unchanged');
    }

    public function test_router_mode_a_final_site_answer_is_not_retried_and_a_recovered_retry_returns_the_page(): void
    {
        $calls = [];
        $inner = $this->scripted([new \RuntimeException('Invalid status code from URL: 404')], $calls);
        try { (new EscalatingScrapeProvider($inner, [], true))->fetch('https://x.test/gone'); } catch (\RuntimeException) {}
        $this->assertCount(1, $calls, 'the site\'s own 404 is final');

        $calls = [];
        $inner = $this->scripted([new \RuntimeException('the site answered 403'), 'PAGE'], $calls);
        $this->assertSame('PAGE', (new EscalatingScrapeProvider($inner, [], true))->fetch('https://x.test/b'), 'a block gets its one plain retry');
        $this->assertCount(2, $calls);
    }

    public function test_router_mode_a_host_whose_retries_keep_failing_is_not_retried_again_and_a_recovering_one_is(): void
    {
        $fail = static fn() => new \RuntimeException('HTTP 503');
        $calls = [];
        $inner = $this->scripted([$fail(), $fail(), $fail(), $fail(), $fail(), $fail()], $calls);
        $p = new EscalatingScrapeProvider($inner, [], true);
        foreach (['a', 'b', 'c'] as $page) { try { $p->fetch('https://flaky.test/' . $page); } catch (\RuntimeException) {} }
        $this->assertCount(5, $calls, 'two retried pages (2 calls each), then the third page costs one call');

        $calls = [];
        $inner = $this->scripted([$fail(), $fail(), $fail(), 'OK', $fail(), $fail(), $fail(), 'OK'], $calls);
        $p = new EscalatingScrapeProvider($inner, [], true);
        foreach (['a', 'b', 'c', 'd'] as $page) { try { $p->fetch('https://shaky.test/' . $page); } catch (\RuntimeException) {} }
        $this->assertCount(8, $calls, 'a recovered retry resets the count: every page keeps its retry');
    }

    private function makeStub(callable $fn): ScrapeProvider
    {
        return new class ($fn) implements ScrapeProvider {
            public function __construct(private readonly \Closure $fn) {}
            public function fetch(string $url, array $opts = []): string
            {
                return ($this->fn)($url, $opts);
            }
        };
    }
}
