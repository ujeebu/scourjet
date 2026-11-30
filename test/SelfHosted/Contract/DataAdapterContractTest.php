<?php
namespace App\Test\SelfHosted\Contract;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{FetchRefused, HttpResponse, HttpTransport, RetryingTransport, RobotsRules};
use App\Lib\Harvester\Provider\{BuiltinFetchProvider, FallbackScrapeProvider, FallbackSerpProvider, NeedsJavaScript, ProviderError, ProviderNotices,
    ScrapeProvider, SerpProvider, SerperProvider};
use App\Test\Support\FakeSites;
use PHPUnit\Framework\TestCase;

/**
 * The contract of each page and search adapter ScourJet 1.0 ships besides Ujeebu (whose own tests hold its contract):
 * Serper (web search: web, maps, news) and the built-in fetcher (page reading), and the role chains they run in
 * (FallbackSerpProvider, FallbackScrapeProvider): success, empty, malformed, a refused key, throttling (waited out by the
 * transport's bounded retries honouring Retry-After), server errors, time-outs, pagination, usage, and the fallback order
 * (a refused key never asked again in the pass; an invalid request, a search type the provider lacks and a robots.txt
 * refusal never sent to another; a time-out sent on, saying it may have been charged; providers asked one at a time). Each
 * provider's answers are stand-ins in its own API's shape; nothing leaves the process.
 */
final class DataAdapterContractTest extends TestCase
{
    protected function setUp(): void
    {
        ProviderNotices::reset();
    }

