<?php
namespace App\Test\SelfHosted\Contract;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay, SearchCall};
use App\Lib\Harvester\Provider\{BrightDataProvider, EscalatingScrapeProvider, FallbackScrapeProvider, FirecrawlProvider, NeedsJavaScript, PageApiProvider,
    ProviderError, ProviderNotices, ProviderPrice, ScrapeProvider, ScraperApiProvider, ScrapingBeeProvider, ZenRowsProvider, ZyteProvider};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The contract of each page API adapter (ScrapingBee, ZenRows, Zyte API, Firecrawl, ScraperAPI, Bright Data) on answers its
 * API gave (test/fixtures/providers, recorded 2026-11-30, Bright Data's 2026-12-01, the key taken out; Bright Data's Web
 * Unlocker answers in its documented shape, which say so) and made-up ones in its shape, with the network blocked:
 * a page read and metered at what the provider billed; the site's missing page final; a block (the provider's word for it,
 * or a bot verification page) stepped up once to the provider's stronger setting; its own refusals as ProviderErrors by kind,
 * the key never in a message; a time-out sent to the next page provider, saying it may have been charged; a page that needs
 * its JavaScript rendered by the JavaScript pages role; a country sent where the provider takes it; and a failed read kept
 * with the run's recording, so a replay answers and meters it the same way.
 */
final class PageApiContractTest extends TestCase
{
    private const KEY = 'sb-fake-key-0123456789';
    private const PAGE = 'https://example.com/';
    private const SHELL = '<!doctype html><html><head><title></title></head><body><div id="root"></div><noscript>You need to enable JavaScript to run this app.</noscript><script src="/app.js"></script></body></html>';
    private const ROWS = '<html><head><title>Roasters</title></head><body><ul><li>Coava Coffee Roasters</li><li>Sterling Coffee</li></ul></body></html>';
    private const BOT = '<html><head><title>Attention Required! | Cloudflare</title></head><body><h1>Please complete the captcha to continue</h1></body></html>';

    protected function setUp(): void
    {
        ProviderNotices::reset();
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
    }

