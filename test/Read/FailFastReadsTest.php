<?php

declare(strict_types=1);

namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Http\ParallelTransport;
use App\Lib\Harvester\Http\RetryingTransport;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\FailFast;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The parked fail_fast_reads: a failed page read costs the pass no second wait that the recordings say only repeats it.
 * - The same request, in the same pass, after the provider refused it for good (the site blocked it, has no such page,
 *   needs a login, cannot be read, answered another 4xx of its own): not sent again; the same failure at once.
 * - With read_retries on: a read our transport timed out on (it sent it twice already) is not read again after a pause,
 *   and a host whose read again failed in the pass gets no more of them (reads.fail_fast_retry_failures).
 * Off, every read is as before.
 */
final class FailFastReadsTest extends TestCase
{
    use CommittedSwitches;

    private const NOT_FOUND = '{"error":"The URL could not be fetched: the site answered 404","success":false}';
    private const BLOCKED = '{"error":"The URL could not be fetched: the site answered 403","success":false}';
    private const NO_ANSWER = '{"error":"The URL could not be fetched: the site did not answer","success":false}';

    private ArrayHttpTransport $http;
    private CostMeter $meter;

    protected function setUp(): void
    {
        $this->clearSwitches();
        // fail_fast_reads on, read_retries off (both on as committed): each test names what it turns on.
        $this->parked(['fail_fast_reads'], ['read_retries']);
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private function provider(?HttpTransport $http = null, bool $routerMode = false): UjeebuProvider
    {
        return new UjeebuProvider($http ?? $this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0, null, $routerMode);
    }

    private function reader(UjeebuProvider $uj, FakeLlm $llm, bool $routerMode = false): UjeebuPageReader
    {
        $k = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read');
        $r = new UjeebuPageReader($uj, $k, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $this->meter, null, 8, $routerMode);
        $r->usePause(static function (int $ms): void {});
        return $r;
    }

    /** @return list<Field> */
    private static function schema(): array
    {
        return [new Field('name'), new Field('company')];
    }

    private static function md(string $markdown): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode(['markdown' => $markdown]), ['Ujb-credits' => '5']);
    }

    /** $f's failure message (it must fail). */
    private function failure(callable $f): string
    {
        try {
            $f();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('the read fails');
    }

    /** A transport whose /markdown calls time out as curl does (the pass transport retries a timeout once): it counts its sends. */
    private static function timingOut(): object
    {
        return new class implements HttpTransport {
            public int $sends = 0;
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->sends++;
                throw new \RuntimeException("HTTP GET failed for $url: Operation timed out after 45001 milliseconds with 0 bytes received");
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
    }

    public function test_a_request_the_site_refused_for_good_is_not_sent_again_in_the_pass(): void
    {
        $this->http->on('/markdown', new HttpResponse(400, self::NOT_FOUND))->on('/markdown', self::md('never asked'));
        $uj = $this->provider();
        $first = $this->failure(fn() => $uj->markdown('https://site.test/gone', ['proxy_country' => 'DE']));
        $again = $this->failure(fn() => $uj->markdown('https://site.test/gone', ['proxy_country' => 'DE']));

        $this->assertCount(1, $this->http->requested, 'not sent again');
        $this->assertStringStartsWith($first, $again, 'the same failure, at once');
        $this->assertStringContainsString('not sent again', $again);
        $this->assertSame(\App\Lib\Engine\Access\ReadError::NOT_FOUND, \App\Lib\Engine\Access\ReadError::of($again)?->reason, 'read as the same failure');
    }

    public function test_another_request_of_the_page_is_sent_the_step_up_included(): void
    {
        $this->http->on('/markdown', new HttpResponse(400, self::BLOCKED))->on('/markdown', new HttpResponse(400, self::BLOCKED))
            ->on('/scrape', self::md('<html>ok</html>'));
        $uj = $this->provider();
        $this->failure(fn() => $uj->markdown('https://shop.test/p1'));
        $this->failure(fn() => $uj->markdown('https://shop.test/p1', ['proxy_type' => 'advanced']));
        $uj->fetch('https://shop.test/p1');
        $this->assertCount(3, $this->http->requested, 'other options, another tool: each sent');
        $this->failure(fn() => $uj->markdown('https://shop.test/p1', ['proxy_type' => 'advanced']));
        $this->assertCount(3, $this->http->requested, 'the step-up refused too: not sent again either');
    }

    public function test_a_passing_failure_a_rate_limit_a_server_error_and_a_timeout_are_sent_again(): void
    {
        foreach ([[400, self::NO_ANSWER], [400, '{"error":"The URL could not be fetched","success":false}'],
                  [400, '{"error":"The URL could not be fetched: the site answered 429","success":false}'], [500, '{"error":"Failed to fetch the URL","success":false}'],
                  [400, '{"error":"The URL could not be fetched: the site answered 504","success":false}']] as [$status, $body]) {
            $this->setUp();
            $this->http->on('/markdown', new HttpResponse($status, $body))->on('/markdown', self::md('read'));
            $uj = $this->provider();
            $this->failure(fn() => $uj->markdown('https://slow.test/a'));
            $this->assertSame('read', $uj->markdown('https://slow.test/a'), $body);
            $this->assertCount(2, $this->http->requested, $body);
        }
        $t = self::timingOut();
        $uj = $this->provider($t);
        $this->failure(fn() => $uj->markdown('https://slow.test/b'));
        $this->failure(fn() => $uj->markdown('https://slow.test/b'));
        $this->assertSame(2, $t->sends, 'a timeout on our side passes: sent again');
    }

    public function test_off_a_refused_request_is_sent_again_as_before(): void
    {
        $this->parked([], ['fail_fast_reads', 'read_retries']);
        $this->http->on('/markdown', new HttpResponse(400, self::NOT_FOUND))->on('/markdown', new HttpResponse(400, self::NOT_FOUND));
        $uj = $this->provider();
        $first = $this->failure(fn() => $uj->markdown('https://site.test/gone'));
        $again = $this->failure(fn() => $uj->markdown('https://site.test/gone'));
        $this->assertCount(2, $this->http->requested);
        $this->assertSame($first, $again);
    }

    public function test_in_router_mode_a_refused_request_is_sent_again_as_asked(): void
    {
        // Ujeebu's render router routes a second identical request afresh: its plain retry is deliberate.
        $this->http->on('/markdown', new HttpResponse(400, self::BLOCKED))->on('/markdown', self::md('routed afresh'));
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0, null, true);
        $this->failure(fn() => $uj->markdown('https://shop.test/p1'));
        $this->assertSame('routed afresh', $uj->markdown('https://shop.test/p1'));
        $this->assertCount(2, $this->http->requested);
    }

    /**
     * In router mode (ujeebu.router_mode, told to the provider and the reader alike, as production builds them) the switch
     * stands down as a whole: a second identical request is routed afresh, so the mode's plain retry of a blocked read is sent,
     * a host whose read again failed still gets its reads again, and a read our transport timed out on is read again after a
     * pause, as with the switch off.
     */
    public function test_in_router_mode_fail_fast_reads_stands_down_in_the_reader_too(): void
    {
        $this->parked(['fail_fast_reads', 'read_retries']);
        $this->assertTrue(FailFast::on());
        $this->assertFalse(FailFast::on(true), 'router mode: the switch stands down');
        $this->http->on('/markdown', new HttpResponse(400, self::BLOCKED))->on('/markdown', self::md('Dr A'))
            ->on('/markdown', new HttpResponse(400, self::NO_ANSWER))->on('/markdown', new HttpResponse(400, self::NO_ANSWER))
            ->on('/markdown', new HttpResponse(400, self::NO_ANSWER))->on('/markdown', self::md('Dr B'));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr A']]])->pushExtract(['rows' => [['name' => 'Dr B']]]);
        $reader = $this->reader($this->provider(null, true), $llm, true);
        $this->assertSame('Dr A', $reader->read('https://shop.test/list?p=1', self::schema(), 'listing')['entries'][0]['name'] ?? null, 'the plain retry of the blocked read');
        $this->assertCount(2, $this->http->requested);
        $this->failure(fn() => $reader->read('https://shop.test/list?p=2', self::schema(), 'listing'));
        $this->assertCount(4, $this->http->requested, 'read again once after a pause, failed again');
        $this->assertSame('Dr B', $reader->read('https://shop.test/list?p=3', self::schema(), 'listing')['entries'][0]['name'] ?? null);
        $this->assertCount(6, $this->http->requested, 'its next page is still read again');

        $t = self::timingOut();
        $reader = $this->reader($this->provider(new RetryingTransport($t, static function (float $s): void {}, 3, 0.0), true), new FakeLlm(), true);
        $this->failure(fn() => $reader->read('https://slow.test/list', self::schema(), 'listing'));
        $this->assertSame(4, $t->sends, 'a timeout read again after a pause, each sent twice');
    }

    public function test_a_scrape_and_a_recipe_the_site_refused_are_not_sent_again(): void
    {
        $this->http->on('/scrape', new HttpResponse(400, '{"error_code":403,"errors":[],"message":"Invalid status code from URL: 403"}'))
            ->on('recipe=', new HttpResponse(400, '{"error_code":404,"errors":[],"message":"Invalid status code from URL: 404"}'));
        $uj = $this->provider();
        $this->failure(fn() => $uj->fetch('https://jobs.test/job/1'));
        $this->failure(fn() => $uj->scrapeRecipe('https://jobs.test/job/2', 'jobs/detail'));
        $this->failure(fn() => $uj->fetch('https://jobs.test/job/1'));
        $this->failure(fn() => $uj->scrapeRecipe('https://jobs.test/job/2', 'jobs/detail'));
        $this->assertCount(2, $this->http->requested);
    }

    public function test_a_read_ahead_answers_a_refused_request_at_once_without_sending_it(): void
    {
        $inner = new class implements HttpTransport, ParallelTransport {
            /** @var list<string> */
            public array $sent = [];
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->sent[] = $url;
                return str_contains($url, 'gone') ? new HttpResponse(400, '{"error_code":404,"errors":[],"message":"Invalid status code from URL: 404"}')
                    : new HttpResponse(200, '<html>ok</html>', ['Ujb-credits' => '5']);
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
            public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
            {
                foreach ($requests as $i => $r) {
                    if ($gate($i) < 0) { continue; }
                    $done($i, $this->get((string) $r['url']));
                }
            }
        };
        $uj = $this->provider(new RetryingTransport($inner, static function (float $s): void {}, 3, 0.0));
        $this->failure(fn() => $uj->fetch('https://site.test/gone'));
        $answers = [];
        $uj->fetchEach([['url' => 'https://site.test/gone'], ['url' => 'https://site.test/ok']], 4, function (int $i, ?string $body, ?string $error) use (&$answers): void {
            $answers[$i] = [$body, $error];
        });
        $this->assertCount(2, $inner->sent, 'the refused page is not sent again; the other is');
        $this->assertNull($answers[0][0]);
        $this->assertStringContainsString('404', (string) $answers[0][1]);
        $this->assertSame('<html>ok</html>', $answers[1][0]);
    }

    public function test_with_read_retries_a_timeout_the_transport_retried_is_not_read_again_after_a_pause(): void
    {
        $this->parked(['fail_fast_reads', 'read_retries']);
        $t = self::timingOut();
        $reader = $this->reader($this->provider(new RetryingTransport($t, static function (float $s): void {}, 3, 0.0)), new FakeLlm());
        $msg = $this->failure(fn() => $reader->read('https://slow.test/list', self::schema(), 'listing'));
        $this->assertSame(2, $t->sends, "the transport's own retry, and no read again after it");
        $this->assertStringContainsString('timed out', $msg);

        $this->parked(['read_retries'], ['fail_fast_reads']);
        $t = self::timingOut();
        $reader = $this->reader($this->provider(new RetryingTransport($t, static function (float $s): void {}, 3, 0.0)), new FakeLlm());
        $this->failure(fn() => $reader->read('https://slow.test/list', self::schema(), 'listing'));
        $this->assertSame(4, $t->sends, 'off: read again after a pause, each sent twice');
    }

    public function test_with_read_retries_a_host_whose_read_again_failed_gets_no_more_of_them_in_the_pass(): void
    {
        $this->parked(['fail_fast_reads', 'read_retries']);
        $this->http->on('/markdown', new HttpResponse(400, self::NO_ANSWER))->on('/markdown', new HttpResponse(400, self::NO_ANSWER))
            ->on('/markdown', new HttpResponse(400, self::NO_ANSWER))
            ->on('other.test', new HttpResponse(400, self::NO_ANSWER))->on('other.test', self::md('Dr A'));
        $reader = $this->reader($this->provider(), (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr A'], ['name' => 'Dr B']]]));
        try {
            $reader->read('https://slow.test/list?p=1', self::schema(), 'listing');
            $this->fail('the read fails');
        } catch (\App\Lib\Harvester\Read\ReadFailed $e) {
            $this->assertCount(2, $e->notices);
            $this->assertStringContainsString('slow.test: its read again failed too', $e->notices[1], 'said once, with the failure');
        }
        $this->assertCount(2, $this->http->requested, 'its first page: read again once');
        $msg = $this->failure(fn() => $reader->read('https://slow.test/list?p=2', self::schema(), 'listing'));
        $this->assertCount(3, $this->http->requested, 'its next page: no read again');
        $this->assertStringContainsString('the site did not answer', $msg);
        $out = $reader->read('https://other.test/list', self::schema(), 'listing');
        $this->assertCount(5, $this->http->requested, 'another host still gets its read again');
        $this->assertCount(2, $out['entries']);
        $this->assertSame(1, FailFast::retryFailuresPerHost(), 'reads.fail_fast_retry_failures');

        $this->parked(['read_retries'], ['fail_fast_reads']);
        $this->setUpHttp(4);
        $reader = $this->reader($this->provider(), new FakeLlm());
        $this->failure(fn() => $reader->read('https://slow.test/list?p=1', self::schema(), 'listing'));
        $this->failure(fn() => $reader->read('https://slow.test/list?p=2', self::schema(), 'listing'));
        $this->assertCount(4, $this->http->requested, 'off: each page read again');
    }

    private function setUpHttp(int $noAnswers): void
    {
        $this->http = new ArrayHttpTransport();
        for ($i = 0; $i < $noAnswers; $i++) { $this->http->on('/markdown', new HttpResponse(400, self::NO_ANSWER)); }
    }

    public function test_what_is_final_and_what_is_our_transports_timeout(): void
    {
        foreach (['Ujeebu /markdown returned HTTP 400: ' . self::NOT_FOUND, 'Ujeebu /markdown returned HTTP 400: ' . self::BLOCKED,
                  'Ujeebu /scrape returned HTTP 400: {"error_code":403,"errors":[],"message":"Target returned a bot verification page instead of the requested content"}',
                  'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 432","success":false}',
                  'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 401","success":false}'] as $m) {
            $this->assertTrue(FailFast::final($m), $m);
        }
        foreach (['Ujeebu /markdown returned HTTP 400: ' . self::NO_ANSWER, 'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched","success":false}',
                  'Ujeebu /markdown returned HTTP 429: {"message":"API rate limit exceeded"}', 'Ujeebu /markdown returned HTTP 500: {"error":"Failed to fetch the URL"}',
                  'Ujeebu /markdown returned HTTP 404: not held: the frozen web of this offline replay holds no copy of this page',
                  "The pass's credit cap: a /markdown request's worst cost (30 credits) does not fit the 10 credits it leaves"] as $m) {
            $this->assertFalse(FailFast::final($m), $m);
        }
        $this->assertTrue(FailFast::transportTimeout('HTTP GET failed for https://api.test/markdown?url=x: Operation timed out after 45001 milliseconds with 0 bytes received'));
        $this->assertFalse(FailFast::transportTimeout('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site did not answer"}'));
        $this->assertFalse(FailFast::transportTimeout('HTTP GET failed for https://api.test/markdown?url=x: Connection reset by peer'));
    }
}