    /** A Serper API stand-in: an answer per path (status, body, headers), each request kept. */
    private static function serperApi(array $answers): HttpTransport
    {
        return new class($answers) implements HttpTransport {
            /** @var list<array{url: string, headers: array<string, string>, body: string}> */
            public array $sent = [];
            public function __construct(private array $answers) {}
            public function get(string $url, array $headers = []): HttpResponse { return $this->post($url, $headers); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse
            {
                $this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
                $path = (string) parse_url($url, PHP_URL_PATH);
                $a = $this->answers[$path] ?? [404, '{}'];
                if ($a instanceof \Throwable) { throw $a; }
                if (is_array($a[0] ?? null)) { $a = array_shift($this->answers[$path]); }
                return new HttpResponse($a[0], $a[1], $a[2] ?? ['Content-Type' => 'application/json']);
            }
        };
    }

    private static function serper(HttpTransport $http, ?CostMeter $meter = null): SerperProvider
    {
        return new SerperProvider($http, $meter ?? new CostMeter(), 'serper', 'serper-key-0123', 1.0);
    }

    /** A search provider that answers $links, or throws $e, counting its calls. */
    private static function other(array $links = [['title' => 'U', 'link' => 'https://u.test/', 'description' => null, 'position' => 1]], ?\Throwable $e = null): SerpProvider
    {
        return new class($links, $e) implements SerpProvider {
            public int $calls = 0;
            public function __construct(private array $links, private ?\Throwable $e) {}
            public function search(string $query, array $opts = []): array { $this->calls++; if ($this->e !== null) { throw $this->e; } return $this->links; }
        };
    }

    // ── Serper ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_serper_web_maps_and_news_success_with_its_country_and_language_counted_and_priced(): void
    {
        $http = self::serperApi([
            '/search' => [200, (string) json_encode(['organic' => [['title' => 'Bakeries', 'link' => 'https://b.test/', 'snippet' => 's', 'position' => 1]]])],
            '/maps' => [200, (string) json_encode(['places' => [['title' => 'Crumb & Co', 'address' => '1 High St', 'phoneNumber' => '+44 20 7946 0101',
                'website' => 'https://crumb.test/', 'rating' => 4.6, 'ratingCount' => 120, 'category' => 'Bakery', 'cid' => '123', 'latitude' => 51.5, 'longitude' => -0.1]]])],
            '/news' => [200, (string) json_encode(['news' => [['title' => 'A new bakery', 'link' => 'https://news.test/a', 'snippet' => 'n', 'date' => '1 day ago']]])],
        ]);
        $meter = new CostMeter();
        $s = self::serper($http, $meter);
        $this->assertSame('https://b.test/', $s->search('bakeries', ['location' => 'GB', 'lang' => 'en'])[0]['link']);
        $this->assertSame(['q' => 'bakeries', 'gl' => 'gb', 'hl' => 'en'], json_decode($http->sent[0]['body'], true));
        $this->assertSame('serper-key-0123', $http->sent[0]['headers']['X-API-KEY']);
        $place = $s->search('bakeries in London', ['search_type' => 'maps'])[0];
        $this->assertSame(['Crumb & Co', '+44 20 7946 0101', 'https://crumb.test/', 120, 'https://maps.google.com/?cid=123', true],
            [$place['title'], $place['phone'], $place['website'], $place['reviews'], $place['place_url'], $place['maps']]);
        $this->assertSame('https://news.test/a', $s->search('bakery opens', ['search_type' => 'news'])[0]['link']);
        $s->search('bakeries', ['page' => 2]);
        $this->assertSame(['q' => 'bakeries', 'page' => 2], json_decode($http->sent[3]['body'], true), 'the next results page');
        $this->assertSame(['https://google.serper.dev/search', 'https://google.serper.dev/maps', 'https://google.serper.dev/news', 'https://google.serper.dev/search'], array_column($http->sent, 'url'));
        $this->assertSame([4, 0.004], [$meter->requests()['serper'], $meter->totalUsd()], 'each search one request, at the catalog\'s rate');
        $this->assertSame(['search', 'maps', 'news'], $s->searchTypes());
    }

    public function test_serper_searches_a_place_finer_than_a_country_at_that_place(): void
    {
        $http = self::serperApi(['/maps' => [200, '{"places":[]}']]);
        self::serper($http)->search('dog grooming salon', ['search_type' => 'maps', 'location' => 'Denver, Colorado, United States', 'lang' => 'en']);
        $this->assertSame(['q' => 'dog grooming salon', 'gl' => 'us', 'location' => 'Denver, Colorado, United States', 'hl' => 'en'], json_decode($http->sent[0]['body'], true),
            'its country and the place itself: a full place is never sent as a country code');
    }

    public function test_a_maps_page_past_the_first_is_asked_at_the_place_serper_read_the_first_page_at(): void
    {
        $http = self::serperApi(['/maps' => [[200, (string) json_encode(['ll' => '@39.7071291,-104.9079415,12z', 'places' => [['title' => 'Pampered Paws', 'cid' => '1']]])],
            [200, (string) json_encode(['places' => [['title' => 'Grateful Dogg', 'cid' => '2']]])]]]);
        $s = self::serper($http);
        $this->assertSame([], $s->search('dog groomer', ['search_type' => 'maps', 'page' => 2]), 'no first page read: Serper cannot page it');
        $this->assertSame([], $http->sent, 'nothing sent');
        $s->search('dog groomer', ['search_type' => 'maps']);
        $this->assertSame('Grateful Dogg', $s->search('dog groomer', ['search_type' => 'maps', 'page' => 2])[0]['title']);
        $this->assertSame(['q' => 'dog groomer', 'll' => '@39.7071291,-104.9079415,12z', 'page' => 2], json_decode($http->sent[1]['body'], true));
    }

    public function test_serper_empty_malformed_and_refused_answers(): void
    {
        $this->assertSame([], self::serper(self::serperApi(['/search' => [200, '{"organic":[]}']]))->search('nothing'));
        foreach ([[200, 'not json', ProviderError::SERVER], [401, '{"message":"Unauthorized"}', ProviderError::AUTH], [403, '{}', ProviderError::AUTH],
                  [400, '{"message":"bad"}', ProviderError::INVALID], [429, '{}', ProviderError::THROTTLED], [503, 'down', ProviderError::SERVER]] as [$status, $body, $kind]) {
            try {
                self::serper(self::serperApi(['/search' => [$status, $body]]))->search('q');
                $this->fail("HTTP $status");
            } catch (ProviderError $e) {
                $this->assertSame($kind, $e->kind, "HTTP $status");
            }
        }
    }

    public function test_a_search_type_serper_lacks_is_refused_before_anything_is_sent_and_never_sent_to_it_in_a_chain(): void
    {
        $http = self::serperApi([]);
        try {
            self::serper($http)->search('bakers wanted', ['search_type' => 'jobs']);
            $this->fail('Serper has no jobs search');
        } catch (ProviderError $e) {
            $this->assertSame(ProviderError::INVALID, $e->kind);
        }
        $this->assertSame([], $http->sent);
        // A chain: Serper is passed over for jobs, the next provider (Ujeebu) answers; Serper alone refuses it, plainly.
        $ujeebu = self::other();
        (new FallbackSerpProvider([self::serper($http), $ujeebu]))->search('bakers wanted', ['search_type' => 'jobs']);
        $this->assertSame([[], 1], [$http->sent, $ujeebu->calls]);
        $this->expectExceptionMessage('No search provider of this install serves jobs searches.');
        (new FallbackSerpProvider([self::serper($http)]))->search('bakers wanted', ['search_type' => 'jobs']);
    }

    public function test_the_search_chain_order_a_refused_key_left_out_and_an_invalid_request_final(): void
    {
        $refused = self::serperApi(['/search' => [401, '{}']]);
        $next = self::other();
        $chain = new FallbackSerpProvider([self::serper($refused), $next]);
        $chain->search('a');
        $chain->search('b');
        $this->assertSame([1, 2], [count($refused->sent), $next->calls], 'the refused key asked once in the pass');
        $this->assertStringContainsString('refused its key', implode(' ', ProviderNotices::drain()));

        $invalid = self::serperApi(['/search' => [422, '{}']]);
        $next = self::other();
        try {
            (new FallbackSerpProvider([self::serper($invalid), $next]))->search('a');
            $this->fail('an invalid request is final');
        } catch (ProviderError $e) {
            $this->assertSame(ProviderError::INVALID, $e->kind);
        }
        $this->assertSame(0, $next->calls);

        // A server error and a time-out go to the next; the time-out says the first may have charged it.
        $next = self::other();
        (new FallbackSerpProvider([self::serper(self::serperApi(['/search' => [500, 'x']])), $next]))->search('a');
        (new FallbackSerpProvider([self::serper(self::serperApi(['/search' => new \RuntimeException('HTTP POST failed for https://google.serper.dev/search: Operation timed out')])), $next]))->search('b');
        $this->assertSame(2, $next->calls);
        $this->assertStringContainsString('may have charged it too', implode(' ', ProviderNotices::drain()));
    }

    public function test_serper_throttling_is_waited_out_by_the_transport_honouring_retry_after(): void
    {
        $api = self::serperApi(['/search' => [[429, '{}', ['Retry-After' => '2']], [200, '{"organic":[{"title":"t","link":"https://t.test/","position":1}]}']]]);
        $waits = [];
        $http = new RetryingTransport($api, static function (float $s) use (&$waits): void { $waits[] = $s; }, 3, 0.0);
        $this->assertSame('https://t.test/', self::serper($http)->search('q')[0]['link']);
        $this->assertSame([2.0], array_values(array_filter($waits, static fn(float $w): bool => $w >= 1.0)), 'its Retry-After');
        $this->assertCount(2, $api->sent);
    }

    // ── The built-in fetcher in the page roles ──────────────────────────────────────────────────────────────────────

    private static function fetcher(FakeSites $sites, ?CostMeter $meter = null): BuiltinFetchProvider
    {
        return new BuiltinFetchProvider($sites, $meter ?? new CostMeter(), 'fetcher', new RobotsRules($sites));
    }

    /** A page provider that answers $body, or throws $e, counting its reads and their options. */
    private static function page(string $body = '<html><body><p>rendered</p></body></html>', ?\Throwable $e = null): ScrapeProvider
    {
        return new class($body, $e) implements ScrapeProvider {
            /** @var list<array<string, mixed>> */
            public array $reads = [];
            public function __construct(private string $body, private ?\Throwable $e) {}
            public function fetch(string $url, array $opts = []): string { $this->reads[] = $opts; if ($this->e !== null) { throw $this->e; } return $this->body; }
        };
    }

    public function test_the_fetcher_reads_counts_and_paginates_and_its_empty_pages_need_javascript(): void
    {
        $sites = (new FakeSites())->page('https://s.test/list', FakeSites::html('List', 'one'))->page('https://s.test/list?page=2', FakeSites::html('List 2', 'two'))
            ->page('https://s.test/app', '<html><body><div id="root"></div><script src="/a.js"></script></body></html>');
        $meter = new CostMeter();
        $f = self::fetcher($sites, $meter);
        $this->assertStringContainsString('one', $f->fetch('https://s.test/list'));
        $this->assertStringContainsString('two', $f->fetch('https://s.test/list?page=2'), 'a listing\'s next page');
        $this->assertSame([2, 0.0], [$meter->requests()['fetcher'], $meter->totalUsd()], 'requests counted, no dollars');
        $this->expectException(NeedsJavaScript::class);
        $f->fetch('https://s.test/app');
    }

    public function test_a_page_that_needs_javascript_goes_to_the_javascript_role_and_without_one_says_so(): void
    {
        $sites = (new FakeSites())->page('https://s.test/app', '<html><body><div id="root"></div></body></html>');
        $js = self::page();
        $chain = new FallbackScrapeProvider([self::fetcher($sites)], [$js]);
        $this->assertStringContainsString('rendered', $chain->fetch('https://s.test/app'));
        $this->assertSame([['js' => 1]], $js->reads, 'the JavaScript pages role asked, with js');
        // A read that asks for JavaScript goes straight to it.
        $chain->fetch('https://s.test/other', ['js' => 1]);
        $this->assertCount(2, $js->reads);
        // No JavaScript pages role: the plain chain, and the page stays unread, saying why.
        $this->expectException(NeedsJavaScript::class);
        (new FallbackScrapeProvider([self::fetcher($sites)], []))->fetch('https://s.test/app', ['js' => 1]);
    }

    public function test_a_javascript_read_the_javascript_role_fails_is_read_as_it_is_by_the_page_roles_next(): void
    {
        $sites = (new FakeSites())->page('https://s.test/p', FakeSites::html('P', 'plain text'));
        $js = self::page('', new ProviderError(ProviderError::SERVER, 'HTTP 503'));
        $chain = new FallbackScrapeProvider([self::fetcher($sites)], [$js]);
        $this->assertStringContainsString('plain text', $chain->fetch('https://s.test/p', ['js' => 1]));
        $this->assertCount(1, $js->reads);
        $this->assertStringContainsString('read without its JavaScript', implode(' ', ProviderNotices::drain()));
        // An invalid request is final there too.
        $bad = self::page('', new ProviderError(ProviderError::INVALID, 'HTTP 400'));
        $this->expectException(ProviderError::class);
        (new FallbackScrapeProvider([self::fetcher($sites)], [$bad]))->fetch('https://s.test/p', ['js' => 1]);
    }

    public function test_robots_txt_is_never_got_round_by_another_page_provider(): void
    {
        $sites = (new FakeSites())->page('https://s.test/robots.txt', "User-agent: *\nDisallow: /private/\n", 200, ['Content-Type' => 'text/plain']);
        $next = self::page();
        try {
            (new FallbackScrapeProvider([self::fetcher($sites), $next]))->fetch('https://s.test/private/x');
            $this->fail('robots.txt disallows it');
        } catch (FetchRefused $e) {
            $this->assertStringContainsString('robots.txt disallows', $e->getMessage());
        }
        $this->assertSame([], $next->reads, 'no other provider asked');
    }

    public function test_the_page_chain_order_a_refused_key_left_out_a_site_block_and_a_time_out_sent_on(): void
    {
        $refused = self::page('', new ProviderError(ProviderError::AUTH, 'HTTP 401'));
        $next = self::page();
        $chain = new FallbackScrapeProvider([$refused, $next]);
        $chain->fetch('https://a.test/');
        $chain->fetch('https://b.test/');
        $this->assertSame([1, 2], [count($refused->reads), count($next->reads)], 'the refused key asked once in the pass');
        $invalid = self::page('', new ProviderError(ProviderError::INVALID, 'HTTP 400'));
        $next = self::page();
        try { (new FallbackScrapeProvider([$invalid, $next]))->fetch('https://a.test/'); $this->fail('final'); } catch (ProviderError) {}
        $this->assertSame([], $next->reads);
        // The site's own refusal of the fetcher (403) is no provider error: the next page provider (one with proxies) is asked.
        $sites = (new FakeSites())->page('https://s.test/p', 'Forbidden', 403);
        $next = self::page();
        $this->assertStringContainsString('rendered', (new FallbackScrapeProvider([self::fetcher($sites), $next]))->fetch('https://s.test/p'));
        $slow = self::page('', new \RuntimeException('HTTP GET failed for https://x.test/: Operation timed out after 60001 milliseconds'));
        (new FallbackScrapeProvider([$slow, self::page()]))->fetch('https://x.test/');
        $this->assertStringContainsString('may have charged it too', implode(' ', ProviderNotices::drain()));
    }

    public function test_the_fetchers_reads_in_a_pass_are_capped(): void
    {
        $sites = new FakeSites();
        $f = self::fetcher($sites);
        (new \ReflectionProperty(BuiltinFetchProvider::class, 'pages'))->setValue($f, BuiltinFetchProvider::MAX_PAGES);
        $this->expectExceptionMessage('pages with the built-in fetcher, its most');
        $f->fetch('https://s.test/one-more');
    }
}