    /**
     * Each adapter: how it is made (at its catalog price), its recorded answers, what they cost in dollars, a made-up answer
     * of its own shape for a page's HTML (at $credits of its own, when it says them), and what a request it sent asked
     * (rendered, stronger).
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function adapters(): array
    {
        $b64 = static fn(string $html): string => base64_encode($html);
        return [
            'ScrapingBee' => [[
                'make' => static fn(HttpTransport $h, CostMeter $m): PageApiProvider => new ScrapingBeeProvider($h, $m, 'scrapingbee', self::KEY, ProviderPrice::credits(0.2533)),
                'fixture' => 'scrapingbee', 'page_usd' => 1 * 0.2533 / 1000, 'missing_usd' => 1 * 0.2533 / 1000, 'renders_every_page' => false, 'key_in_address' => false,
                'answer' => static fn(string $html, ?int $credits = null, bool $rendered = false): HttpResponse => new HttpResponse(200, $html,
                    ['Content-Type' => 'text/html', 'Spb-Initial-Status-Code' => '200'] + ($credits !== null ? ['Spb-Cost' => (string) $credits] : [])),
                'asked' => static fn(ProviderTape $t, int $i): array => [$t->query($i)['render_js'] === 'true', ($t->query($i)['premium_proxy'] ?? '') === 'true'],
                'rendered_usd' => 5 * 0.2533 / 1000, 'stronger_usd' => 10 * 0.2533 / 1000, 'blocked_usd' => 0.0, 'rendered_asks' => [true, false],
            ]],
            'ZenRows' => [[
                'make' => static fn(HttpTransport $h, CostMeter $m): PageApiProvider => new ZenRowsProvider($h, $m, 'zenrows', self::KEY, ProviderPrice::credits(0.4222)),
                'fixture' => 'zenrows', 'page_usd' => 1 * 0.4222 / 1000, 'missing_usd' => 1 * 0.4222 / 1000, 'renders_every_page' => false, 'key_in_address' => true,
                'answer' => static fn(string $html, ?int $credits = null, bool $rendered = false): HttpResponse => new HttpResponse(200, $html,
                    ['Content-Type' => 'text/plain'] + ($credits !== null ? ['X-Request-Credits' => (string) $credits] : [])),
                'asked' => static fn(ProviderTape $t, int $i): array => [($t->query($i)['js_render'] ?? '') === 'true', ($t->query($i)['premium_proxy'] ?? '') === 'true'],
                // Its step up after a block is premium proxies with the page rendered, as ZenRows advises: 25 credits.
                'rendered_usd' => 5 * 0.4222 / 1000, 'stronger_usd' => 25 * 0.4222 / 1000, 'blocked_usd' => 0.0, 'rendered_asks' => [true, false],
            ]],
            'Zyte API' => [[
                'make' => static fn(HttpTransport $h, CostMeter $m): PageApiProvider => new ZyteProvider($h, $m, 'zyte', self::KEY, ProviderPrice::calls(0.44, 4.02)),
                'fixture' => 'zyte', 'page_usd' => 0.44 / 1000, 'missing_usd' => 0.44 / 1000, 'renders_every_page' => false, 'key_in_address' => false,
                'answer' => static fn(string $html, ?int $credits = null, bool $rendered = false): HttpResponse => new HttpResponse(200, (string) json_encode(['url' => self::PAGE, 'statusCode' => 200]
                    + ($rendered ? ['browserHtml' => $html] : ['httpResponseBody' => $b64($html)])), ['Content-Type' => 'application/json']),
                // Its browser is both its rendered read and its stronger one.
                'asked' => static fn(ProviderTape $t, int $i): array => [!empty($t->json($i)['browserHtml']), !empty($t->json($i)['browserHtml'])],
                'rendered_usd' => 4.02 / 1000, 'stronger_usd' => 4.02 / 1000, 'blocked_usd' => 0.0, 'rendered_asks' => [true, true],
            ]],
            'Firecrawl' => [[
                'make' => static fn(HttpTransport $h, CostMeter $m): PageApiProvider => new FirecrawlProvider($h, $m, 'firecrawl', self::KEY, ProviderPrice::credits(3.8)),
                'fixture' => 'firecrawl', 'page_usd' => 1 * 3.8 / 1000, 'missing_usd' => 1 * 3.8 / 1000, 'renders_every_page' => true, 'key_in_address' => false,
                'answer' => static fn(string $html, ?int $credits = null, bool $rendered = false): HttpResponse => new HttpResponse(200, (string) json_encode(['success' => true,
                    'data' => ['rawHtml' => $html, 'metadata' => ['statusCode' => 200, 'creditsUsed' => $credits ?? 1]]]), ['Content-Type' => 'application/json']),
                'asked' => static fn(ProviderTape $t, int $i): array => [true, ($t->json($i)['proxy'] ?? '') === 'enhanced'],
                // Firecrawl bills a page whose site refused it (its 403, recorded): 1 credit.
                'rendered_usd' => 1 * 3.8 / 1000, 'stronger_usd' => 1 * 3.8 / 1000, 'blocked_usd' => 1 * 3.8 / 1000, 'rendered_asks' => [true, false],
            ]],
            'ScraperAPI' => [[
                'make' => static fn(HttpTransport $h, CostMeter $m): PageApiProvider => new ScraperApiProvider($h, $m, 'scraperapi', self::KEY, ProviderPrice::credits(0.49)),
                'fixture' => 'scraperapi', 'page_usd' => 1 * 0.49 / 1000, 'missing_usd' => 1 * 0.49 / 1000, 'renders_every_page' => false, 'key_in_address' => true,
                'answer' => static fn(string $html, ?int $credits = null, bool $rendered = false): HttpResponse => new HttpResponse(200, $html,
                    ['Content-Type' => 'text/html'] + ($credits !== null ? ['sa-credit-cost' => (string) $credits] : [])),
                'asked' => static fn(ProviderTape $t, int $i): array => [$t->query($i)['render'] === 'true', ($t->query($i)['premium'] ?? '') === 'true'],
                'rendered_usd' => 10 * 0.49 / 1000, 'stronger_usd' => 10 * 0.49 / 1000, 'blocked_usd' => 0.0, 'rendered_asks' => [true, false],
            ]],
            'Bright Data' => [[
                'make' => static fn(HttpTransport $h, CostMeter $m): PageApiProvider => new BrightDataProvider($h, $m, 'brightdata', self::KEY, ProviderPrice::calls(1.5)),
                'fixture' => 'brightdata', 'page_usd' => 1.5 / 1000, 'missing_usd' => 1.5 / 1000, 'renders_every_page' => false, 'key_in_address' => false,
                'answer' => static fn(string $html, ?int $credits = null, bool $rendered = false): HttpResponse => new HttpResponse(200, $html,
                    ['Content-Type' => 'text/html', 'x-brd-status-code' => '200']),
                // Rendered in a browser both when the page needs its JavaScript and on the step up after a block (another peer).
                'asked' => static fn(ProviderTape $t, int $i): array => [($t->json($i)['render'] ?? '') === 'true', ($t->json($i)['render'] ?? '') === 'true'],
                'rendered_usd' => 1.5 / 1000, 'stronger_usd' => 1.5 / 1000, 'blocked_usd' => 0.0, 'rendered_asks' => [true, true],
            ]],
        ];
    }

    /** A page provider that answers $body, or throws $e, counting its reads. */
    private static function other(string $body = '<html><body><p>read by the next provider</p></body></html>'): ScrapeProvider
    {
        return new class($body) implements ScrapeProvider {
            public int $reads = 0;
            public function __construct(private string $body) {}
            public function fetch(string $url, array $opts = []): string { $this->reads++; return $this->body; }
        };
    }

