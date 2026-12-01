<?php
namespace App\Test\Money;

use App\Lib\Harvester\Campaign\{CampaignScheduler, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmTape, TaphraLlm, Usage};
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Money\{ActiveSpendGuard, CreditRate, SpendGuard, SpendRefused};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Test\Production\TempDir;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The two places money is spent, under the process's spend guard: a Ujeebu request reserves the
 * worst its request type can cost before it is sent and settles what Ujeebu billed (Ujb-credits);
 * an AI call reserves its worst (counted input, whole output room) and settles its reported usage
 * in credits. A step that does not fit is never made, and the pass winds down. With no guard set
 * (every search today) nothing changes.
 */
final class GuardedSpendPointsTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_points_');
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        ActiveSpendGuard::set(null);
        ActiveLlmTape::swap(null);
        putenv(Parked::ENV);
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_points_');
    }

    /** A guard with $credits granted at $0.001 a credit and a 50% margin (an AI credit is $0.0005), set active for pass 1. */
    private function guard(int $credits): SpendGuard
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant($credits, new CreditRate(0.001, 0.5));
        ActiveSpendGuard::set($g, 'pass:1');
        return $g;
    }

    /** A transport answering every request 200 with $headers, counting what it was asked. */
    private function fakeTransport(array $headers, string $body = '{"markdown":"# A page"}'): object
    {
        return new class($headers, $body) implements HttpTransport {
            public int $n = 0;
            public function __construct(private array $headers, private string $body) {}
            public function get(string $url, array $headers = []): HttpResponse { $this->n++; return new HttpResponse(200, $this->body, $this->headers); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
            public function calls(): int { return $this->n; }
        };
    }

    private function providerOver(HttpTransport $http): UjeebuProvider
    {
        return new UjeebuProvider($http, new CostMeter(), 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
    }

    private function provider(array $headers): UjeebuProvider
    {
        return $this->providerOver($this->fakeTransport($headers));
    }

    /** A tape that counts the calls and answers each with $usage. */
    private function tapeAnswering(Usage $usage): object
    {
        $tape = new class($usage) implements LlmTape {
            public int $calls = 0;
            public function __construct(private Usage $usage) {}
            public function play(LlmCall $call, callable $live): LlmAnswer { $this->calls++; return LlmAnswer::of('ok', ['ok' => true], $this->usage); }
        };
        ActiveLlmTape::swap($tape);
        return $tape;
    }

    private function countingTape(): object
    {
        return $this->tapeAnswering(new Usage(100, 100));
    }

    private function scheduler(int $maxCredits): CampaignScheduler
    {
        return new CampaignScheduler(new CostMeter(), new PassTally([new Field('name', 'string')]), $maxCredits, 0, 5, 30);
    }

    public function test_a_page_read_reserves_its_worst_and_settles_what_ujeebu_billed(): void
    {
        $g = $this->guard(100);
        $p = $this->provider(['Ujb-credits' => '10']);
        $p->markdown('https://a.example/');
        $this->assertSame(10, $g->spentIn('pass:1'));
        $this->assertSame(0, $g->reserved());
    }

    public function test_a_fraction_of_a_credit_billed_is_counted_as_a_whole_credit(): void
    {
        $g = $this->guard(100);
        $meter = new CostMeter();
        (new UjeebuProvider($this->fakeTransport(['Ujb-credits' => '2.5']), $meter, 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k'))->markdown('https://a.example/');
        $this->assertSame(3, $g->spentIn('pass:1'), 'never under what was billed');
        $this->assertSame(3, $meter->total());
    }

    public function test_a_read_whose_worst_does_not_fit_is_never_sent(): void
    {
        $g = $this->guard(24);
        $http = $this->fakeTransport(['Ujb-credits' => '1']);
        try { $this->providerOver($http)->fetch('https://a.example/'); $this->fail('no refusal'); } catch (SpendRefused) {}
        $this->assertSame(0, $http->calls());
        $this->assertTrue(ActiveSpendGuard::refused());
        $this->assertSame(0, $g->spent());
    }

    public function test_an_ai_call_whose_worst_does_not_fit_is_not_made_and_answers_empty(): void
    {
        $this->guard(10);
        $tape = $this->countingTape();
        $this->assertSame('', (new TaphraLlm('claude-sonnet-4-6', new LlmMeter(), 'judge'))->complete([['role' => 'user', 'content' => 'x']]));
        $this->assertSame([], (new TaphraLlm('claude-sonnet-4-6', new LlmMeter(), 'judge'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'x']]));
        $this->assertSame(0, $tape->calls);
        $this->assertTrue(ActiveSpendGuard::refused());
    }

    public function test_an_ai_call_settles_its_reported_usage_in_credits(): void
    {
        $g = $this->guard(10000);
        $this->tapeAnswering(new Usage(2000, 900));               // $0.0065 on haiku-4-5
        (new TaphraLlm('claude-haiku-4-5-20251001', new LlmMeter(), 'judge'))->complete([['role' => 'user', 'content' => 'x']]);
        $this->assertSame(13, $g->spentIn('pass:1'));             // ceil(0.0065 / 0.0005)
        $this->assertSame(0, $g->reserved());
    }

    public function test_the_pass_winds_down_after_a_refusal(): void
    {
        $this->guard(24);
        $this->assertFalse($this->scheduler(maxCredits: 100000)->creditsSpent());
        try { $this->providerOver($this->fakeTransport([]))->fetch('https://a.example/'); } catch (SpendRefused) {}
        $this->assertTrue($this->scheduler(maxCredits: 100000)->creditsSpent());
    }

    /** Review item 13: only a step that does not fit the allowance winds the pass down; a request with no price is refused alone. */
    public function test_only_a_step_that_does_not_fit_the_allowance_winds_the_pass_down(): void
    {
        $this->guard(100000);
        try { (new \App\Lib\Harvester\Provider\ScraperApiProvider($this->fakeTransport([]), new CostMeter(), 'scraperapi', 'k'))->fetch('https://a.example/'); } catch (SpendRefused) {}
        $this->assertTrue(ActiveSpendGuard::refused());
        $this->assertSame(['unpriced' => 1], ActiveSpendGuard::reasons());
        $this->assertFalse(ActiveSpendGuard::allowanceSpent());
        $this->assertFalse($this->scheduler(maxCredits: 100000)->creditsSpent(), 'the pass goes on with its other requests');
        $this->guard(24);
        try { $this->providerOver($this->fakeTransport([]))->fetch('https://a.example/'); } catch (SpendRefused) {}
        $this->assertSame(['allowance' => 1], ActiveSpendGuard::reasons());
        $this->assertTrue($this->scheduler(maxCredits: 100000)->creditsSpent());
    }

    public function test_a_dead_processes_reservations_are_settled_at_their_worst(): void   // Review Focus 3
    {
        $g = $this->guard(1000);
        $g->reserve('page', 25, 'pass:1');                        // owned by this pid
        $this->assertSame(1, $g->settleOrphans(static fn(int $pid): bool => false));
        $this->assertSame(25, $g->spentIn('pass:1'));
        $this->assertSame(0, $g->reserved());
    }

    public function test_no_crawl_job_runs_under_a_guard(): void
    {
        putenv('SJ_PARKED_ON=crawl_tool');
        $this->assertTrue(EngineRunExecutor::crawlOn(null, true), 'on without a guard');
        $this->guard(1000);
        $this->assertFalse(EngineRunExecutor::crawlOn(null, true));
    }

    public function test_a_request_whose_transport_failed_is_settled_at_its_full_reservation(): void
    {
        $g = $this->guard(100);
        $http = new class implements HttpTransport {
            public function get(string $url, array $headers = []): HttpResponse { throw new \RuntimeException('connection reset'); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { throw new \RuntimeException('connection reset'); }
        };
        try { $this->providerOver($http)->markdown('https://a.example/'); $this->fail('no failure'); } catch (\RuntimeException $e) {
            $this->assertSame('connection reset', $e->getMessage());
        }
        $this->assertSame([10, 0], [$g->spentIn('pass:1'), $g->reserved()], 'the outcome is unknown: it may have been billed');
    }

    public function test_a_step_whose_outcome_is_unknown_settles_at_what_the_guard_file_holds_for_it(): void
    {
        $g = $this->guard(1000);
        $t = ActiveSpendGuard::before('page', 25);
        ActiveSpendGuard::set($g, 'pass:1');            // the process's guard set again (the in-process copy of the ticket goes)
        ActiveSpendGuard::afterUnknown($t);
        $this->assertSame([25, 0], [$g->spentIn('pass:1'), $g->reserved()], 'at its reservation, never at 0');
    }

    public function test_an_ai_step_keeps_its_own_dollars_by_phase(): void
    {
        $g = $this->guard(10000);
        $this->tapeAnswering(new Usage(2000, 900));               // $0.0065 on haiku-4-5
        (new TaphraLlm('claude-haiku-4-5-20251001', new LlmMeter(), 'judge'))->complete([['role' => 'user', 'content' => 'x']]);
        $this->assertEqualsWithDelta(0.0065, $g->aiUsdIn('pass:1'), 1e-9);
        $this->assertSame(0.0, $g->aiUsdIn('planning'));
    }

    public function test_a_refused_http_answer_settles_what_it_was_billed(): void
    {
        $g = $this->guard(100);
        $http = new class implements HttpTransport {
            public function get(string $url, array $headers = []): HttpResponse { return new HttpResponse(500, 'oops', ['Ujb-credits' => '0']); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
        };
        try { $this->providerOver($http)->fetch('https://a.example/'); } catch (\RuntimeException) {}
        $this->assertSame([0, 0], [$g->spent(), $g->reserved()]);
    }

    public function test_a_call_that_reached_no_model_gives_its_reservation_back(): void
    {
        $g = $this->guard(10000);
        ActiveLlmTape::swap(new class implements LlmTape {
            public function play(LlmCall $call, callable $live): LlmAnswer { return LlmAnswer::failed(new \RuntimeException('unreachable')); }
        });
        try { (new TaphraLlm('claude-haiku-4-5-20251001', new LlmMeter(), 'judge'))->complete([['role' => 'user', 'content' => 'x']]); } catch (\RuntimeException) {}
        $this->assertSame([0, 0], [$g->spent(), $g->reserved()]);
    }

    public function test_a_provider_priced_in_dollars_is_never_called_under_a_guard(): void
    {
        $this->guard(100000);
        $http = $this->fakeTransport([], '{"organic":[]}');
        foreach ([fn() => (new \App\Lib\Harvester\Provider\ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'k'))->fetch('https://a.example/'),
                  fn() => (new \App\Lib\Harvester\Provider\SerperProvider($http, new CostMeter(), 'serper', 'k'))->search('x'),
                  fn() => (new \App\Lib\Harvester\Provider\SerpApiProvider($http, new CostMeter(), 'serpapi', 'k'))->search('x'),
                  fn() => (new \App\Lib\Harvester\Provider\ScrapingBeeProvider($http, new CostMeter(), 'scrapingbee', 'k'))->fetch('https://a.example/'),
                  fn() => (new \App\Lib\Harvester\Provider\ScrapingBeeProvider($http, new CostMeter(), 'scrapingbee', 'k'))->search('x'),
                  fn() => (new \App\Lib\Harvester\Provider\ZenRowsProvider($http, new CostMeter(), 'zenrows', 'k'))->fetch('https://a.example/'),
                  fn() => (new \App\Lib\Harvester\Provider\ZyteProvider($http, new CostMeter(), 'zyte', 'k'))->fetch('https://a.example/'),
                  fn() => (new \App\Lib\Harvester\Provider\FirecrawlProvider($http, new CostMeter(), 'firecrawl', 'k'))->fetch('https://a.example/'),
                  fn() => (new \App\Lib\Harvester\Provider\FirecrawlProvider($http, new CostMeter(), 'firecrawl', 'k'))->search('x'),
                  fn() => (new \App\Lib\Harvester\Provider\BrightDataProvider($http, new CostMeter(), 'brightdata', 'k'))->fetch('https://a.example/'),
                  fn() => (new \App\Lib\Harvester\Provider\BrightDataProvider($http, new CostMeter(), 'brightdata', 'k'))->search('x')] as $call) {
            try { $call(); $this->fail('no refusal'); } catch (SpendRefused) {}
        }
        $this->assertSame(0, $http->calls());
    }

    public function test_without_a_guard_nothing_is_reserved_and_every_call_is_made(): void
    {
        $http = $this->fakeTransport(['Ujb-credits' => '25']);
        $this->providerOver($http)->fetch('https://a.example/');
        $tape = $this->countingTape();
        (new TaphraLlm('claude-sonnet-4-6', new LlmMeter(), 'judge'))->complete([['role' => 'user', 'content' => 'x']]);
        $this->assertSame([1, 1], [$http->calls(), $tape->calls]);
        $this->assertFalse(ActiveSpendGuard::refused());
        $this->assertDirectoryDoesNotExist($this->dir . '/guards');
    }
}