    private static function failure(callable $call): \Throwable
    {
        try { $call(); } catch (\Throwable $e) { return $e; }
        throw new \LogicException('no failure');
    }

    #[DataProvider('adapters')]
    public function test_a_page_is_read_as_served_and_metered_at_what_the_provider_billed(array $a): void
    {
        $t = ProviderTape::of($a['fixture'] . '-page');
        $m = new CostMeter();
        $html = $a['make']($t, $m)->fetch(self::PAGE);
        $this->assertStringContainsString('Example Domain', $html);
        $this->assertSame([1, round($a['page_usd'], 4)], [$m->requests()[$a['fixture']], $m->totalUsd()]);
        $this->assertSame(0, $m->total(), 'never counted as Ujeebu credits');
        $this->assertSame([$a['renders_every_page'], false], $a['asked']($t, 0), 'read as served first, without the stronger setting');
        $sent = $t->sent[0];
        $this->assertSame($a['key_in_address'], str_contains($sent['url'], self::KEY), 'the key in a header where the API takes one');
        if (!$a['key_in_address']) { $this->assertStringContainsString(self::KEY, implode(' ', $sent['headers']) . base64_decode(substr($sent['headers']['Authorization'] ?? '', 6))); }
    }

    #[DataProvider('adapters')]
    public function test_the_sites_missing_page_is_final_and_billed_as_the_provider_bills_it(array $a): void
    {
        $m = new CostMeter();
        $e = self::failure(fn() => $a['make'](ProviderTape::of($a['fixture'] . '-page-404'), $m)->fetch(self::PAGE));
        $this->assertStringContainsString('the site answered 404', $e->getMessage());
        $this->assertSame('final', EscalatingScrapeProvider::siteAnswer($e->getMessage()), 'no stronger proxy brings back a missing page');
        $this->assertNotInstanceOf(ProviderError::class, $e, 'the site\'s answer, not the provider\'s refusal');
        $this->assertSame(round($a['missing_usd'], 4), $m->totalUsd());
    }

    #[DataProvider('adapters')]
    public function test_a_block_costs_nothing_and_is_stepped_up_once_to_the_providers_stronger_setting(array $a): void
    {
        $e = self::failure(fn() => $a['make'](ProviderTape::of($a['fixture'] . '-page-blocked'), new CostMeter())->fetch(self::PAGE));
        $this->assertSame('blocked', EscalatingScrapeProvider::siteAnswer($e->getMessage()), $e->getMessage());

        $t = ProviderTape::of($a['fixture'] . '-page-blocked', $a['answer'](self::ROWS));
        $m = new CostMeter();
        $html = (new EscalatingScrapeProvider($a['make']($t, $m)))->fetch(self::PAGE);
        $this->assertStringContainsString('Coava', $html);
        $this->assertCount(2, $t->sent, 'stepped up once');
        $this->assertFalse($a['asked']($t, 0)[1]);
        $this->assertTrue($a['asked']($t, 1)[1], 'the step up asks the stronger setting');
        $this->assertSame(round($a['blocked_usd'] + $a['stronger_usd'], 4), $m->totalUsd(), 'the block as the provider billed it, the step up at its rate card');

        // A bot verification page served in place of the content is a block too.
        $e = self::failure(fn() => $a['make'](ProviderTape::of($a['answer'](self::BOT)), new CostMeter())->fetch(self::PAGE));
        $this->assertSame('blocked', EscalatingScrapeProvider::siteAnswer($e->getMessage()));
    }

    #[DataProvider('adapters')]
    public function test_its_own_refusals_are_provider_errors_by_kind_and_never_carry_the_key(array $a): void
    {
        $e = self::failure(fn() => $a['make'](ProviderTape::of($a['fixture'] . '-key-refused'), new CostMeter())->fetch(self::PAGE));
        $this->assertInstanceOf(ProviderError::class, $e);
        $this->assertSame(ProviderError::AUTH, $e->kind, $e->getMessage());
        $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        $kinds = [];
        $invalid = is_file(dirname(__DIR__, 2) . '/fixtures/providers/' . $a['fixture'] . '-invalid.json')
            ? ProviderTape::recorded($a['fixture'] . '-invalid') : new HttpResponse(400, 'Bad request: url is not valid');
        foreach ([$invalid, new HttpResponse(429, '{"message":"Too many concurrent requests"}', ['Content-Type' => 'application/json']),
                  new HttpResponse(503, '{"message":"Service unavailable"}', ['Content-Type' => 'application/json'])] as $resp) {
            $f = self::failure(fn() => $a['make'](ProviderTape::of($resp), new CostMeter())->fetch(self::PAGE));
            $kinds[] = $f instanceof ProviderError ? $f->kind : $f::class;
        }
        $this->assertSame([ProviderError::INVALID, ProviderError::THROTTLED, ProviderError::SERVER], $kinds);
    }

    #[DataProvider('adapters')]
    public function test_a_time_out_is_sent_to_the_next_page_provider_saying_the_first_may_have_charged_it(array $a): void
    {
        $t = ProviderTape::of(new \RuntimeException('HTTP POST failed for https://api.example/: Operation timed out after 45001 milliseconds with 0 bytes received'));
        $next = self::other();
        $html = (new FallbackScrapeProvider([$a['make']($t, new CostMeter()), $next]))->fetch(self::PAGE);
        $this->assertStringContainsString('read by the next provider', $html);
        $this->assertSame(1, $next->reads);
        $this->assertStringContainsString('may have charged it too', implode(' ', ProviderNotices::drain()));
    }

    #[DataProvider('adapters')]
    public function test_a_page_that_needs_its_javascript_is_rendered_by_the_javascript_pages_role(array $a): void
    {
        $m = new CostMeter();
        if ($a['renders_every_page']) {
            // It renders every page: a page that is still empty is read as it is, never asked again.
            $t = ProviderTape::of($a['answer'](self::SHELL));
            $this->assertStringContainsString('id="root"', $a['make']($t, $m)->fetch(self::PAGE));
            $this->assertCount(1, $t->sent);
            return;
        }
        $this->assertInstanceOf(NeedsJavaScript::class, self::failure(fn() => $a['make'](ProviderTape::of($a['answer'](self::SHELL)), new CostMeter())->fetch(self::PAGE)));
        // The same provider holds both roles (the default routing): the plain read, then the rendered one.
        $t = ProviderTape::of($a['answer'](self::SHELL), $a['answer'](self::ROWS, null, true));
        $html = (new FallbackScrapeProvider([$a['make']($t, $m)], [$a['make']($t, $m)]))->fetch(self::PAGE);
        $this->assertStringContainsString('Sterling', $html);
        $this->assertSame([[false, false], $a['rendered_asks']], [$a['asked']($t, 0), $a['asked']($t, 1)]);
        $this->assertSame(round($a['page_usd'] + $a['rendered_usd'], 4), $m->totalUsd(), 'the plain read and the rendered one, each at its price');
    }

    public function test_a_country_goes_with_the_read_where_the_provider_takes_it_and_never_buys_a_dearer_read(): void
    {
        $opts = ['proxy_country' => 'GB'];
        $bee = ProviderTape::of(ProviderTape::recorded('scrapingbee-page'), ProviderTape::recorded('scrapingbee-page'));
        $p = new ScrapingBeeProvider($bee, new CostMeter(), 'scrapingbee', self::KEY);
        $p->fetch(self::PAGE, $opts);
        $p->fetch(self::PAGE, $opts + ['auto_proxy' => 1]);
        $this->assertArrayNotHasKey('country_code', $bee->query(0), 'ScrapingBee picks a country on its premium proxies only');
        $this->assertSame(['gb', 'true'], [$bee->query(1)['country_code'], $bee->query(1)['premium_proxy']]);

        $zr = ProviderTape::of(ProviderTape::recorded('zenrows-page'), ProviderTape::recorded('zenrows-page'));
        $p = new ZenRowsProvider($zr, new CostMeter(), 'zenrows', self::KEY);
        $p->fetch(self::PAGE, $opts);
        $p->fetch(self::PAGE, $opts + ['premium_proxy' => 1]);
        $this->assertArrayNotHasKey('proxy_country', $zr->query(0));
        $this->assertSame('gb', $zr->query(1)['proxy_country']);

        $zy = ProviderTape::of(ProviderTape::recorded('zyte-page'));
        (new ZyteProvider($zy, new CostMeter(), 'zyte', self::KEY))->fetch(self::PAGE, $opts);
        $this->assertSame(['url' => self::PAGE, 'httpResponseBody' => true, 'geolocation' => 'GB'], $zy->json());

        $fc = ProviderTape::of(ProviderTape::recorded('firecrawl-page'));
        (new FirecrawlProvider($fc, new CostMeter(), 'firecrawl', self::KEY))->fetch(self::PAGE, $opts);
        $this->assertSame(['country' => 'GB'], $fc->json()['location']);
        $this->assertSame(['rawHtml'], $fc->json()['formats']);

        $sa = ProviderTape::of(ProviderTape::recorded('scraperapi-page'));
        (new ScraperApiProvider($sa, new CostMeter(), 'scraperapi', self::KEY))->fetch(self::PAGE, $opts);
        $this->assertSame('uk', $sa->query()['country_code'], 'ScraperAPI says uk for the United Kingdom');

        $bd = ProviderTape::of(ProviderTape::recorded('brightdata-page'));
        (new BrightDataProvider($bd, new CostMeter(), 'brightdata', self::KEY))->fetch(self::PAGE, $opts);
        $this->assertSame(['zone' => 'web_unlocker1', 'url' => self::PAGE, 'format' => 'raw', 'country' => 'gb'], $bd->json(), 'Bright Data: its default zone, a country with any read');
        $this->assertSame('https://api.brightdata.com/request', $bd->sent[0]['url']);
    }

    public function test_bright_data_names_a_zone_the_account_lacks_or_of_another_product_and_reads_its_own_words_on_a_read(): void
    {
        // Recorded: a zone the account does not have (400 before any unlock), a SERP API zone asked for a page (wrong_api).
        foreach (['brightdata-zone-unknown' => 'has no zone named web_unlocker1', 'brightdata-page-wrong-zone' => 'wrong_api'] as $fixture => $said) {
            $e = self::failure(fn() => (new BrightDataProvider(ProviderTape::of($fixture), new CostMeter(), 'brightdata', self::KEY))->fetch(self::PAGE));
            $this->assertInstanceOf(ProviderError::class, $e);
            $this->assertSame(ProviderError::AUTH, $e->kind, 'this connection cannot serve the run with that zone: ' . $e->getMessage());
            $this->assertStringContainsString($said, $e->getMessage());
        }
        // The connection's own zone is the one asked.
        $t = ProviderTape::of('brightdata-page');
        (new BrightDataProvider($t, new CostMeter(), 'brightdata', self::KEY, null, null, 'unlocker_eu'))->fetch(self::PAGE);
        $this->assertSame('unlocker_eu', $t->json()['zone']);
        // Its words on a read, in its documented headers: a rate limit, a premium domain the zone does not take (final), a
        // time-out of its browser (the next provider), a site the protection page of which it could not pass (a block).
        $brd = static fn(string $code, string $status, string $why): HttpResponse => new HttpResponse(200, '', ['x-brd-error-code' => $code, 'x-brd-status-code' => $status, 'x-brd-error' => $why]);
        $kinds = [];
        foreach ([$brd('sr_rate_limit', '429', 'The request was auto-throttled due to low success rate'), $brd('premium', '400', 'Targeting example.com requires Premium permissions'),
                  $brd('navigation_timeout', '502', 'Navigation timeout @ ' . self::PAGE), $brd('client_10000', '407', 'Auth failed')] as $answer) {
            $f = self::failure(fn() => (new BrightDataProvider(ProviderTape::of($answer), new CostMeter(), 'brightdata', self::KEY))->fetch(self::PAGE));
            $kinds[] = $f instanceof ProviderError ? $f->kind : $f::class;
        }
        $this->assertSame([ProviderError::THROTTLED, ProviderError::INVALID, ProviderError::SERVER, ProviderError::AUTH], $kinds);
        $m = new CostMeter();
        $e = self::failure(fn() => (new BrightDataProvider(ProviderTape::of($brd('http_status', '502', 'response status was rejected: 429 status code')), $m, 'brightdata', self::KEY,
            ProviderPrice::calls(1.5)))->fetch(self::PAGE));
        $this->assertSame('blocked', EscalatingScrapeProvider::siteAnswer($e->getMessage()), $e->getMessage());
        $this->assertSame([1, 0.0], [$m->requests()['brightdata'], $m->totalUsd()], 'counted, never billed: Bright Data bills the requests it delivers');
    }

    public function test_the_cost_is_what_the_provider_says_it_billed_else_its_rate_card(): void
    {
        $m = new CostMeter();
        $p = new ScrapingBeeProvider(ProviderTape::of(new HttpResponse(200, self::ROWS, ['Spb-Cost' => '25']), new HttpResponse(200, self::ROWS)), $m, 'scrapingbee', self::KEY, ProviderPrice::credits(0.2533));
        $p->fetch(self::PAGE, ['js' => 1, 'premium_proxy' => 1]);
        $this->assertSame(round(25 * 0.2533 / 1000, 4), $m->totalUsd(), 'its Spb-Cost header');
        $p->fetch(self::PAGE, ['js' => 1]);
        $this->assertSame(round(30 * 0.2533 / 1000, 4), $m->totalUsd(), 'its rate card for a rendered read when the header is missing');

        $m = new CostMeter();
        (new FirecrawlProvider(ProviderTape::of(new HttpResponse(200, (string) json_encode(['success' => true, 'data' => ['rawHtml' => self::ROWS, 'metadata' => ['statusCode' => 200, 'creditsUsed' => 5]]]))),
            $m, 'firecrawl', self::KEY, ProviderPrice::credits(3.8)))->fetch(self::PAGE);
        $this->assertSame(round(5 * 3.8 / 1000, 4), $m->totalUsd(), 'its creditsUsed');

        $m = new CostMeter();
        (new ZyteProvider(ProviderTape::of(new HttpResponse(200, (string) json_encode(['statusCode' => 200, 'browserHtml' => self::ROWS]))), $m, 'zyte', self::KEY,
            ProviderPrice::calls(0.44, 4.02)))->fetch(self::PAGE, ['js' => 1]);
        $this->assertSame(round(4.02 / 1000, 4), $m->totalUsd(), 'Zyte says no cost: a browser request at its own estimate');
        $this->assertSame(0, (new CostMeter())->total());
    }

    public function test_a_failed_read_is_kept_with_the_run_so_a_replay_answers_and_meters_it_the_same_way(): void
    {
        $dir = sys_get_temp_dir() . '/sj_pageapi_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        try {
            $rec = LlmRecorder::open($dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
            ActiveLlmTape::swap($rec);
            $live = new CostMeter();
            $first = [self::failure(fn() => (new ScrapingBeeProvider(ProviderTape::of('scrapingbee-page-404'), $live, 'scrapingbee', self::KEY, ProviderPrice::credits(0.2533)))->fetch(self::PAGE)),
                self::failure(fn() => (new ZyteProvider(ProviderTape::of('zyte-page-404'), $live, 'zyte', self::KEY, ProviderPrice::calls(0.44)))->fetch(self::PAGE))];
            ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
            $replayed = new CostMeter();
            $nowhere = ProviderTape::of();
            $again = [self::failure(fn() => (new ScrapingBeeProvider($nowhere, $replayed, 'scrapingbee', self::KEY, ProviderPrice::credits(0.2533)))->fetch(self::PAGE)),
                self::failure(fn() => (new ZyteProvider($nowhere, $replayed, 'zyte', self::KEY, ProviderPrice::calls(0.44)))->fetch(self::PAGE))];
            $this->assertSame(array_map(static fn(\Throwable $e): string => $e->getMessage(), $first), array_map(static fn(\Throwable $e): string => $e->getMessage(), $again));
            $this->assertSame([], $nowhere->sent, 'answered from the recording');
            $this->assertSame($live->totalUsd(), $replayed->totalUsd(), 'and metered as the run metered it');
            $this->assertStringNotContainsString(self::KEY, (string) file_get_contents($rec->path()), 'no key in the recording');
        } finally {
            ActiveLlmTape::swap(null);
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->assertTrue(SearchCall::unsaved(ProviderTape::recorded('firecrawl-page-404')), 'a site\'s error inside a 200 is a failed read');
        $this->assertTrue(SearchCall::unsaved(ProviderTape::recorded('brightdata-page-404')), 'a site\'s status in Bright Data\'s header too');
        $this->assertTrue(SearchCall::unsaved(ProviderTape::recorded('brightdata-page-blocked')), 'and Bright Data\'s own error on the read');
        $this->assertFalse(SearchCall::unsaved(ProviderTape::recorded('brightdata-page')));
        $this->assertSame(['x-brd-status-code' => '502', 'x-brd-error-code' => 'reject_block'],
            array_intersect_key(SearchCall::response(ProviderTape::recorded('brightdata-page-blocked'))['headers'], ['x-brd-error-code' => 1, 'x-brd-status-code' => 1]));
        $this->assertFalse(SearchCall::unsaved(ProviderTape::recorded('firecrawl-page')));
        $this->assertSame('1', SearchCall::response(ProviderTape::recorded('scrapingbee-page-404'))['headers']['Spb-Cost']);
    }
}
